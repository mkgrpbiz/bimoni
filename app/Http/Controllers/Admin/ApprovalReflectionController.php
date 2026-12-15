<?php

namespace App\Http\Controllers\Admin;

use App\Http\Controllers\Controller;
use App\Models\AuditLog;
use App\Models\Campaign;
use App\Models\CampaignApprovalReflection;
use Carbon\Carbon;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;

class ApprovalReflectionController extends Controller
{
    public function index(Request $request)
    {
        $year  = (int)($request->input('year',  now()->year));
        $month = (int)($request->input('month', now()->month));
        $mode  = $request->input('mode', 'monthly'); // monthly or cumulative

        $campaigns = Campaign::orderBy('sort_order')->orderBy('id')->get();

        // 月次: 選択月のデータ
        // 2026-02より前を除外するSQL条件
        $excludePeriodSql = "(period_year > 2026 OR (period_year = 2026 AND period_month >= 2))";
        $excludeDateSql   = "completed_at >= '2026-02-01'";

        // 月次: 選択月の1レコード / 累計: campaign_id ごとに合計（旧体制期間除外）
        if ($mode === 'monthly') {
            $reflections = CampaignApprovalReflection::where('period_year', $year)
                ->where('period_month', $month)
                ->get()
                ->keyBy('campaign_id');
        } else {
            $reflections = CampaignApprovalReflection::selectRaw(
                    'campaign_id,
                     SUM(reflection_count) as reflection_count,
                     MAX(is_all_denied) as is_all_denied'
                )
                ->whereRaw($excludePeriodSql)
                ->groupBy('campaign_id')
                ->get()
                ->keyBy('campaign_id');
        }

        // 応募の実施完了数・承認済数 (期間フィルター・旧体制期間除外)
        // 締め日が20日/25日の案件は、完了日が締め日の翌日〜月末の分を翌月の期間として扱う
        // （月末締めの案件はこれまで通り暦月そのまま）。closing_dateの種類ごとに集計範囲が
        // 変わるため、1クエリでは出せず種類別に分けて集計して合算する。
        // 累計モードは月で区切らず全期間を合算するだけなので締め日の影響を受けず、従来通り
        if ($mode === 'monthly') {
            $applicationStatsCollection = collect();
            foreach ($campaigns->groupBy(fn ($c) => $c->closing_date ?? '月末') as $closingDate => $group) {
                [$start, $end] = $this->closingWindow($closingDate, $year, $month);
                $rows = \App\Models\Application::selectRaw('
                        campaign_id,
                        SUM(CASE WHEN status IN (\'completed\',\'reported\',\'approved\',\'point_granted\') THEN 1 ELSE 0 END) as completed_count,
                        SUM(CASE WHEN status IN (\'approved\',\'point_granted\') THEN 1 ELSE 0 END) as approved_count
                    ')
                    ->whereIn('campaign_id', $group->pluck('id'))
                    ->whereBetween('completed_at', [$start, $end])
                    ->groupBy('campaign_id')
                    ->get();
                $applicationStatsCollection = $applicationStatsCollection->merge($rows);
            }
            $applicationStats = $applicationStatsCollection->keyBy('campaign_id');
        } else {
            $applicationStats = \App\Models\Application::selectRaw('
                    campaign_id,
                    SUM(CASE WHEN status IN (\'completed\',\'reported\',\'approved\',\'point_granted\') THEN 1 ELSE 0 END) as completed_count,
                    SUM(CASE WHEN status IN (\'approved\',\'point_granted\') THEN 1 ELSE 0 END) as approved_count
                ')
                ->whereRaw($excludeDateSql)
                ->groupBy('campaign_id')
                ->get()
                ->keyBy('campaign_id');
        }

        // 締め日が過ぎたかどうか（今日の日付 > この期間の締め日）。月次モードのみ意味を持つ
        // （締日の翌日から分かりやすいように一覧で緑表示するための判定）
        $closingPassedCampaignIds = collect();
        if ($mode === 'monthly') {
            $closingPassedCampaignIds = $campaigns->filter(function ($c) use ($year, $month) {
                return now()->gt($this->closingDateForPeriod($c->closing_date, $year, $month));
            })->pluck('id');
        }

        // 全否認キャンペーンID。is_all_deniedは月ごとの実績フラグなので、月次表示では選択中の月だけに
        // 絞る（他の月まで巻き込むと表示・トグルの両方でおかしくなる。2026-09-29修正）。
        // 累計表示は期間全体のどこかで全否認があった案件を示す一覧なので従来通り期間内のどこかでtrueなら対象
        if ($mode === 'monthly') {
            $allDeniedCampaignIds = CampaignApprovalReflection::where('is_all_denied', true)
                ->where('period_year', $year)->where('period_month', $month)
                ->pluck('campaign_id')->unique();
            // 紹介全否認: 全否認とは別の特殊パターン（売上は通常通り計上するが紹介報酬だけ出せない月）
            $referralDeniedCampaignIds = CampaignApprovalReflection::where('referral_all_denied', true)
                ->where('period_year', $year)->where('period_month', $month)
                ->pluck('campaign_id')->unique();
        } else {
            $allDeniedCampaignIds = CampaignApprovalReflection::where('is_all_denied', true)
                ->whereRaw($excludePeriodSql)
                ->pluck('campaign_id')->unique();
            $referralDeniedCampaignIds = CampaignApprovalReflection::where('referral_all_denied', true)
                ->whereRaw($excludePeriodSql)
                ->pluck('campaign_id')->unique();
        }

        // 月一覧（セレクトボックス用）
        $months = $this->getAvailableMonths();

        // 「案件を追加」用の候補（実施0件で一覧に出てこない案件を、締め日の都合で手動追加できるようにする）。
        // 月次モードのみ対象（累計はある月に追加されたレコードが自動で合算されるため追加操作自体が不要）。
        // 候補は、今の一覧条件（実施1件以上 or 反映レコードあり）で既に表示されている案件を除き、
        // ステータスが「案内終了」に変わった日が2ヶ月以内のものだけに絞る（翌月末締めの運用上、
        // それより古い案件を足す必要はないため）。「終了日」専用のカラムが無いため、監査ログ
        // （AuditLog、2026-08-31以降の管理画面操作のみ記録）からstatus→closedへの最新の変更日時を使う
        $addableCampaigns = collect();
        if ($mode === 'monthly') {
            $visibleCampaignIds = $campaigns->filter(function ($c) use ($applicationStats, $reflections) {
                $completedCount = $applicationStats->get($c->id)?->completed_count ?? 0;
                return $completedCount >= 1 || $reflections->has($c->id);
            })->pluck('id');

            $recentlyClosedCampaignIds = AuditLog::where('model', Campaign::class)
                ->where('action', 'updated')
                ->where('changes->status->to', 'closed')
                ->where('created_at', '>=', now()->subMonths(2))
                ->pluck('model_id')
                ->unique();

            $addableCampaigns = Campaign::whereNotIn('id', $visibleCampaignIds)
                ->where('status', 'closed')
                ->whereIn('id', $recentlyClosedCampaignIds)
                ->orderBy('sort_order')->orderBy('id')
                ->get(['id', 'title']);
        }

        return view('admin.approval_reflections.index', compact(
            'campaigns', 'reflections', 'applicationStats',
            'year', 'month', 'mode', 'months', 'allDeniedCampaignIds', 'referralDeniedCampaignIds', 'addableCampaigns',
            'closingPassedCampaignIds'
        ));
    }

    // 締め日の都合で実施0件の月にも案件を一覧に出したい時に使う。
    // 空の反映レコード（反映数0）を作るだけで、一覧の表示条件（実施1件以上 or 反映レコードあり）に
    // より次回以降もその月は表示され続ける
    public function addCampaign(Request $request, Campaign $campaign)
    {
        $validated = $request->validate([
            'year'  => 'required|integer|min:2020|max:2099',
            'month' => 'required|integer|min:1|max:12',
        ]);

        CampaignApprovalReflection::firstOrCreate(
            ['campaign_id' => $campaign->id, 'period_year' => $validated['year'], 'period_month' => $validated['month']],
            ['reflection_count' => 0, 'updated_by' => Auth::id()]
        );

        return back()->with('success', '案件を追加しました。');
    }

    public function update(Request $request, Campaign $campaign)
    {
        $validated = $request->validate([
            'year'             => 'required|integer|min:2020|max:2099',
            'month'            => 'required|integer|min:1|max:12',
            'reflection_count' => 'required|integer|min:0',
        ]);

        CampaignApprovalReflection::updateOrCreate(
            [
                'campaign_id'  => $campaign->id,
                'period_year'  => $validated['year'],
                'period_month' => $validated['month'],
            ],
            [
                'reflection_count' => $validated['reflection_count'],
                'updated_by'       => Auth::id(),
            ]
        );

        return response()->json(['ok' => true]);
    }

    public function toggleAllDenied(Request $request, Campaign $campaign)
    {
        $validated = $request->validate([
            'year'  => 'required|integer',
            'month' => 'required|integer',
            'mode'  => 'nullable|string',
        ]);

        // 全否認は月ごとの実績フラグ（campaign_id + period単位）。以前はキャンペーン単位で全期間を
        // 一括更新していたが、ある月だけ全否認だった案件のフラグが他の月の報告まで巻き込んで
        // 紹介報酬・ダッシュボードの集計を狂わせるバグの原因になっていたため、指定した月だけを
        // 更新するように修正（2026-09-29）。継続して全否認の月は都度トグルする運用に変更
        $reflection = CampaignApprovalReflection::firstOrCreate(
            ['campaign_id' => $campaign->id, 'period_year' => $validated['year'], 'period_month' => $validated['month']],
            ['reflection_count' => 0, 'updated_by' => Auth::id()]
        );

        $newVal = !$reflection->is_all_denied;
        $reflection->update(['is_all_denied' => $newVal, 'updated_by' => Auth::id()]);

        return response()->json(['is_all_denied' => $newVal]);
    }

    // 紹介全否認: 全否認ではないが、代理店への紹介報酬だけ出せない特殊パターン用。
    // 売上・ダッシュボードには一切影響しない（is_all_deniedとは別の独立したフラグ）
    public function toggleReferralDenied(Request $request, Campaign $campaign)
    {
        $validated = $request->validate([
            'year'  => 'required|integer',
            'month' => 'required|integer',
            'mode'  => 'nullable|string',
        ]);

        $reflection = CampaignApprovalReflection::firstOrCreate(
            ['campaign_id' => $campaign->id, 'period_year' => $validated['year'], 'period_month' => $validated['month']],
            ['reflection_count' => 0, 'updated_by' => Auth::id()]
        );

        $newVal = !$reflection->referral_all_denied;
        $reflection->update(['referral_all_denied' => $newVal, 'updated_by' => Auth::id()]);

        return response()->json(['referral_all_denied' => $newVal]);
    }

    // closing_dateに応じて、表示中の期間（$year/$month）に対応する完了日の集計範囲を返す。
    // 20日/25日締めは「前月の締め日翌日〜今月の締め日」を今月分として扱う（月末締めは暦月そのまま）
    private function closingWindow(?string $closingDate, int $year, int $month): array
    {
        $monthStart = Carbon::createFromDate($year, $month, 1);

        return match ($closingDate) {
            '20日' => [
                $monthStart->copy()->subMonthNoOverflow()->day(21)->startOfDay(),
                $monthStart->copy()->day(20)->endOfDay(),
            ],
            '25日' => [
                $monthStart->copy()->subMonthNoOverflow()->day(26)->startOfDay(),
                $monthStart->copy()->day(25)->endOfDay(),
            ],
            default => [
                $monthStart->copy()->startOfDay(),
                $monthStart->copy()->endOfMonth()->endOfDay(),
            ],
        };
    }

    // closingWindow()の終了日時そのもの（＝この期間の締め日）。今日がこれを過ぎていれば
    // この期間の実績は確定済みとみなせる
    private function closingDateForPeriod(?string $closingDate, int $year, int $month): Carbon
    {
        [, $end] = $this->closingWindow($closingDate, $year, $month);

        return $end;
    }

    // 月選択プルダウンの候補。締め日20日/25日の案件は、完了日が締め日を過ぎていれば
    // 翌月の期間として扱う（closingWindow()/shiftedPeriod()は表裏の関係、常に一致させること）。
    // 単純に完了日の暦月でグループ化すると、締め日を過ぎた直後の数日分のデータが存在していても
    // 「翌月」の選択肢自体が出てこない（実際の完了日はまだ今月のカレンダー上の日付のため）
    private function getAvailableMonths(): array
    {
        $periodKeys = collect();

        $campaignsByClosing = Campaign::select('id', 'closing_date')
            ->get()
            ->groupBy(fn ($c) => $c->closing_date ?? '月末');

        foreach ($campaignsByClosing as $closingDate => $group) {
            $ids = $group->pluck('id');
            if ($ids->isEmpty()) {
                continue;
            }

            $rows = \App\Models\Application::whereIn('campaign_id', $ids)
                ->whereNotNull('completed_at')
                ->whereRaw("completed_at >= '2026-02-01'")
                ->selectRaw('DISTINCT YEAR(completed_at) as y, MONTH(completed_at) as m, DAY(completed_at) as d')
                ->get();

            foreach ($rows as $row) {
                [$py, $pm] = $this->shiftedPeriod($closingDate, (int) $row->y, (int) $row->m, (int) $row->d);
                $periodKeys->push(sprintf('%04d-%02d', $py, $pm));
            }
        }

        // 当月がまだ実施完了0件でも選べるよう、常に候補に含める
        $periodKeys->push(now()->format('Y-m'));

        return $periodKeys->unique()->sortDesc()->map(function ($key) {
            [$y, $m] = explode('-', $key);
            return [
                'year'  => (int) $y,
                'month' => (int) $m,
                'label' => Carbon::createFromDate((int) $y, (int) $m, 1)->format('Y年n月'),
            ];
        })->values()->toArray();
    }

    // 完了日(y,m,d)が、この締め日種別の下で実際にどの期間（年,月）に属するかを返す。
    // closingWindow()と表裏の関係にあり、ロジックは必ず一致させること
    private function shiftedPeriod(?string $closingDate, int $y, int $m, int $d): array
    {
        $cutoff = match ($closingDate) {
            '20日' => 20,
            '25日' => 25,
            default => null,
        };

        if ($cutoff === null || $d <= $cutoff) {
            return [$y, $m];
        }

        $next = Carbon::createFromDate($y, $m, 1)->addMonthNoOverflow();

        return [$next->year, $next->month];
    }
}
