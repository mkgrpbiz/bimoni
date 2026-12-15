<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('campaign_billing_records', function (Blueprint $table) {
            $table->id();
            $table->foreignId('campaign_id')->constrained()->cascadeOnDelete();
            $table->unsignedSmallInteger('payment_year');
            $table->unsignedTinyInteger('payment_month');
            $table->unsignedInteger('confirmed_count')->default(0);
            $table->unsignedInteger('expense')->default(0);
            $table->text('note')->nullable();
            $table->boolean('is_all_denied')->default(false);
            $table->foreignId('updated_by')->nullable()->constrained('admins')->nullOnDelete();
            $table->timestamps();

            $table->unique(['campaign_id', 'payment_year', 'payment_month'], 'cbr_unique');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('campaign_billing_records');
    }
};
