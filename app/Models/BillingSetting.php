<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

class BillingSetting extends Model
{
    protected $fillable = ['invoice_enabled'];

    protected function casts(): array
    {
        return ['invoice_enabled' => 'boolean'];
    }

    public static function current(): self
    {
        return static::firstOrCreate(['id' => 1], ['invoice_enabled' => true]);
    }
}
