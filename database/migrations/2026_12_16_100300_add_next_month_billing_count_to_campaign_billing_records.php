<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('campaign_billing_records', function (Blueprint $table) {
            $table->unsignedInteger('next_month_billing_count')->nullable()->after('confirmed_count');
        });
    }

    public function down(): void
    {
        Schema::table('campaign_billing_records', function (Blueprint $table) {
            $table->dropColumn('next_month_billing_count');
        });
    }
};
