<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

// Stripe (test mode first). Additive: the existing orders/subscriptions rows and every historical value stay untouched.
// orders becomes the single transaction record (subscription OR provider session); plan_id turns nullable for sessions and
// status becomes a plain string so refunded / partially_refunded / expired can be stored.
return new class extends Migration
{
    public function up(): void
    {
        // Each step is guarded (MySQL DDL is not transactional; a rollback is a no-op by design): a re-run finishes the job.
        Schema::table('orders', function (Blueprint $t) {
            $t->unsignedBigInteger('plan_id')->nullable()->change();
            $t->string('status', 30)->default('pending')->change();
        });
        if (! Schema::hasColumn('orders', 'kind')) {
        Schema::table('orders', function (Blueprint $t) {
            $t->string('kind', 20)->default('subscription')->index(); // subscription | session
            $t->unsignedBigInteger('session_id')->nullable()->index();
            $t->string('billing_interval', 10)->nullable(); // monthly | yearly
            $t->json('pricing_snapshot')->nullable(); // CheckoutCalculator::breakdown() at checkout: never recalculated
            $t->integer('buyer_total_minor')->nullable();
            $t->integer('vat_minor')->default(0);
            $t->integer('processing_fee_minor')->default(0);
            $t->integer('commission_minor')->default(0);
            $t->integer('provider_net_minor')->default(0);
            $t->integer('refunded_minor')->default(0);
            $t->string('mode', 10)->nullable(); // test | live
            $t->string('stripe_session_id', 120)->nullable()->unique();
            $t->string('stripe_payment_intent_id', 120)->nullable()->index();
            $t->string('stripe_subscription_id', 120)->nullable()->index();
            $t->string('stripe_invoice_id', 120)->nullable()->index();
            $t->string('stripe_charge_id', 120)->nullable();
            $t->string('invoice_number', 40)->nullable()->unique();
            $t->text('receipt_url')->nullable();
            $t->string('failure_code', 80)->nullable();
            $t->string('failure_message', 255)->nullable();
            $t->string('retry_of', 20)->nullable(); // order id this attempt retries
            $t->timestamp('paid_at')->nullable();
            $t->timestamp('expires_at')->nullable();
        });
        }

        if (! Schema::hasColumn('users', 'stripe_customer_id')) {
            Schema::table('users', fn (Blueprint $t) => $t->string('stripe_customer_id', 120)->nullable()->index());
        }

        if (! Schema::hasColumn('subscriptions', 'stripe_subscription_id')) {
        Schema::table('subscriptions', function (Blueprint $t) {
            $t->string('stripe_subscription_id', 120)->nullable()->unique();
            $t->string('billing_interval', 10)->nullable();
            $t->string('currency', 3)->nullable();
            $t->unsignedBigInteger('pending_plan_id')->nullable(); // a downgrade scheduled for the period end
            $t->timestamp('pending_change_at')->nullable();
            $t->string('payment_state', 20)->default('ok'); // ok | past_due
            $t->json('pricing_snapshot')->nullable(); // the agreed price breakdown: later setting changes never alter it
            $t->integer('buyer_total_minor')->nullable();
        });
        }

        if (! Schema::hasTable('stripe_events')) {
        Schema::create('stripe_events', function (Blueprint $t) {
            $t->id();
            $t->string('event_id', 120)->unique(); // Stripe's evt_...: the idempotency key
            $t->string('type', 80)->index();
            $t->boolean('livemode')->default(false);
            $t->string('status', 20)->default('received'); // received | processed | ignored | failed
            $t->unsignedSmallInteger('attempts')->default(0);
            $t->string('error', 255)->nullable();
            $t->json('payload')->nullable(); // sanitised: ids and amounts only
            $t->timestamp('received_at')->nullable();
            $t->timestamp('processed_at')->nullable();
        });
        }

        if (! Schema::hasTable('order_refunds')) {
        Schema::create('order_refunds', function (Blueprint $t) {
            $t->id();
            $t->foreignId('order_id')->constrained()->cascadeOnDelete();
            $t->unsignedBigInteger('requested_by')->nullable();
            $t->integer('amount_minor');
            $t->string('currency', 3);
            $t->string('reason', 30);
            $t->string('status', 20)->default('pending'); // pending | succeeded | failed | canceled
            $t->string('stripe_refund_id', 120)->nullable()->unique();
            $t->string('idempotency_key', 80)->unique();
            $t->integer('commission_returned_minor')->default(0);
            $t->integer('provider_clawback_minor')->default(0);
            $t->string('note', 255)->nullable();
            $t->string('failure_reason', 120)->nullable();
            $t->json('snapshot')->nullable();
            $t->timestamps();
        });
        }

        if (! Schema::hasTable('provider_ledger_entries')) {
        Schema::create('provider_ledger_entries', function (Blueprint $t) {
            $t->id();
            $t->unsignedBigInteger('provider_id')->index(); // users.id of the provider
            $t->foreignId('order_id')->nullable()->constrained()->nullOnDelete();
            $t->string('type', 20); // earning | commission | refund_clawback | payout
            $t->integer('amount_minor'); // signed: earnings positive, clawbacks and payouts negative
            $t->string('currency', 3);
            $t->string('status', 20)->default('pending'); // pending | available | paid | reversed
            $t->timestamp('available_at')->nullable();
            $t->string('entry_key', 80)->unique(); // idempotency: one entry per order + type (+ refund)
            $t->timestamps();
        });
        }

        if (! Schema::hasTable('provider_payout_accounts')) {
        Schema::create('provider_payout_accounts', function (Blueprint $t) {
            $t->id();
            $t->unsignedBigInteger('user_id')->unique();
            $t->string('stripe_account_id', 120)->nullable()->unique();
            $t->string('country', 2)->nullable();
            $t->boolean('details_submitted')->default(false);
            $t->boolean('charges_enabled')->default(false);
            $t->boolean('payouts_enabled')->default(false);
            $t->string('status', 20)->default('not_started'); // not_started | onboarding | restricted | active
            $t->timestamps();
        });
        }
    }

    public function down(): void
    {
        // Intentionally irreversible: financial history must not be dropped by a rollback.
    }
};
