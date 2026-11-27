import { execFileSync } from "node:child_process";
import path from "node:path";
import { createRequire } from "node:module";
import { fileURLToPath } from "node:url";
import type { LangCode } from "./lang";

/** Shared helpers for the batch 5 (Agent A) AI browser specs. Local stub + disposable DB only. */
const here = path.dirname(fileURLToPath(import.meta.url));
const root = path.resolve(here, "..", "..");
const frontendDir = path.join(root, "frontend");
export const backendDir = process.env.E2E_BACKEND_DIR ?? path.join(root, "backend");
const requireFromRoot = createRequire(path.join(frontendDir, "package.json"));

// eslint-disable-next-line @typescript-eslint/no-explicit-any
export type Dicts = Record<LangCode, Record<string, any>>;

/** Loads the real app dictionaries (so expectations come from the product, not copies). */
export async function loadDictionaries(): Promise<Dicts> {
  const { build } = requireFromRoot("esbuild") as typeof import("esbuild");
  const result = await build({
    stdin: {
      contents: `export { appDictionaries } from ${JSON.stringify(path.join(frontendDir, "src/lib/i18n-app.ts").replace(/\\/g, "/"))};`,
      resolveDir: root,
      sourcefile: "b5-ai-dict-entry.ts",
      loader: "ts",
    },
    bundle: true,
    write: false,
    format: "esm",
    platform: "node",
    target: "node18",
    jsx: "automatic",
    alias: { "@": path.join(frontendDir, "src") },
    define: { "import.meta.env": "{}" },
    logLevel: "silent",
  });
  const mod = await import(
    `data:text/javascript;base64,${Buffer.from(result.outputFiles[0].text, "utf8").toString("base64")}`
  );
  return mod.appDictionaries;
}

export function seedSummary(userId: number, kind: "en" | "ar" | "he" | "table", marker = "") {
  const out = execFileSync(
    "php",
    [path.join(root, "e2e/support/ai-seed.php"), backendDir, String(userId), kind, marker],
    { encoding: "utf8" },
  );
  return JSON.parse(out.trim().split("\n").pop() as string) as { summary_id: number };
}

export function tinker(code: string): string {
  return execFileSync("php", ["artisan", "tinker", `--execute=${code}`], {
    cwd: backendDir,
    encoding: "utf8",
  });
}

export function seedLecture(
  userId: number,
  fields: { status: string; title: string; failure?: string },
): number {
  const failure = fields.failure ? `'${fields.failure}'` : "null";
  const out = tinker(
    `$c = App\\Models\\Course::firstOrCreate(['user_id'=>${userId},'name'=>'B5 course']); $l = App\\Models\\Lecture::create(['user_id'=>${userId},'course_id'=>$c->id,'title'=>'${fields.title}','lecture_no'=>1,'language'=>'en','audio_path'=>'lectures/e2e-missing.wav','audio_mime'=>'audio/wav','audio_size'=>10,'status'=>'${fields.status}','failure_reason'=>${failure},'processing_started_at'=>now()]); echo 'ID='.$l->id;`,
  );
  const match = /ID=(\d+)/.exec(out);
  if (!match) throw new Error(`seed failed: ${out}`);
  return Number(match[1]);
}

/**
 * Uses up `used` uploads of the CURRENT allowance period. Paid plans count monthly (usage counter); the Free plan counts
 * weekly (client decision 2026-11-27), so each upload is a real lecture that reserves a weekly slot through the same
 * UploadQuota service the API uses. Intended for Free-plan users (the only caller): on a paid plan the reservation would
 * also bump the monthly counter a second time.
 */
export function setUploadsUsed(userId: number, used: number) {
  tinker(
    `App\\Models\\UsageCounter::updateOrCreate(['user_id'=>${userId},'period'=>now()->format('Y-m')],['uploads_used'=>${used}]); $u = App\\Models\\User::find(${userId}); $c = App\\Models\\Course::firstOrCreate(['user_id'=>${userId},'name'=>'Quota fill course']); for ($i = 1; $i <= ${used}; $i++) { $l = App\\Models\\Lecture::create(['user_id'=>${userId},'course_id'=>$c->id,'title'=>'Quota fill '.$i,'lecture_no'=>$i,'language'=>'en','audio_path'=>'lectures/e2e-fill.wav','audio_mime'=>'audio/wav','audio_size'=>10,'status'=>'ready']); app(App\\Services\\UploadQuota::class)->reserve($u, $l); } echo 'OK';`,
  );
}

/** Minimal valid PCM WAV (8 kHz mono 16-bit) of the given length in seconds. */
export function wav(seconds: number): Buffer {
  const data = Buffer.alloc(16000 * seconds);
  const header = Buffer.alloc(44);
  header.write("RIFF", 0);
  header.writeUInt32LE(36 + data.length, 4);
  header.write("WAVEfmt ", 8);
  header.writeUInt32LE(16, 16);
  header.writeUInt16LE(1, 20);
  header.writeUInt16LE(1, 22);
  header.writeUInt32LE(8000, 24);
  header.writeUInt32LE(16000, 28);
  header.writeUInt16LE(2, 32);
  header.writeUInt16LE(16, 34);
  header.write("data", 36);
  header.writeUInt32LE(data.length, 40);
  return Buffer.concat([header, data]);
}
