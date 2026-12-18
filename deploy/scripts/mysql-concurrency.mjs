#!/usr/bin/env node
/**
 * Real multi-process concurrency checks on a DISPOSABLE MySQL database (release 2026-11-27). NOT RUN YET: no MySQL was
 * available when this was written. The Playwright server (`php artisan serve`) is single-threaded and SQLite serialises writers, so
 * races can only be proven with several PHP processes against MySQL. Each scenario starts N separate `php artisan tinker`
 * processes at the same moment and then counts the outcomes in the database.
 *
 * Safety: refuses any database whose name does not start with `talimi_verify_`, any non-local host (unless
 * ALLOW_NON_LOCAL=1), and never reads backend/.env (DB_* are passed in the process environment, which wins over .env).
 * Prepare the database first:   bash deploy/scripts/mysql-verify.sh   (KEEP=1)  or  php artisan migrate --force  against it.
 *
 *   MYSQL_HOST=127.0.0.1 MYSQL_PORT=3306 MYSQL_DATABASE=talimi_verify_up_<stamp> MYSQL_USER=... MYSQL_PASSWORD=... \
 *     node deploy/scripts/mysql-concurrency.mjs [--n 8]
 *
 * Scenarios (each must print PASS):
 *   A. weekly quota: a Free student with 2 of 3 slots used; N processes try to upload at once  -> exactly 1 succeeds, 3 slots, 3 lectures
 *   B. cache lock (Drive import per student+file): N processes ask for the same lock          -> exactly 1 wins while it is held
 *   C. booking offer: N students accept an offer for the SAME slot of one provider at once     -> exactly 1 session, the rest refused
 *   D. same offer accepted N times at once by its student                                      -> exactly 1 session (idempotent)
 */
import { spawn } from "node:child_process";
import path from "node:path";
import { fileURLToPath } from "node:url";

const here = path.dirname(fileURLToPath(import.meta.url));
const backend = path.resolve(here, "..", "..", "backend");
const env = {
  host: process.env.MYSQL_HOST ?? "127.0.0.1",
  port: process.env.MYSQL_PORT ?? "3306",
  db: process.env.MYSQL_DATABASE ?? "",
  user: process.env.MYSQL_USER ?? "root",
  pass: process.env.MYSQL_PASSWORD ?? "",
};
const nIndex = process.argv.indexOf("--n");
const N = nIndex > 0 ? Number(process.argv[nIndex + 1]) : 8;

// Self-test of the scenario code only (NOT a race proof: SQLite serialises writers): VERIFY_SQLITE_FILE=<path containing talimi_verify_>
const sqliteFile = process.env.VERIFY_SQLITE_FILE ?? "";
if (sqliteFile && !path.basename(sqliteFile).startsWith("talimi_verify_")) {
  console.error("REFUSED: the SQLite self-test file must be named talimi_verify_*");
  process.exit(2);
}
if (!sqliteFile && !/^talimi_verify_[a-z]+_[0-9]+$/.test(env.db)) {
  console.error("REFUSED: MYSQL_DATABASE must be a disposable database named talimi_verify_*");
  process.exit(2);
}
if (!sqliteFile && !["127.0.0.1", "localhost", "::1"].includes(env.host) && process.env.ALLOW_NON_LOCAL !== "1") {
  console.error(`REFUSED: host ${env.host} is not local (ALLOW_NON_LOCAL=1 only for a disposable server)`);
  process.exit(2);
}

const childEnv = {
  ...process.env,
  ...(sqliteFile
    ? { DB_CONNECTION: "sqlite", DB_DATABASE: sqliteFile }
    : { DB_CONNECTION: "mysql", DB_HOST: env.host, DB_PORT: env.port, DB_DATABASE: env.db, DB_USERNAME: env.user, DB_PASSWORD: env.pass }),
  CACHE_STORE: "database",
  QUEUE_CONNECTION: "sync", // nothing is dispatched to a real worker
  SESSION_DRIVER: "array",
};

/** One tinker process; resolves with its stdout (the marker lines only). */
function tinker(php) {
  return new Promise((resolve) => {
    const code = `echo "<<R>>"; ${php.replace(/\r?\n/g, " ")}; echo "<<R>>";`;
    const p = spawn("php", ["artisan", "tinker", `--execute=${code}`], { cwd: backend, env: childEnv });
    let out = "";
    p.stdout.on("data", (d) => (out += d));
    p.stderr.on("data", (d) => (out += d));
    p.on("close", () => {
      const a = out.indexOf("<<R>>");
      const b = out.lastIndexOf("<<R>>");
      resolve(a >= 0 && b > a ? out.slice(a + 5, b).trim() : `ERROR ${out.slice(-300)}`);
    });
  });
}
/** N processes released as close together as possible (each waits for the same wall-clock instant). */
async function parallel(n, makePhp) {
  const startAt = Date.now() + 4000; // tinker boot takes about a second; everybody then fires at the same time
  const jobs = Array.from({ length: n }, (_, i) => tinker(`while (microtime(true) < ${startAt / 1000}) { usleep(500); } ${makePhp(i)}`));
  return Promise.all(jobs);
}
const results = [];
function verdict(name, pass, detail) {
  console.log(`${pass ? "PASS" : "FAIL"}  ${name}  ${detail}`);
  results.push(pass);
}
const tag = Date.now().toString(36);

// ---------------------------------------------------------------- A. weekly quota
{
  const setup = await tinker(`
    $u = App\\Models\\User::create(['name' => 'Q ${tag}', 'email' => 'cq-${tag}@example.test', 'password' => 'password', 'role' => 'student']);
    $c = App\\Models\\Course::create(['user_id' => $u->id, 'name' => 'C']);
    $svc = app(App\\Services\\UploadQuota::class);
    foreach ([1, 2] as $i) { $l = App\\Models\\Lecture::create(['user_id' => $u->id, 'course_id' => $c->id, 'title' => 'pre'.$i, 'lecture_no' => $i, 'language' => 'en', 'audio_path' => 'x.mp3', 'audio_mime' => 'audio/mpeg', 'audio_size' => 1, 'status' => 'ready']); $svc->reserve($u, $l); }
    echo json_encode(['u' => $u->id, 'c' => $c->id]);`);
  const ids = JSON.parse(setup);
  // The REAL upload service (LectureIntake::create: store file, create lecture, reserve the slot inside one transaction), each process
  // with its own small valid WAV so the duplicate-file guard does not hide the race.
  const outs = await parallel(
    N,
    (i) => `
    $u = App\\Models\\User::find(${ids.u});
    $secs = 1 + ${i}; $pcm = str_repeat("\\x00\\x01", 8000 * $secs);
    $wav = 'RIFF'.pack('V', 36 + strlen($pcm)).'WAVEfmt '.pack('V', 16).pack('v', 1).pack('v', 1).pack('V', 8000).pack('V', 16000).pack('v', 2).pack('v', 16).'data'.pack('V', strlen($pcm)).$pcm;
    $tmp = tempnam(sys_get_temp_dir(), 'race'); file_put_contents($tmp, $wav);
    try {
      app(App\\Services\\LectureIntake::class)->create($u, new Illuminate\\Http\\UploadedFile($tmp, 'race${i}.wav', 'audio/wav', null, true), ['course_id' => ${ids.c}, 'lecture_no' => 10 + ${i}, 'title' => 'race${i}', 'language' => 'en']);
      echo 'OK';
    } catch (Throwable $e) { echo class_basename($e); }
    @unlink($tmp);`,
  );
  const ok = outs.filter((o) => o === "OK").length;
  const counts = JSON.parse(
    await tinker(`echo json_encode(['slots' => App\\Models\\LectureQuotaSlot::where('user_id', ${ids.u})->count(), 'lectures' => App\\Models\\Lecture::where('user_id', ${ids.u})->count()]);`),
  );
  await tinker(`foreach (App\\Models\\Lecture::where('user_id', ${ids.u})->where('title', 'like', 'race%')->get() as $l) { app(App\\Services\\FileService::class)->deleteFile($l->audio_path); } echo 'cleaned';`);
  // every loser must get the clean "allowance used" refusal (HttpResponseException = 403 QUOTA_EXCEEDED), never a database error
  const cleanA = outs.every((o) => o === "OK" || o === "HttpResponseException");
  verdict("A weekly quota last slot", ok === 1 && counts.slots === 3 && counts.lectures === 3 && cleanA, `successes=${ok} slots=${counts.slots} lectures=${counts.lectures} clean_refusals_only=${cleanA} outcomes=${JSON.stringify(outs)}`);
}

// ---------------------------------------------------------------- B. cache lock
{
  const key = `verify-lock-${tag}`;
  const outs = await parallel(N, () => `$l = Illuminate\\Support\\Facades\\Cache::lock('${key}', 30); if ($l->get()) { sleep(5); $l->release(); echo 'WON'; } else { echo 'LOST'; }`);
  const won = outs.filter((o) => o === "WON").length;
  verdict("B cache lock (Drive import)", won === 1, `winners=${won} outcomes=${JSON.stringify(outs)}`);
}

// ---------------------------------------------------------------- C + D. booking offers
{
  const setup = await tinker(`
    $mk = fn ($n, $role) => App\\Models\\User::create(['name' => $n, 'email' => $n.'-${tag}@example.test', 'password' => 'password', 'role' => $role]);
    $p = $mk('provider', 'mentor'); $p->forceFill(['provider_plan_active' => true, 'provider_plan_activated_at' => now()])->save();
    $profile = App\\Models\\MentorProfile::create(['user_id' => $p->id, 'slug' => 'cc-${tag}', 'profession' => 'Tutor', 'verification_status' => 'approved', 'is_listed' => true, 'timezone' => 'Asia/Jerusalem', 'chat_price_cents' => 1000, 'zoom_price_cents' => 2000]);
    foreach (range(0, 6) as $d) { App\\Models\\MentorAvailability::create(['mentor_profile_id' => $profile->id, 'weekday' => $d, 'start_time' => '09:00', 'end_time' => '17:00', 'slot_minutes' => 60]); }
    $slot = null; foreach (app(App\\Services\\MentorSlotService::class)->upcoming($profile, 14) as $day) { foreach ($day['slots'] as $t) { $slot = $day['date'].' '.$t; break 2; } }
    $svc = app(App\\Services\\ChatOfferService::class); $offers = []; $students = [];
    for ($i = 0; $i < ${N}; $i++) {
      $s = $mk('student'.$i, 'student');
      $cv = App\\Models\\Conversation::create(['student_id' => $s->id, 'mentor_id' => $p->id, 'mentor_profile_id' => $profile->id]);
      [$o] = $svc->createBookingOffer($p, $cv, ['type' => 'chat', 'duration_minutes' => 60, 'slots' => [$slot], 'title' => 'T'.$i], null);
      $offers[] = $o->id; $students[] = $s->id;
    }
    echo json_encode(['p' => $p->id, 'slot' => $slot, 'offers' => $offers, 'students' => $students]);`);
  const s = JSON.parse(setup);
  const accept = (i, offerId, studentId) => `
    try {
      app(App\\Services\\ChatOfferService::class)->accept(App\\Models\\ChatOffer::findOrFail(${offerId}), App\\Models\\User::findOrFail(${studentId}), '${s.slot}');
      echo 'OK';
    } catch (Throwable $e) { echo 'REFUSED:'.class_basename($e); }`;
  const sessions = async () =>
    Number(await tinker(`echo App\\Models\\MentorSession::where('mentor_id', ${s.p})->whereNotIn('status', ['cancelled', 'declined'])->count();`));

  const outsC = await parallel(N, (i) => accept(i, s.offers[i], s.students[i]));
  const okC = outsC.filter((o) => o === "OK").length;
  const sessC = await sessions();
  const cleanC = outsC.every((o) => o === "OK" || /^REFUSED:(ValidationException|HttpResponseException)$/.test(o));
  verdict("C same slot, different students", okC === 1 && sessC === 1 && cleanC, `accepted=${okC} sessions=${sessC} clean_refusals_only=${cleanC} outcomes=${JSON.stringify(outsC)}`);

  // D: the winning student presses accept N more times at once: every call is a harmless repeat and nothing new is booked
  const w = outsC.indexOf("OK");
  const outsD = await parallel(N, () => accept(w, s.offers[w], s.students[w]));
  const sessD = await sessions();
  verdict("D same offer accepted repeatedly", w >= 0 && sessD === 1 && outsD.every((o) => o === "OK"), `sessions=${sessD} outcomes=${JSON.stringify(outsD)}`);
}

console.log(results.every(Boolean) ? "\nALL CONCURRENCY CHECKS PASSED" : "\nCONCURRENCY CHECKS FAILED");
process.exit(results.every(Boolean) ? 0 : 1);
