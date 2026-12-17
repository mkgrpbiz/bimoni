<?php

namespace App\Services;

use App\Models\Application;
use App\Models\Campaign;
use App\Models\CampaignApprovalReflection;
use App\Models\CampaignBillingRecord;
use App\Models\CampaignDailySlot;
use App\Models\CollectionReport;
use App\Models\LineNotification;
use App\Models\MonitorReport;
use App\Models\ReferralPaymentStatus;
use App\Models\User;
use Carbon\Carbon;
use Illuminate\Support\Facades\DB;

/**
 * Single source of truth for the admin dashboard's aggregate figures.
 * Extracted verbatim from Admin\DashboardController so both the existing
 * admin dashboard page and the AI OFFICE internal API (see
 * routes/web.php "internal-api" group) compute identical numbers from one
 * place — AI OFFICE must never reimplement this SQL on its own side.
 */
class DashboardSummaryService
{
    // 2026-02より前を除外するSQL条件
    private const EXCLUDE_PERIOD_SQL = "(period_year > 2026 OR (period_year = 2026 AND period_month >= 2))";
    private const EXCLUDE_DATE_SQL   = "%s >= '2026-02-01'";

    public function dailyKpi(): array
    {
        $today     = Carbon::today();
        $yesterday = $today->copy()->subDay();
        $tomorrow  = $today->copy()->addDay();

        // LIFFを開いただけで登録未完了のユーザーは会員として数えない（$membersと同じ条件）
        $membersToday     = User::whereNotNull('profile_completed_at')->whereDate('created_at', $today)->count();
        $membersYesterday = User::whereNotNull('profile_completed_at')->whereDate('created_at', $yesterday)->count();

        $appliedToday     = Application::whereDate('applied_at', $today)->count();
        $appliedYesterday = Application::whereDate('applied_at', $yesterday)->count();

        // 実施完了数は completed_at ベース（その後さらに報告・承認等に進んでいても実施完了扱い）
        $completedStatuses = ['completed', 'reported', 'approved', 'point_granted'];
        $completedToday     = Application::whereIn('status', $completedStatuses)->whereDate('completed_at', $today)->count();
        $completedYesterday = Application::whereIn('status', $completedStatuses)->whereDate('completed_at', $yesterday)->count();

        // 打診中・予約中・実施確認中は現在の件数（日次比較ではなく現状のパイプライン件数）
        $lineContacted = Application::where('status', 'line_contacted')->count();
        $scheduled     = Application::where('status', 'scheduled')->count();
        $confirming    = Application::where('status', 'confirming')->count();

        // 打診中・予約中は案内日時（invited_at）が本日/明日のものを内訳として併記する
        // （invited_at未設定のPR打診等は本日/明日どちらにもカウントされない）
        $lineContactedToday    = Application::where('status', 'line_contacted')->whereDate('invited_at', $today)->count();
        $lineContactedTomorrow = Application::where('status', 'line_contacted')->whereDate('invited_at', $tomorrow)->count();
        $scheduledToday    = Application::where('status', 'scheduled')->whereDate('invited_at', $today)->count();
        $scheduledTomorrow = Application::where('status', 'scheduled')->whereDate('invited_at', $tomorrow)->count();

        return compact(
            'membersToday', 'membersYesterday',
            'appliedToday', 'appliedYesterday',
            'completedToday', 'completedYesterday',
            'lineContacted', 'scheduled', 'confirming',
            'lineContactedToday', 'lineContactedTomorrow',
            'scheduledToday', 'scheduledTomorrow'
        );
    }

    public function pendingApprovals(): array
    {
        $pendingReports = MonitorReport::where('status', 'pending')->with(['campaign', 'application.course'])->get();

        $pendingReportsCount  = $pendingReports->count();
        $pendingReportsAmount = $pendingReports->sum(fn ($r) => $r->totalPayout());

        $pendingCollectionCount = CollectionReport::where('status', 'pending')->count();

        return compact('pendingReportsCount', 'pendingReportsAmount', 'pendingCollectionCount');
    }

    public function monthlyMetrics(int $year, int $month, string $mode = 'monthly'): array
    {
        $exDate = fn (string $col) => sprintf(self::EXCLUDE_DATE_SQL, $col);

        $appQuery = Application::query();
        if ($mode === 'monthly') {
            $appQuery->whereYear('applied_at', $year)->whereMonth('applied_at', $month);
        } else {
            $appQuery->whereRaw($exDate('applied_at'));
        }

        // LIFFを開いただけで登録未完了のユーザーは会員として数えない（ポータル等の会員一覧と同じ条件）
        $members = User::whereNotNull('profile_completed_at')
            ->when($mode === 'monthly', fn ($q) => $q->whereYear('created_at', $year)->whereMonth('created_at', $month))
            ->count();
        $applied = (clone $appQuery)->count();
        // 実施数は案内日時ベース
        $completed = Application::whereIn('status', ['completed', 'reported', 'approved', 'point_granted'])
            ->when($mode === 'monthly', fn ($q) => $q->whereYear('invited_at', $year)->whereMonth('invited_at', $month))
            ->when($mode !== 'monthly', fn ($q) => $q->whereRaw($exDate('invited_at')))
            ->count();
        // 報告数 = 報告管理の承認済み（報告提出日で期間フィルタ）
        $reported = MonitorReport::where('status', 'approved')
            ->when($mode === 'monthly', fn ($q) => $q->whereYear('created_at', $year)->whereMonth('created_at', $month))
            ->when($mode !== 'monthly', fn ($q) => $q->whereRaw($exDate('created_at')))
            ->count();

        // 承認反映データ
        $reflectionQuery = CampaignApprovalReflection::with('campaign');
        if ($mode === 'monthly') {
            $reflectionQuery->where('period_year', $year)->where('period_month', $month);
        } else {
            $reflectionQuery->whereRaw(self::EXCLUDE_PERIOD_SQL);
        }
        $reflections = $reflectionQuery->get();

        $salesLastReflectedAt = $reflections->max('updated_at');

        // 全否認キャンペーンは承認数から除外
        $approvedCount = $reflections->filter(fn ($r) => ! $r->is_all_denied)->sum('reflection_count');

        // 協力金 = 承認済み報告の初回費/継続費 + 協力金の実績合計（回収報告含む）
        $reportQuery = MonitorReport::with(['campaign', 'application.course'])->where('status', 'approved');
        if ($mode === 'monthly') {
            $reportQuery->whereYear('created_at', $year)->whereMonth('created_at', $month);
        } else {
            $reportQuery->whereRaw($exDate('created_at'));
        }
        // 回収報告は16日以降の報告を翌月扱いで処理する運用のため、報告日時(created_at)ではなく
        // 承認日時(reviewed_at)で月を締める（2026-10-01修正。ただし過去の処理済み分と食い違わないよう
        // CollectionReport::MONTH_CUTOFF_SWITCH_AT以降に承認されたものだけ切り替える）
        $collectionQuery = CollectionReport::where('status', 'approved');
        $collectionCutoffSql = CollectionReport::monthCutoffSql();
        if ($mode === 'monthly') {
            $collectionQuery->whereRaw("YEAR({$collectionCutoffSql}) = ? AND MONTH({$collectionCutoffSql}) = ?", [$year, $month]);
        } else {
            $collectionQuery->whereRaw($exDate($collectionCutoffSql));
        }
        $referralRewardQuery = \App\Models\UserReferralReward::query();
        if ($mode === 'monthly') {
            $referralRewardQuery->whereYear('created_at', $year)->whereMonth('created_at', $month);
        } else {
            $referralRewardQuery->whereRaw($exDate('created_at'));
        }
        $reports = $reportQuery->get();
        $collectionReports = $collectionQuery->get();
        $referralRewards = $referralRewardQuery->get();
        $cooperationFee = $reports->sum(fn ($r) => $r->totalPayout())
            + $collectionReports->sum(fn ($r) => $r->totalFee()) + $referralRewards->sum('amount');

        $cooperationFeeLastApprovedAt = $reports->pluck('reviewed_at')
            ->merge($collectionReports->pluck('reviewed_at'))
            ->filter()
            ->max();

        // 売上 = 承認数 × 案件単価
        $sales = $reflections->sum(fn ($r) => $r->reflection_count * ($r->campaign?->campaign_unit_price ?? 0));

        // 実施数を承認反映ページと同じロジックで取得（completed_at ベース）。reflection_count側は
        // 締め日（closing_date）基準の期間で保存済みのため、ここも単純な暦月ではなくCampaign::closingWindow()
        // で締め日を考慮しないと、20日/25日締めの案件で漏れ経費・全否認コストの比較対象がズレる
        // （2026-12-17修正。累計モードは成果反映側もEXCLUDE_PERIOD_SQLで単純な日付floorのため従来通り）
        if ($mode === 'monthly') {
            $appStatsCollection = collect();
            $campaignsForClosing = Campaign::select('id', 'closing_date')->get();
            foreach ($campaignsForClosing->groupBy(fn ($c) => $c->closing_date ?? '月末') as $group) {
                [$windowStart, $windowEnd] = $group->first()->closingWindow($year, $month);
                $rows = Application::selectRaw('
                        campaign_id,
                        SUM(CASE WHEN status IN (\'completed\',\'reported\',\'approved\',\'point_granted\') THEN 1 ELSE 0 END) as completed_count
                    ')
                    ->whereIn('campaign_id', $group->pluck('id'))
                    ->whereBetween('completed_at', [$windowStart, $windowEnd])
                    ->groupBy('campaign_id')
                    ->get();
                $appStatsCollection = $appStatsCollection->merge($rows);
            }
            $appStats = $appStatsCollection->keyBy('campaign_id');
        } else {
            $appStats = Application::selectRaw('
                    campaign_id,
                    SUM(CASE WHEN status IN (\'completed\',\'reported\',\'approved\',\'point_granted\') THEN 1 ELSE 0 END) as completed_count
                ')
                ->whereRaw("completed_at >= '2026-02-01'")
                ->groupBy('campaign_id')
                ->get()->keyBy('campaign_id');
        }

        // 漏れ経費・全否認コスト（キャンペーン単位で集計してから計算）
        // is_all_denied/referral_all_denied は月ごとの実績フラグなので、$reflectionsが既に対象期間
        // （月次はその月、累計はEXCLUDE_PERIOD_SQLで集約済み）にスコープされている前提でそのまま判定する。
        // 案件横断で別クエリを取り直すと他の月の全否認扱いまで波及するバグになる（2026-09-29修正）
        //
        // コスト単価は案件編集画面のモニターコスト自動計算（calculatedMonitorCost、コース指定設定・
        // 初回解約返送費も考慮済み・紹介単価込み）にcampaign.gross_profitの算出式と揃える（2026-12-17修正）。
        // 全否認・紹介全否認はどちらも紹介報酬が一切発生しないため、単価から紹介単価を差し引く
        $leakCost = 0;
        $allDenied = 0;
        $campaigns = Campaign::all()->keyBy('id');
        foreach ($reflections->groupBy('campaign_id') as $campaignId => $recs) {
            $c = $campaigns->get($campaignId);
            if (! $c) {
                continue;
            }

            $completedCount = $appStats->get($campaignId)?->completed_count ?? 0;
            $isDenied = $recs->contains(fn ($r) => $r->is_all_denied || $r->referral_all_denied);
            $reflectedCount = $isDenied
                ? $recs->filter(fn ($r) => $r->is_all_denied || $r->referral_all_denied)->sum('reflection_count')
                : $recs->sum('reflection_count');
            $diff = max(0, $completedCount - $reflectedCount);
            $monitorCost = $c->calculatedMonitorCost();

            if ($isDenied) {
                // 全否認・紹介全否認コスト = (実施数 - 反映数) × (モニターコスト - 紹介単価)
                $allDenied += $diff * max(0, $monitorCost - ($c->referral_fee ?? 0));
            } else {
                // 漏れ経費 = (実施数 - 反映数) × モニターコスト
                $leakCost += $diff * $monitorCost;
            }
        }

        // 粗利 = 承認数 × 案件粗利 - 漏れ経費 - 全否認
        $grossProfit = $reflections->sum(fn ($r) => $r->reflection_count * ($r->campaign?->gross_profit ?? 0))
            - $leakCost
            - $allDenied;

        return compact(
            'members', 'applied', 'completed', 'reported',
            'approvedCount', 'cooperationFee', 'sales', 'leakCost', 'allDenied', 'grossProfit',
            'salesLastReflectedAt', 'cooperationFeeLastApprovedAt'
        );
    }

    public function alerts(): array
    {
        $alerts = [];
        $today = Carbon::today();
        $dismissed = session('dismissed_alerts', []);

        // LINEエラー: 過去24時間以内に failed な通知がある
        $lineErrors = LineNotification::where('status', 'failed')
            ->where('sent_at', '>=', $today->copy()->subDay())
            ->count();
        $lineKey = 'line_error_'.$today->toDateString();
        if ($lineErrors > 0 && ! ($dismissed[$lineKey] ?? false)) {
            $alerts[] = [
                'level' => 'error',
                'message' => "LINEの自動送信でエラーが発生しています（{$lineErrors}件）。",
                'link' => route('admin.notifications.line'),
                'label' => 'LINE通知管理',
                'dismiss_key' => $lineKey,
            ];
        }

        // 協力金: 毎月5日以降で前月分にpendingが残っている場合
        if ($today->day >= 5) {
            $prevMonth = $today->copy()->startOfMonth()->subMonth();
            $unpaidCount = MonitorReport::where('status', 'approved')
                ->where('payment_status', 'pending')
                ->whereBetween('created_at', [$prevMonth, $prevMonth->copy()->endOfMonth()])
                ->count();
            $coopKey = 'coop_'.$prevMonth->format('Y_m');
            if ($unpaidCount > 0 && ! ($dismissed[$coopKey] ?? false)) {
                $alerts[] = [
                    'level' => 'warning',
                    'message' => "前月（{$prevMonth->format('Y年n月')}）のポイント還元 {$unpaidCount}件 が予約待ちのままです（毎月5日までに対応してください）。",
                    'link' => route('admin.points.index', ['year' => $prevMonth->year, 'month' => $prevMonth->month]),
                    'label' => 'ポイント還元管理',
                    'dismiss_key' => $coopKey,
                ];
            }
        }

        // 紹介報酬: 毎月25日以降で前月分に処理済みでない代理店がある場合
        if ($today->day >= 25) {
            $prevMonth = $today->copy()->startOfMonth()->subMonth();
            $py = (int) $prevMonth->format('Y');
            $pm = (int) $prevMonth->format('n');

            $reportUserIds = MonitorReport::where('status', 'approved')
                ->whereBetween('created_at', [$prevMonth->copy()->startOfMonth(), $prevMonth->copy()->endOfMonth()])
                ->pluck('user_id');
            $usedCodes = User::whereIn('id', $reportUserIds)
                ->whereNotNull('referred_by_code')
                ->pluck('referred_by_code')
                ->unique();

            $agentIdsWithReports = \App\Models\AgentReferralCode::whereIn('code', $usedCodes)
                ->with('agent')
                ->get()
                ->toBase()
                ->map(fn ($arc) => $arc->agent?->parent_id ?? $arc->agent?->id)
                ->filter()
                ->unique();

            $doneAgentIds = ReferralPaymentStatus::where('year', $py)->where('month', $pm)
                ->where('status', 'done')->pluck('agent_id');
            $undoneCount = $agentIdsWithReports->diff($doneAgentIds)->count();

            $refKey = 'referral_'.$py.'_'.$pm;
            if ($undoneCount > 0 && ! ($dismissed[$refKey] ?? false)) {
                $alerts[] = [
                    'level' => 'warning',
                    'message' => "前月（{$prevMonth->format('Y年n月')}）の紹介報酬 {$undoneCount}代理店 が処理済みになっていません（毎月25日までに対応してください）。",
                    'link' => route('admin.referrals.index', ['year' => $py, 'month' => $pm]),
                    'label' => '紹介報酬管理',
                    'dismiss_key' => $refKey,
                ];
            }
        }

        // 打診予約: ダブルブッキング（今後のみ・案件別、終了案件は除外）
        $duplicateGroups = Application::whereIn('status', ['line_contacted', 'scheduled', 'confirming'])
            ->whereNotNull('invited_at')
            ->where('invited_at', '>=', now())
            ->whereHas('campaign', fn ($q) => $q->where('status', 'published'))
            ->select('campaign_id', 'invited_at', DB::raw('COUNT(*) as cnt'))
            ->groupBy('campaign_id', 'invited_at')
            ->havingRaw('COUNT(*) > 1')
            ->with('campaign:id,title')
            ->get();
        foreach ($duplicateGroups as $dup) {
            $key = 'dup_'.$dup->campaign_id.'_'.Carbon::parse($dup->invited_at)->timestamp;
            if ($dismissed[$key] ?? false) {
                continue;
            }
            $alerts[] = [
                'level' => 'error',
                'message' => Carbon::parse($dup->invited_at)->format('m/d H:i')." に {$dup->cnt}件入っています",
                'link' => route('admin.proposal_reservations.index'),
                'label' => '状況確認',
                'dismiss_key' => $key,
                'campaign_name' => $dup->campaign?->title,
                'campaign_link' => $dup->campaign_id ? route('admin.campaigns.applications', $dup->campaign_id) : null,
            ];
        }

        // 打診予約: 翌日未達成（終了案件の古い目標件数は対象外）
        $activeStatuses = ['line_contacted', 'scheduled', 'confirming', 'completed', 'reported', 'approved', 'point_granted'];
        $tomorrowDate = $today->copy()->addDay()->toDateString();
        $tomorrowSlots = CampaignDailySlot::where('target_date', $tomorrowDate)
            ->where('planned_count', '>', 0)
            ->whereHas('campaign', fn ($q) => $q->where('status', 'published'))
            ->get();
        $underCount = 0;
        foreach ($tomorrowSlots as $slot) {
            $booked = Application::where('campaign_id', $slot->campaign_id)
                ->whereIn('status', $activeStatuses)
                ->whereNotNull('invited_at')
                ->whereDate('invited_at', $tomorrowDate)
                ->count();
            if ($booked < $slot->planned_count) {
                $underCount++;
            }
        }
        $underKey = 'under_'.$tomorrowDate;
        if ($underCount > 0 && ! ($dismissed[$underKey] ?? false)) {
            $alerts[] = [
                'level' => 'warning',
                'message' => "翌日（{$today->copy()->addDay()->format('m/d')}）の打診が目標に達していない案件が {$underCount}件 あります。",
                'link' => route('admin.applications.index'),
                'label' => '応募管理',
                'dismiss_key' => $underKey,
            ];
        }

        // 成果反映率: 公開中の案件で、今月の実施完了数が10件超、かつ反映率が70%以下
        // （成果反映管理の黄色背景と同じ基準）のものが1件でもあれば通知する
        $refYear = $today->year;
        $refMonth = $today->month;
        $lowReflectExists = false;
        foreach (Campaign::where('status', 'published')->get() as $campaign) {
            [$windowStart, $windowEnd] = $campaign->closingWindow($refYear, $refMonth);
            $completedCount = Application::where('campaign_id', $campaign->id)
                ->whereIn('status', ['completed', 'reported', 'approved', 'point_granted'])
                ->whereBetween('completed_at', [$windowStart, $windowEnd])
                ->count();
            if ($completedCount <= 10) {
                continue;
            }
            $reflectCount = CampaignApprovalReflection::where('campaign_id', $campaign->id)
                ->where('period_year', $refYear)->where('period_month', $refMonth)
                ->value('reflection_count') ?? 0;
            if ($reflectCount / $completedCount <= 0.7) {
                $lowReflectExists = true;
                break;
            }
        }
        $lowReflectKey = 'low_reflect_'.$today->toDateString();
        if ($lowReflectExists && ! ($dismissed[$lowReflectKey] ?? false)) {
            $alerts[] = [
                'level' => 'warning',
                'message' => '⚠️成果反映が70%以下の案件が公開されています。',
                'link' => route('admin.approval_reflections.index'),
                'label' => '成果反映管理',
                'dismiss_key' => $lowReflectKey,
            ];
        }

        // 確定率: 公開中の案件で、対応する支払い月（今月）の実施完了数が10件超、確定済み
        // （is_done）、かつ確定率が70%以下（売上・請求管理の黄色背景と同じ基準）の
        // ものが1件でもあれば通知する
        $payYear = $today->year;
        $payMonth = $today->month;
        $offsetMonths = ['翌月末' => 1, '翌々月末' => 2];
        $lowConfirmExists = false;
        foreach (Campaign::where('status', 'published')->whereNotNull('payment_timing')->get() as $campaign) {
            $offset = $offsetMonths[$campaign->payment_timing] ?? null;
            if ($offset === null) {
                continue;
            }
            $perf = Carbon::createFromDate($payYear, $payMonth, 1)->subMonthsNoOverflow($offset);
            [$windowStart, $windowEnd] = $campaign->closingWindow($perf->year, $perf->month);
            $completedCount = Application::where('campaign_id', $campaign->id)
                ->whereIn('status', ['completed', 'reported', 'approved', 'point_granted'])
                ->whereBetween('completed_at', [$windowStart, $windowEnd])
                ->count();
            if ($completedCount <= 10) {
                continue;
            }
            $record = CampaignBillingRecord::where('campaign_id', $campaign->id)
                ->where('payment_year', $payYear)->where('payment_month', $payMonth)->first();
            if (! ($record->is_done ?? false)) {
                continue;
            }
            $confirmedCount = $record->confirmed_count ?? 0;
            if ($confirmedCount / $completedCount <= 0.7) {
                $lowConfirmExists = true;
                break;
            }
        }
        $lowConfirmKey = 'low_confirm_'.$today->toDateString();
        if ($lowConfirmExists && ! ($dismissed[$lowConfirmKey] ?? false)) {
            $alerts[] = [
                'level' => 'warning',
                'message' => '⚠️確定率が70%以下の案件が公開されています。',
                'link' => route('admin.billing.index'),
                'label' => '売上・請求管理',
                'dismiss_key' => $lowConfirmKey,
            ];
        }

        return $alerts;
    }

    /**
     * Not extracted from anywhere — no existing screen currently computes
     * this, so it's a small genuinely-new read-only aggregate (not a
     * duplicate of existing logic) added for AI OFFICE's department
     * dashboard. Campaign.status is an enum of draft/published/closed;
     * there is no separate "stopped" state in BIMONI today.
     */
    public function campaignCounts(): array
    {
        return [
            'published' => Campaign::where('status', 'published')->count(),
            'closed' => Campaign::where('status', 'closed')->count(),
        ];
    }
}
