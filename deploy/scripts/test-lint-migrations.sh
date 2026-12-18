#!/usr/bin/env bash
# Regression test for deploy/scripts/lint-migrations.sh on a throw-away git repository: positive cases (must be flagged destructive)
# and negative cases (must not). No network, no database, no project file is touched.
set -uo pipefail
here="$(cd "$(dirname "${BASH_SOURCE[0]}")" && pwd)"; lint="$here/lint-migrations.sh"
work="$(mktemp -d)"; trap 'rm -rf "$work"' EXIT
cd "$work"; git init -q . ; git config user.email t@example.invalid; git config user.name t
mkdir -p backend/database/migrations; echo base > backend/base.txt; git add -A; git commit -q -m base
pass=0; failn=0
# case <name> <expected destructive true|false> <file body>
case_() {
  local name="$1" expect="$2" body="$3" f="backend/database/migrations/2026_01_01_000000_t.php"
  git reset -q --hard HEAD; printf '%s\n' "$body" > "$f"; git add -A; git commit -q -m "case $name"
  local out; out="$(BASE_SHA=HEAD~1 HEAD_SHA=HEAD GITHUB_OUTPUT=/dev/stdout bash "$lint" 2>/dev/null | grep '^destructive=' | tail -1)"
  if [[ "$out" == "destructive=$expect" ]]; then echo "PASS  $name -> $out"; pass=$((pass+1)); else echo "FAIL  $name -> $out (expected destructive=$expect)"; failn=$((failn+1)); fi
}
create_only='<?php
return new class extends Migration {
    public function up(): void { Schema::create("t", function (Blueprint $table) { $table->id(); $table->string("a"); }); }
    public function down(): void
    {
        Schema::dropIfExists("t");
    }
};'
case_ "create table, dropIfExists only in down()" false "$create_only"
case_ "dropColumn only in down()" false '<?php
return new class extends Migration {
    public function up(): void { Schema::table("t", function ($table) { $table->string("b")->nullable(); }); }
    public function down(): void { Schema::table("t", function ($table) { $table->dropColumn("b"); }); }
};'
case_ "no down() at all, additive up()" false '<?php
return new class extends Migration { public function up(): void { Schema::table("t", fn ($t) => $t->string("c")->nullable()); } };'
case_ "dropColumn in up()" true '<?php
return new class extends Migration {
    public function up(): void { Schema::table("t", function ($table) { $table->dropColumn("a"); }); }
    public function down(): void { Schema::table("t", function ($table) { $table->string("a")->nullable(); }); }
};'
case_ "Schema::dropIfExists in up()" true '<?php
return new class extends Migration {
    public function up(): void { Schema::dropIfExists("old"); }
    public function down(): void { }
};'
case_ "truncate in up()" true '<?php
return new class extends Migration {
    public function up(): void { DB::table("t")->truncate(); }
    public function down(): void { }
};'
case_ "delete via DB::table in up()" true '<?php
return new class extends Migration {
    public function up(): void { DB::table("t")->where("x", 1)->delete(); }
    public function down(): void { }
};'
case_ "raw DROP statement in up()" true '<?php
return new class extends Migration {
    public function up(): void { DB::statement("DROP TABLE t"); }
    public function down(): void { }
};'
case_ "dropForeign in up()" true '<?php
return new class extends Migration {
    public function up(): void { Schema::table("t", function ($table) { $table->dropForeign(["u"]); }); }
    public function down(): void { }
};'
case_ "destructive op in a helper method called by up()" true '<?php
return new class extends Migration {
    public function up(): void { $this->clean(); }
    private function clean(): void { Schema::table("t", fn ($t) => $t->dropColumn("a")); }
    public function down(): void { }
};'
case_ "down() declared BEFORE up(), destructive up() (fail-safe: whole file scanned)" true '<?php
return new class extends Migration {
    public function down(): void { Schema::dropIfExists("t"); }
    public function up(): void { Schema::table("t", fn ($t) => $t->dropColumn("a")); }
};'
case_ "unbalanced braces after down() (fail-safe: whole file scanned)" true '<?php
return new class extends Migration {
    public function up(): void { Schema::table("t", fn ($t) => $t->dropColumn("a")); }
    public function down(): void { // {
        Schema::dropIfExists("t");
};'
case_ "down() with extra destructive ops is ignored but a destructive up() next to it is still caught" true '<?php
return new class extends Migration {
    public function up(): void
    {
        Schema::table("t", function ($table) {
            $table->dropColumn("legacy");
        });
    }
    public function down(): void
    {
        Schema::dropIfExists("t");
    }
};'
echo; echo "Migration lint test: $pass passed, $failn failed"
[[ "$failn" -eq 0 ]]
