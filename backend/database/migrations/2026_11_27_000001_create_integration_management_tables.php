<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Integration Management framework: generic, provider-agnostic tables. A new provider never needs a new
 * table; its fields live in the JSON columns and are validated against the provider's registered schema.
 *
 * Purely additive: no existing table is touched.
 */
return new class extends Migration
{
    public function up(): void
    {
        // One row per (integration, environment). "enabled" is null until an admin or the importer takes the
        // integration over: null means "not database-managed, keep using the server environment".
        Schema::create('integration_configs', function (Blueprint $table) {
            $table->id();
            $table->string('integration_key', 64);
            $table->string('environment', 32);
            $table->boolean('enabled')->nullable();
            $table->unsignedBigInteger('active_version_id')->nullable();
            $table->unsignedBigInteger('pending_version_id')->nullable();
            // Optimistic concurrency: every write names the lock_version it read.
            $table->unsignedInteger('lock_version')->default(1);
            $table->string('source', 24)->default('environment'); // environment | database | imported
            $table->unsignedSmallInteger('schema_version')->default(1);
            $table->foreignId('updated_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamps();

            $table->unique(['integration_key', 'environment'], 'integration_configs_key_env_unique');
        });

        // Immutable once written, except status and the test fields. Secrets are only ever stored encrypted.
        Schema::create('integration_versions', function (Blueprint $table) {
            $table->id();
            $table->string('integration_key', 64);
            $table->string('environment', 32);
            $table->unsignedInteger('version');
            $table->string('status', 16)->default('pending'); // pending | active | superseded | failed | revoked
            $table->json('settings')->nullable();            // non-sensitive fields
            $table->longText('secrets_encrypted')->nullable(); // JSON {field: envelope}; envelopes are authenticated ciphertext
            $table->json('secret_masks')->nullable();        // {field: "abcd••••wxyz"} safe previews, never derivable into the secret
            $table->json('cleared_fields')->nullable();     // secrets removed on purpose (so env is not silently used again)
            $table->string('encryption_key_version', 16)->nullable();
            $table->string('source', 24)->default('database');
            $table->string('test_status', 24)->nullable();   // result of the last test OF THIS VERSION
            $table->timestamp('tested_at')->nullable();
            $table->foreignId('created_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamp('activated_at')->nullable();
            $table->timestamp('secrets_erased_at')->nullable();
            $table->timestamps();

            $table->unique(['integration_key', 'environment', 'version'], 'integration_versions_unique');
            $table->index(['integration_key', 'environment', 'status'], 'integration_versions_status_idx');
        });

        Schema::create('integration_health', function (Blueprint $table) {
            $table->id();
            $table->string('integration_key', 64);
            $table->string('environment', 32);
            $table->string('status', 32)->default('not_tested');
            $table->unsignedInteger('config_version')->nullable();
            $table->timestamp('last_tested_at')->nullable();
            $table->timestamp('last_success_at')->nullable();
            $table->timestamp('last_failure_at')->nullable();
            $table->unsignedInteger('latency_ms')->nullable();
            $table->unsignedInteger('consecutive_failures')->default(0);
            $table->string('last_error_category', 32)->nullable();
            $table->string('last_error_message', 500)->nullable(); // sanitized
            $table->json('checks')->nullable();                     // sanitized per-check results
            $table->timestamps();

            $table->unique(['integration_key', 'environment'], 'integration_health_unique');
        });

        Schema::create('integration_test_results', function (Blueprint $table) {
            $table->id();
            $table->string('integration_key', 64);
            $table->string('environment', 32);
            $table->unsignedBigInteger('version_id')->nullable();
            $table->unsignedInteger('config_version')->nullable();
            $table->string('status', 32);
            $table->unsignedInteger('latency_ms')->nullable();
            $table->json('checks')->nullable();
            $table->string('trigger', 16)->default('manual'); // manual | candidate | scheduled
            $table->foreignId('requested_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamp('created_at')->useCurrent();

            $table->index(['integration_key', 'environment', 'created_at'], 'integration_tests_idx');
        });

        // Aggregated sanitized errors: one row per (integration, operation, category, version), counted.
        Schema::create('integration_errors', function (Blueprint $table) {
            $table->id();
            $table->string('integration_key', 64);
            $table->string('environment', 32);
            $table->string('operation', 64);
            $table->string('category', 32);
            $table->string('message', 500);
            $table->unsignedInteger('config_version')->nullable();
            $table->unsignedInteger('occurrences')->default(1);
            $table->string('reference', 24);
            $table->timestamp('first_seen_at')->useCurrent();
            $table->timestamp('last_seen_at')->useCurrent();

            $table->index(['integration_key', 'environment', 'last_seen_at'], 'integration_errors_idx');
        });

        // Append-only. The model refuses update/delete; no API route can change a row.
        Schema::create('integration_audit_logs', function (Blueprint $table) {
            $table->id();
            $table->string('integration_key', 64)->nullable();
            $table->string('environment', 32)->nullable();
            $table->foreignId('admin_id')->nullable()->constrained('users')->nullOnDelete();
            $table->string('admin_email', 190)->nullable();
            $table->string('action', 48);
            $table->string('status', 24)->default('success');
            $table->json('changed_fields')->nullable(); // names only, never values
            $table->unsignedInteger('config_version')->nullable();
            $table->string('detail', 500)->nullable();   // sanitized
            $table->string('ip', 45)->nullable();
            $table->timestamp('created_at')->useCurrent();

            $table->index(['integration_key', 'created_at'], 'integration_audit_key_idx');
            $table->index(['admin_id', 'created_at'], 'integration_audit_admin_idx');
            $table->index(['action', 'created_at'], 'integration_audit_action_idx');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('integration_audit_logs');
        Schema::dropIfExists('integration_errors');
        Schema::dropIfExists('integration_test_results');
        Schema::dropIfExists('integration_health');
        Schema::dropIfExists('integration_versions');
        Schema::dropIfExists('integration_configs');
    }
};
