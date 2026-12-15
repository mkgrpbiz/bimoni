<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

class BillingInvoiceSetting extends Model
{
    protected $fillable = ['year', 'month', 'invoice_enabled'];

    protected function casts(): array
    {
        return ['invoice_enabled' => 'boolean'];
    }

    // 指定月の設定が無ければON（通常の売上金額）をデフォルトとする
    public static function enabledFor(int $year, int $month): bool
    {
        $value = static::where('year', $year)->where('month', $month)->value('invoice_enabled');
        return $value === null ? true : (bool) $value;
    }
}
