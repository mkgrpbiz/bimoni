<?php

namespace App\Console\Commands;

use App\Models\Application;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;

class ReshuffleLotteryOrder extends Command
{
    protected $signature   = 'applications:reshuffle-lottery';
    protected $description = '応募中（pending）の案内順抽選（lottery_order）を毎朝振り直す';

    public function handle(): void
    {
        // lottery_orderが負の値は「固定枠」（広告主都合等でスタッフが手動で優先案内対象として
        // 応募リスト上部に固定したもの）。RAND()は常に0〜1を返すため負の値になることはなく、
        // 通常の抽選対象と衝突しない。固定を解除したい場合は該当行のlottery_orderを
        // 0〜1の値に戻せば次回の振り直しから通常の抽選対象に戻る（2026-12-14追加）
        $count = Application::where('status', 'pending')
            ->where('lottery_order', '>=', 0)
            ->update(['lottery_order' => DB::raw('RAND()')]);
        $this->info("抽選を振り直しました: {$count}件");
    }
}
