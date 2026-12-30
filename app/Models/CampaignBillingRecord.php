<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

class CampaignBillingRecord extends Model
{
    protected $fillable = [
        'campaign_id', 'course_id', 'payment_year', 'payment_month',
        'confirmed_count', 'next_month_billing_count', 'expense', 'note', 'is_done', 'updated_by',
    ];

    protected function casts(): array
    {
        return ['is_done' => 'boolean'];
    }

    public function campaign() { return $this->belongsTo(Campaign::class); }
    public function course() { return $this->belongsTo(CampaignCourse::class); }
    public function updatedBy() { return $this->belongsTo(Admin::class, 'updated_by'); }
}
