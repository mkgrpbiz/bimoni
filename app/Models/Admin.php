<?php

namespace App\Models;

use Illuminate\Foundation\Auth\User as Authenticatable;
use Illuminate\Notifications\Notifiable;

class Admin extends Authenticatable
{
    use Notifiable;

    protected $fillable = ['name', 'email', 'password', 'role', 'accessible_menus'];

    protected $hidden = ['password', 'remember_token'];

    protected function casts(): array
    {
        return [
            'password'         => 'hashed',
            'accessible_menus' => 'array',
        ];
    }

    public function isAdmin(): bool
    {
        return $this->role === 'admin';
    }

    public function canAccessMenu(string $key): bool
    {
        if ($this->isAdmin()) return true;
        return in_array($key, $this->accessible_menus ?? []);
    }

    /**
     * サイドバー（resources/views/layouts/admin.blade.php）のメニュー表示順と同じ並び。
     * ログイン時にダッシュボードがOFFの場合、ここで一番上に来るON済みメニューへ飛ばす
     */
    public static function orderedMenuRoutes(): array
    {
        return [
            'dashboard'             => 'admin.dashboard',
            'billing'               => 'admin.billing.index',
            'campaigns'             => 'admin.campaigns.index',
            'cancellation_settings' => 'admin.cancellation_settings.index',
            'daily_slots'           => 'admin.daily_slots.index',
            'campaign_bonuses'      => 'admin.campaign_bonuses.index',
            'approval_reflections'  => 'admin.approval_reflections.index',
            'applications'          => 'admin.applications.index',
            'proposal_reservations' => 'admin.proposal_reservations.index',
            'maker_cancellations'   => 'admin.maker_cancellations.index',
            'manual_addition'       => 'admin.manual_addition.index',
            'reports'               => 'admin.reports.index',
            'collection_reports'    => 'admin.collection_reports.index',
            'points'                => 'admin.points.index',
            'users'                 => 'admin.users.index',
            'line_links'            => 'admin.line_links.index',
            'agents'                => 'admin.agents.index',
            'referrals'             => 'admin.referrals.index',
            'user_referrals'        => 'admin.user_referrals.index',
            'import'                => 'admin.import.index',
            'form_fields'           => 'admin.form_fields.index',
            'faqs'                  => 'admin.faqs.index',
            'guide_pages'           => 'admin.guide_pages.index',
            'ad_agency_shares'      => 'admin.ad_agency_shares.index',
            'audit_logs'            => 'admin.audit_logs.index',
            'banner_settings'       => 'admin.banner_settings.edit',
        ];
    }

    public function firstAccessibleRoute(): ?string
    {
        foreach (self::orderedMenuRoutes() as $key => $routeName) {
            if ($this->canAccessMenu($key)) {
                return $routeName;
            }
        }
        return null;
    }
}
