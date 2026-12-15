<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('campaign_approval_reflections', function (Blueprint $table) {
            $table->boolean('referral_all_denied')->default(false)->after('is_all_denied');
        });
    }

    public function down(): void
    {
        Schema::table('campaign_approval_reflections', function (Blueprint $table) {
            $table->dropColumn('referral_all_denied');
        });
    }
};
