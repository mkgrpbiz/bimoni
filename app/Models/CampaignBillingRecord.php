<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

class CampaignBillingRecord extends Model
{
    protected $fillable = [
        'campaign_id', 'payment_year', 'payment_month',
        'confirmed_count', 'next_month_billing_count', 'expense', 'note', 'updated_by',
    ];

    public function campaign() { return $this->belongsTo(Campaign::class); }
    public function updatedBy() { return $this->belongsTo(Admin::class, 'updated_by'); }
}
