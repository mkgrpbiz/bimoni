<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

return new class extends Migration
{
    public function up(): void
    {
        // status ENUM に maker_cancelled（Mキャンセル=メーカー都合のキャンセル）を追加。
        // 応募管理内の扱いはcancelledと同じ（完了系グループに分類・ロック対象外等）だが、
        // 画面上は区別して集計・一覧表示する
        DB::statement("ALTER TABLE applications MODIFY COLUMN status ENUM(
            'pending','line_contacted','scheduled','confirming',
            'completed','reported','approved','point_granted','cancelled','maker_cancelled'
        ) NOT NULL DEFAULT 'pending'");
    }

    public function down(): void
    {
        DB::statement("ALTER TABLE applications MODIFY COLUMN status ENUM(
            'pending','line_contacted','scheduled','confirming',
            'completed','reported','approved','point_granted','cancelled'
        ) NOT NULL DEFAULT 'pending'");
    }
};
