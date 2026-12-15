<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

class BillingCarryover extends Model
{
    protected $fillable = ['year', 'month', 'amount', 'updated_by'];

    // 指定の支払い月の「繰り越し金（入り）」。その前月分として保存された金額を返す
    // （そのまま翌月の繰り越し金として自動反映される仕様のため）
    public static function incomingFor(int $year, int $month): int
    {
        $prev = \Carbon\Carbon::createFromDate($year, $month, 1)->subMonthNoOverflow();
        return (int) (static::where('year', $prev->year)->where('month', $prev->month)->value('amount') ?? 0);
    }
}
