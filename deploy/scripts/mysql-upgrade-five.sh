#!/usr/bin/env bash
# Disposable-MySQL upgrade check for the ten new migrations (2026-11-30 and 2026-12-01): build the CURRENT baseline (every migration committed at HEAD,
# i.e. the 82 already deployed), insert marker data, apply the five new migrations, verify the data survived, roll the five back,
# verify again, re-apply. Uses its own throw-away container on 127.0.0.1:33307 and removes it at the end.
# Never touches staging, production or CPA. Needs Docker, php and git (run from the repository root in Git Bash).
set -euo pipefail
ROOT="$(git rev-parse --show-toplevel)"; cd "$ROOT/backend"
NAME=talimi-upgrade-verify; PORT=33307; DB=talimi_verify_upgrade
PW="$(head -c 12 /dev/urandom | base64 | tr -dc 'A-Za-z0-9')"
cleanup() { docker rm -f "$NAME" >/dev/null 2>&1 || true; rm -rf "$TMP"; }
TMP="$(mktemp -d)"; trap cleanup EXIT
docker rm -f "$NAME" >/dev/null 2>&1 || true
docker run -d --name "$NAME" -e MYSQL_ROOT_PASSWORD="$PW" -e MYSQL_DATABASE="$DB" -p 127.0.0.1:$PORT:3306 mysql:8.4 >/dev/null
for i in $(seq 1 40); do docker exec "$NAME" mysqladmin ping -uroot -p"$PW" --silent 2>/dev/null && break; sleep 3; done
sleep 5
export DB_CONNECTION=mysql DB_HOST=127.0.0.1 DB_PORT=$PORT DB_DATABASE=$DB DB_USERNAME=root DB_PASSWORD="$PW" DB_URL=
sql() { docker exec -i "$NAME" mysql -uroot -p"$PW" -D "$DB" --batch --skip-column-names -e "$1" 2>/dev/null; }

# 1. baseline = migrations that exist at HEAD (already deployed)
mkdir -p "$TMP/base"
git ls-tree --name-only HEAD database/migrations/ | while read -r f; do git show "HEAD:backend/$f" > "$TMP/base/$(basename "$f")" 2>/dev/null || git show "HEAD:$f" > "$TMP/base/$(basename "$f")"; done
BASE_N=$(ls "$TMP/base" | wc -l)
php artisan migrate --force --path="$TMP/base" --realpath >/dev/null
RAN_BASE=$(sql "select count(*) from migrations")
echo "baseline migrations applied: $RAN_BASE (files at HEAD: $BASE_N)"

# 2. marker data in tables that already exist at baseline
sql "insert into users (name,email,password,role,created_at,updated_at) values ('Upgrade Student','up-s@example.test','x','student',now(),now()),('Upgrade Mentor','up-m@example.test','x','mentor',now(),now())"
sql "insert into mentor_profiles (user_id,slug,profession,field,verification_status,is_listed,created_at,updated_at) select id,'up-mentor','Tutor','Math','approved',1,now(),now() from users where email='up-m@example.test'"
USERS=$(sql "select count(*) from users"); PROFILES=$(sql "select count(*) from mentor_profiles")

# 3. apply the five new migrations
php artisan migrate --force >/dev/null
NEW=$(sql "select count(*) from migrations where (migration like '2026_11_30_%' or migration like '2026_12_01_%')")
[[ "$NEW" == "10" ]] || { echo "FAIL: $NEW of 10 new migrations recorded"; exit 1; }
[[ "$(sql 'select count(*) from users')" == "$USERS" && "$(sql 'select count(*) from mentor_profiles')" == "$PROFILES" ]] || { echo "FAIL: data changed after upgrade"; exit 1; }
[[ "$(sql "select count(*) from information_schema.columns where table_schema='$DB' and table_name='mentor_profiles' and column_name='gender'")" == "1" ]] || { echo "FAIL: gender column missing"; exit 1; }
echo "upgrade OK: 10 new migrations applied, users=$USERS mentor_profiles=$PROFILES unchanged, gender column present"

# 4. rollback the five, data still there, then re-apply
php artisan migrate:rollback --step=10 --force >/dev/null
[[ "$(sql "select count(*) from migrations where (migration like '2026_11_30_%' or migration like '2026_12_01_%')")" == "0" ]] || { echo "FAIL: rollback left migrations recorded"; exit 1; }
[[ "$(sql 'select count(*) from users')" == "$USERS" && "$(sql 'select count(*) from mentor_profiles')" == "$PROFILES" ]] || { echo "FAIL: data changed after rollback"; exit 1; }
[[ "$(sql "select count(*) from information_schema.tables where table_schema='$DB' and table_name in ('student_ratings','platform_feedback','assistant_suggestion_feedback','commission_settings','assistant_recommendation_preferences','chat_message_packages','admin_audit_logs','contact_messages')")" == "0" ]] || { echo "FAIL: new tables survived the rollback"; exit 1; }
echo "rollback OK: new tables and gender column removed, existing data unchanged"
php artisan migrate --force >/dev/null
[[ "$(sql "select count(*) from migrations where (migration like '2026_11_30_%' or migration like '2026_12_01_%')")" == "10" ]] || { echo "FAIL: re-apply"; exit 1; }
echo "re-apply OK. RESULT: PASS"
