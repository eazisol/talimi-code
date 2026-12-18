<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Stripe TEST and LIVE environments side by side. Additive and irreversible on purpose (no data is rewritten except the
 * backfill of the environment of rows that already exist, which were all created in test mode).
 *  - users.stripe_customer_id stays the TEST customer; stripe_customer_id_live is the LIVE one (customers never cross environments).
 *  - subscriptions.stripe_mode freezes the environment a subscription was created in.
 *  - stripe_verifications records which environment/credential passed a connection or webhook check (fingerprints only, never keys).
 *  - provider_payout_accounts.stripe_mode: Connect accounts are per environment (unique per provider+environment).
 *  - provider_ledger_entries.stripe_transfer_id: the Stripe transfer of a paid payout row.
 *  - plans.audience separates student plans from provider plans; orders.chat_offer_id links a paid chat package.
 */
return new class extends Migration
{
    public function up(): void
    {
        // Every step is guarded: MySQL DDL is not transactional, so an interrupted run (or a rollback, which is a no-op by design)
        // followed by a re-run must finish the job without failing on what already exists.
        if (! Schema::hasColumn('users', 'stripe_customer_id_live')) {
            Schema::table('users', fn (Blueprint $t) => $t->string('stripe_customer_id_live', 64)->nullable()->after('stripe_customer_id'));
        }
        if (! Schema::hasColumn('subscriptions', 'stripe_mode')) {
            Schema::table('subscriptions', fn (Blueprint $t) => $t->string('stripe_mode', 8)->nullable()->after('stripe_subscription_id'));
        }
        DB::table('subscriptions')->whereNotNull('stripe_subscription_id')->whereNull('stripe_mode')->update(['stripe_mode' => 'test']);
        if (! Schema::hasTable('stripe_verifications')) {
            Schema::create('stripe_verifications', function (Blueprint $t) {
                $t->id();
                $t->string('mode', 8);
                $t->string('kind', 16); // connection | webhook
                $t->string('fingerprint', 64);
                $t->timestamp('passed_at');
                $t->timestamps();
                $t->unique(['mode', 'kind']);
            });
        }
        if (! Schema::hasColumn('plans', 'audience')) {
            Schema::table('plans', fn (Blueprint $t) => $t->string('audience', 16)->default('student')->after('code'));
        }
        if (! Schema::hasColumn('orders', 'chat_offer_id')) {
            Schema::table('orders', fn (Blueprint $t) => $t->unsignedBigInteger('chat_offer_id')->nullable()->index());
        }
        // Connect accounts exist per environment (a test account is never a live account).
        if (! Schema::hasColumn('provider_payout_accounts', 'stripe_mode')) {
            Schema::table('provider_payout_accounts', function (Blueprint $t) {
                $t->string('stripe_mode', 8)->default('test')->after('user_id');
                $t->dropUnique(['user_id']);
                $t->unique(['user_id', 'stripe_mode']);
            });
        }
        if (! Schema::hasColumn('provider_ledger_entries', 'stripe_transfer_id')) {
            Schema::table('provider_ledger_entries', fn (Blueprint $t) => $t->string('stripe_transfer_id', 120)->nullable()->after('entry_key'));
        }
    }

    public function down(): void
    {
        // intentionally empty: payment records are never dropped by a rollback
    }
};
