#!/usr/bin/env bash
# Disposable-MySQL verification of the 19 new migrations (release 2026-11-27): fresh, upgrade with data preserved, backup
# check, selective rollback of the last five and re-apply. NOT RUN YET: no MySQL was available on the development PC when this
# was written (Docker daemon off). Run it on a throw-away MySQL 8 server, NEVER on the staging/production/CPA database.
#
# Safety (the script refuses to continue if any of these is not true):
#   * the host is local (127.0.0.1 / localhost / ::1) unless ALLOW_NON_LOCAL=1 is set explicitly;
#   * it only ever creates and drops databases named talimi_verify_*  and never reads backend/.env (DB_* come from this script);
#   * admin credentials come from the environment, never from a file in the repository.
#
# Usage (from the repository root, Git Bash / Linux):
#   MYSQL_HOST=127.0.0.1 MYSQL_PORT=3306 MYSQL_ADMIN_USER=root MYSQL_ADMIN_PASSWORD=... bash deploy/scripts/mysql-verify.sh
# Optional: BASE_REF=<commit that holds the already-deployed migrations> (default HEAD), KEEP=1 to keep the databases for inspection.
set -euo pipefail

HOST="${MYSQL_HOST:-127.0.0.1}"; PORT="${MYSQL_PORT:-3306}"
ADMIN_USER="${MYSQL_ADMIN_USER:-root}"; export MYSQL_PWD="${MYSQL_ADMIN_PASSWORD:-}"
BASE_REF="${BASE_REF:-HEAD}"
STAMP="$(date +%Y%m%d%H%M%S)"
DB_UP="talimi_verify_up_${STAMP}"; DB_FRESH="talimi_verify_fresh_${STAMP}"
WORK="$(mktemp -d)"; ROOT="$(git rev-parse --show-toplevel)"
PASS=0; FAIL=0

case "$HOST" in 127.0.0.1|localhost|::1) ;; *) [[ "${ALLOW_NON_LOCAL:-}" == "1" ]] || { echo "REFUSED: host $HOST is not local (set ALLOW_NON_LOCAL=1 only for a disposable server)"; exit 2; };; esac
for db in "$DB_UP" "$DB_FRESH"; do [[ "$db" =~ ^talimi_verify_[a-z]+_[0-9]+$ ]] || { echo "REFUSED: unexpected database name $db"; exit 2; }; done

# Without local MySQL clients, run them inside the disposable container: MYSQL_DOCKER=<container name>
sql() {
  if [[ -n "${MYSQL_DOCKER:-}" ]]; then docker exec -i -e MYSQL_PWD="$MYSQL_PWD" "$MYSQL_DOCKER" mysql -h 127.0.0.1 -u "$ADMIN_USER" --batch --skip-column-names "$@"
  else mysql -h "$HOST" -P "$PORT" -u "$ADMIN_USER" --batch --skip-column-names "$@"; fi
}
dump() { # dump <database> <file>: same options as Deploy-Backend.ps1
  if [[ -n "${MYSQL_DOCKER:-}" ]]; then docker exec -e MYSQL_PWD="$MYSQL_PWD" "$MYSQL_DOCKER" mysqldump -h 127.0.0.1 -u "$ADMIN_USER" --single-transaction --routines --triggers --no-tablespaces "$1" > "$2"
  else mysqldump -h "$HOST" -P "$PORT" -u "$ADMIN_USER" --single-transaction --routines --triggers --no-tablespaces --result-file="$2" "$1"; fi
}
cleanup() { if [[ "${KEEP:-}" != "1" ]]; then sql -e "DROP DATABASE IF EXISTS \`$DB_UP\`; DROP DATABASE IF EXISTS \`$DB_FRESH\`;" 2>/dev/null || true; fi; rm -rf "$WORK"; }
trap cleanup EXIT
ok()  { echo "PASS  $1"; PASS=$((PASS+1)); }
bad() { echo "FAIL  $1"; FAIL=$((FAIL+1)); }
check() { if eval "$2"; then ok "$1"; else bad "$1"; fi; }

artisan() { # artisan <database> <args...>   (process env wins over backend/.env, so the real database is never used)
  local db="$1"; shift
  ( cd "$ROOT/backend" && DB_CONNECTION=mysql DB_HOST="$HOST" DB_PORT="$PORT" DB_DATABASE="$db" DB_USERNAME="$ADMIN_USER" DB_PASSWORD="${MYSQL_ADMIN_PASSWORD:-}" \
      CACHE_STORE=database QUEUE_CONNECTION=sync SESSION_DRIVER=array php artisan "$@" )
}

echo "MySQL server: $(sql -e 'SELECT VERSION()')  (expect 8.x)"
sql -e "CREATE DATABASE \`$DB_UP\` CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci; CREATE DATABASE \`$DB_FRESH\` CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci;"

# ---- 1. fresh: all 82 migrations on an empty database
artisan "$DB_FRESH" migrate --force >/dev/null
RAN="$(sql -e "SELECT COUNT(*) FROM \`$DB_FRESH\`.migrations")"
check "fresh migrate: 82 migrations recorded (got $RAN)" '[[ "$RAN" == "82" ]]'
check "fresh migrate: nothing pending" '[[ "$(artisan "$DB_FRESH" migrate:status | grep -c Pending || true)" == "0" ]]'

# ---- 2. upgrade: build the already-deployed schema (the migrations of $BASE_REF), add legacy data, then apply the 19 new ones
mkdir -p "$WORK/base"; git -C "$ROOT" archive "$BASE_REF" backend/database/migrations | tar -x -C "$WORK/base"
BASE_COUNT="$(ls "$WORK/base/backend/database/migrations" | wc -l | tr -d ' ')"
echo "baseline migrations at $BASE_REF: $BASE_COUNT (expect 63)"
artisan "$DB_UP" migrate --force --path="$WORK/base/backend/database/migrations" --realpath >/dev/null
artisan "$DB_UP" tinker --execute='
use Illuminate\Support\Facades\DB;
DB::table("users")->insert(["name"=>"Old Student","email"=>"old@example.test","password"=>"x","role"=>"student","status"=>"active","phone"=>"+972501234567","created_at"=>now(),"updated_at"=>now()]);
DB::table("users")->insert(["name"=>"Old Suspended","email"=>"susp@example.test","password"=>"x","role"=>"student","status"=>"suspended","created_at"=>now(),"updated_at"=>now()]);
DB::table("users")->insert(["name"=>"Old Mentor","email"=>"mentor@example.test","password"=>"x","role"=>"mentor","status"=>"active","created_at"=>now(),"updated_at"=>now()]);
$u=DB::table("users")->where("email","old@example.test")->value("id"); $m=DB::table("users")->where("email","mentor@example.test")->value("id");
DB::table("courses")->insert(["user_id"=>$u,"name"=>"Old course","created_at"=>now(),"updated_at"=>now()]); $c=DB::table("courses")->value("id");
DB::table("lectures")->insert(["user_id"=>$u,"course_id"=>$c,"title"=>"Old lecture","lecture_no"=>1,"language"=>"en","audio_path"=>"a.mp3","audio_mime"=>"audio/mpeg","audio_size"=>10,"status"=>"ready","created_at"=>now(),"updated_at"=>now()]);
DB::table("conversations")->insert(["student_id"=>$u,"mentor_id"=>$m,"created_at"=>now(),"updated_at"=>now()]); $cv=DB::table("conversations")->value("id");
DB::table("conversation_messages")->insert(["conversation_id"=>$cv,"sender_id"=>$u,"body"=>"hello","created_at"=>now(),"updated_at"=>now()]);
echo "seeded\n";' | grep -q seeded && ok "legacy data seeded into the baseline schema" || bad "seeding the legacy data"

# a backup exactly as the deployer takes it, and the same completeness test it applies
DUMP="$WORK/pre-upgrade.sql"
dump "$DB_UP" "$DUMP"
check "backup is complete (ends with 'Dump completed')" 'tail -n 3 "$DUMP" | grep -q "Dump completed"'
check "backup is not suspiciously small" '[[ "$(wc -c < "$DUMP")" -gt 1024 ]]'

NEW_ON_DISK=$(( $(ls "$ROOT/backend/database/migrations" | wc -l | tr -d ' ') - BASE_COUNT ))
echo "migrations pending for the upgrade: $NEW_ON_DISK (expect 19)"
artisan "$DB_UP" migrate --force >/dev/null
check "upgrade: all 19 applied, nothing pending" '[[ "$(artisan "$DB_UP" migrate:status | grep -c Pending || true)" == "0" ]]'
check "upgrade: legacy rows intact (users/lectures/messages)" '[[ "$(sql -e "SELECT (SELECT COUNT(*) FROM \`$DB_UP\`.users),(SELECT COUNT(*) FROM \`$DB_UP\`.lectures),(SELECT COUNT(*) FROM \`$DB_UP\`.conversation_messages)")" == "3	1	1" ]]'
check "upgrade: legacy statuses and the typed phone unchanged" '[[ "$(sql -e "SELECT GROUP_CONCAT(CONCAT(email,\":\",status,\":\",IFNULL(phone,\"-\")) ORDER BY id) FROM \`$DB_UP\`.users")" == "old@example.test:active:+972501234567,susp@example.test:suspended:-,mentor@example.test:active:-" ]]'
check "upgrade: users.status is a string column that accepts \"deactivated\"" '[[ "$(sql -e "SELECT DATA_TYPE FROM information_schema.COLUMNS WHERE TABLE_SCHEMA=\"$DB_UP\" AND TABLE_NAME=\"users\" AND COLUMN_NAME=\"status\"")" == "varchar" ]]'
for t in lecture_quota_slots chat_offers chat_offer_events phone_verifications whatsapp_group_participants whatsapp_match_reviews; do
  check "upgrade: table $t exists" '[[ "$(sql -e "SELECT COUNT(*) FROM information_schema.TABLES WHERE TABLE_SCHEMA=\"$DB_UP\" AND TABLE_NAME=\"'"$t"'\"")" == "1" ]]'
done
check "upgrade: a UNIQUE key exists on lecture_quota_slots (user, week, slot)" '[[ "$(sql -e "SELECT COUNT(DISTINCT INDEX_NAME) FROM information_schema.STATISTICS WHERE TABLE_SCHEMA=\"$DB_UP\" AND TABLE_NAME=\"lecture_quota_slots\" AND NON_UNIQUE=0 AND INDEX_NAME<>\"PRIMARY\"")" -ge "1" ]]'
check "upgrade: cache_locks table exists (Drive import lock)" '[[ "$(sql -e "SELECT COUNT(*) FROM information_schema.TABLES WHERE TABLE_SCHEMA=\"$DB_UP\" AND TABLE_NAME=\"cache_locks\"")" == "1" ]]'

# ---- 3. selective rollback of the LAST FIVE migrations only (never --step=19) on this scratch database, then re-apply
sql -e "UPDATE \`$DB_UP\`.users SET status='deactivated' WHERE email='susp@example.test'"
artisan "$DB_UP" migrate:rollback --step=5 --force >/dev/null
check "rollback of the last 5: new tables are gone" '[[ "$(sql -e "SELECT COUNT(*) FROM information_schema.TABLES WHERE TABLE_SCHEMA=\"$DB_UP\" AND TABLE_NAME IN (\"chat_offers\",\"lecture_quota_slots\",\"phone_verifications\")")" == "0" ]]'
check "rollback of the last 5: a deactivated account is mapped back to suspended, legacy data intact" '[[ "$(sql -e "SELECT status FROM \`$DB_UP\`.users WHERE email=\"susp@example.test\"")" == "suspended" && "$(sql -e "SELECT COUNT(*) FROM \`$DB_UP\`.lectures")" == "1" ]]'
check "the first 14 new migrations were NOT rolled back" '[[ "$(sql -e "SELECT COUNT(*) FROM information_schema.TABLES WHERE TABLE_SCHEMA=\"$DB_UP\" AND TABLE_NAME IN (\"whatsapp_groups\",\"integration_configs\",\"student_exams\")")" == "3" ]]'
artisan "$DB_UP" migrate --force >/dev/null
check "re-apply after rollback: nothing pending" '[[ "$(artisan "$DB_UP" migrate:status | grep -c Pending || true)" == "0" ]]'

echo; echo "RESULT: $PASS passed, $FAIL failed"
[[ "$FAIL" == "0" ]]
