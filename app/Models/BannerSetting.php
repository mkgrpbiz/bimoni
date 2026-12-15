<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

class BannerSetting extends Model
{
    protected $fillable = ['campaign_title_banner', 'referral_program_banner'];

    public static function current(): self
    {
        return static::firstOrCreate(['id' => 1]);
    }
}
