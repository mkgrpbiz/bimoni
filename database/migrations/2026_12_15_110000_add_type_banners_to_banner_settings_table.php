<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('banner_settings', function (Blueprint $table) {
            $table->string('experience_type_banner')->nullable()->after('campaign_title_banner');
            $table->string('product_type_banner')->nullable()->after('experience_type_banner');
            $table->string('pr_type_banner')->nullable()->after('product_type_banner');
        });
    }

    public function down(): void
    {
        Schema::table('banner_settings', function (Blueprint $table) {
            $table->dropColumn(['experience_type_banner', 'product_type_banner', 'pr_type_banner']);
        });
    }
};
