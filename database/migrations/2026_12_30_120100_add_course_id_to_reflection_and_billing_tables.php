<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('campaign_approval_reflections', function (Blueprint $table) {
            $table->foreignId('course_id')->nullable()->after('campaign_id')->constrained('campaign_courses')->nullOnDelete();
        });
        Schema::table('campaign_approval_reflections', function (Blueprint $table) {
            $table->unique(['campaign_id', 'course_id', 'period_year', 'period_month'], 'car_unique_v2');
            $table->dropUnique('car_unique');
            $table->renameIndex('car_unique_v2', 'car_unique');
        });

        Schema::table('campaign_billing_records', function (Blueprint $table) {
            $table->foreignId('course_id')->nullable()->after('campaign_id')->constrained('campaign_courses')->nullOnDelete();
        });
        Schema::table('campaign_billing_records', function (Blueprint $table) {
            $table->unique(['campaign_id', 'course_id', 'payment_year', 'payment_month'], 'cbr_unique_v2');
            $table->dropUnique('cbr_unique');
            $table->renameIndex('cbr_unique_v2', 'cbr_unique');
        });
    }

    public function down(): void
    {
        Schema::table('campaign_approval_reflections', function (Blueprint $table) {
            $table->unique(['campaign_id', 'period_year', 'period_month'], 'car_unique_v1');
            $table->dropUnique('car_unique');
            $table->renameIndex('car_unique_v1', 'car_unique');
            $table->dropConstrainedForeignId('course_id');
        });

        Schema::table('campaign_billing_records', function (Blueprint $table) {
            $table->unique(['campaign_id', 'payment_year', 'payment_month'], 'cbr_unique_v1');
            $table->dropUnique('cbr_unique');
            $table->renameIndex('cbr_unique_v1', 'cbr_unique');
            $table->dropConstrainedForeignId('course_id');
        });
    }
};
