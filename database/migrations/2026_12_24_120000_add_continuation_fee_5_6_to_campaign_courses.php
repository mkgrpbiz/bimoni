<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('campaign_courses', function (Blueprint $table) {
            // 5回前提・6回前提コースに対応するため、継続前提/単発+継続判定有の
            // 継続回数上限を4回から6回まで拡張する
            $table->unsignedInteger('continuation_fee_5')->nullable()->after('continuation_fee_4');
            $table->unsignedInteger('continuation_fee_6')->nullable()->after('continuation_fee_5');
        });
    }

    public function down(): void
    {
        Schema::table('campaign_courses', function (Blueprint $table) {
            $table->dropColumn(['continuation_fee_5', 'continuation_fee_6']);
        });
    }
};
