<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

class CampaignBillingRecord extends Model
{
    protected $fillable = [
        'campaign_id', 'payment_year', 'payment_month',
        'confirmed_count', 'expense', 'note', 'is_all_denied', 'updated_by',
    ];

    protected function casts(): array
    {
        return ['is_all_denied' => 'boolean'];
    }

    public function campaign() { return $this->belongsTo(Campaign::class); }
    public function updatedBy() { return $this->belongsTo(Admin::class, 'updated_by'); }
}
