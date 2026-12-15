<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

class BannerSetting extends Model
{
    protected $fillable = [
        'campaign_title_banner',
        'referral_program_banner',
        'experience_type_banner',
        'product_type_banner',
        'pr_type_banner',
    ];

    public static function current(): self
    {
        return static::firstOrCreate(['id' => 1]);
    }
}
