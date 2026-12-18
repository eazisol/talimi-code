<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        // Append-only history of the commission calculation setting. The newest row is the active one; with no rows the
        // config/commission.php defaults (15 % percentage) keep applying, so nothing changes until an admin saves a setting.
        Schema::create('commission_settings', function (Blueprint $table) {
            $table->id();
            $table->string('model', 16); // percentage | fixed
            $table->decimal('percentage_rate', 5, 4)->default(0.15);
            $table->unsignedInteger('fixed_fee_cents')->default(0);
            $table->string('currency', 3)->default('ILS');
            $table->text('note')->nullable();
            $table->foreignId('changed_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamps();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('commission_settings');
    }
};
