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

        $campaigns = Campaign::with('courses')->orderBy('sort_order')->orderBy('id')->get();

        // 月次: 選択月のデータ
        // 2026-02より前を除外するSQL条件
        $excludePeriodSql = "(period_year > 2026 OR (period_year = 2026 AND period_month >= 2))";
        $excludeDateSql   = "completed_at >= '2026-02-01'";

        // 反映レコード。コース指定設定で案件単価が異なるコースがある場合、campaign_id+course_id単位で
        // 別レコードを持てるようにしてあるため、「campaign_id:course_id（通常コース分はbase固定文字列）」の
        // 複合キーでkeyByする（2026-12-30追加。コース分割が無い案件は従来通りbase1件のみ）
        if ($mode === 'monthly') {
            $reflectionRows = CampaignApprovalReflection::where('period_year', $year)
                ->where('period_month', $month)
                ->get();
        } else {
            $reflectionRows = CampaignApprovalReflection::selectRaw(
                    'campaign_id, course_id,
                     SUM(reflection_count) as reflection_count,
                     MAX(is_all_denied) as is_all_denied'
                )
                ->whereRaw($excludePeriodSql)
                ->groupBy('campaign_id', 'course_id')
                ->get();
        }
        $reflectionsByKey = $reflectionRows->keyBy(fn ($r) => $r->campaign_id . ':' . ($r->course_id ?? 'base'));

        // 応募の実施完了数・承認済数 (期間フィルター・旧体制期間除外)。コース分割用にcourse_idも集計軸に含める
        // 締め日が20日/25日の案件は、完了日が締め日の翌日〜月末の分を翌月の期間として扱う
        // （月末締めの案件はこれまで通り暦月そのまま）。closing_dateの種類ごとに集計範囲が
        // 変わるため、1クエリでは出せず種類別に分けて集計して合算する。
        // 累計モードは月で区切らず全期間を合算するだけなので締め日の影響を受けず、従来通り
        if ($mode === 'monthly') {
            $applicationStatsCollection = collect();
            foreach ($campaigns->groupBy(fn ($c) => $c->closing_date ?? '月末') as $closingDate => $group) {
                [$start, $end] = $group->first()->closingWindow($year, $month);
                $rows = \App\Models\Application::selectRaw('
                        campaign_id, course_id,
                        SUM(CASE WHEN status IN (\'completed\',\'reported\',\'approved\',\'point_granted\') THEN 1 ELSE 0 END) as completed_count,
                        SUM(CASE WHEN status IN (\'approved\',\'point_granted\') THEN 1 ELSE 0 END) as approved_count
                    ')
                    ->whereIn('campaign_id', $group->pluck('id'))
                    ->whereBetween('completed_at', [$start, $end])
                    ->groupBy('campaign_id', 'course_id')
                    ->get();
                $applicationStatsCollection = $applicationStatsCollection->merge($rows);
            }
        } else {
            $applicationStatsCollection = \App\Models\Application::selectRaw('
                    campaign_id, course_id,
                    SUM(CASE WHEN status IN (\'completed\',\'reported\',\'approved\',\'point_granted\') THEN 1 ELSE 0 END) as completed_count,
                    SUM(CASE WHEN status IN (\'approved\',\'point_granted\') THEN 1 ELSE 0 END) as approved_count
                ')
                ->whereRaw($excludeDateSql)
                ->groupBy('campaign_id', 'course_id')
                ->get();
        }
        $statsByCampaign = $applicationStatsCollection->groupBy('campaign_id');

        // 締め日が過ぎたかどうか（今日の日付 > この期間の締め日）。月次モードのみ意味を持つ
        // （締日の翌日から分かりやすいように一覧で緑表示するための判定）
        $closingPassedCampaignIds = collect();
        if ($mode === 'monthly') {
            $closingPassedCampaignIds = $campaigns->filter(function ($c) use ($year, $month) {
                return now()->gt($c->closingDateForPeriod($year, $month));
            })->pluck('id');
        }

        // 全否認キャンペーンID。is_all_deniedは月ごとの実績フラグなので、月次表示では選択中の月だけに
        // 絞る（他の月まで巻き込むと表示・トグルの両方でおかしくなる。2026-09-29修正）。
        // 累計表示は期間全体のどこかで全否認があった案件を示す一覧なので従来通り期間内のどこかでtrueなら対象。
        // 全否認・紹介全否認はcampaign_id+period単位の実績フラグで、コース分割の有無に関わらず案件全体に
        // 適用される（コースごとに分けられる概念ではないため、常にcourse_id=nullの行にのみ立てる）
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

        // 画面表示用の行を組み立てる。コース指定設定で案件単価が異なるコース（billingUnits()が複数返す場合）が
        // あれば、通常コース分＋コースごとに行を分ける（2026-12-30追加）。通常は1案件=1行のまま
        $displayRows = collect();
        foreach ($campaigns as $campaign) {
            $units = $campaign->billingUnits();
            $splitCourseIds = $units->pluck('course_id')->filter()->values();
            $campaignStatRows = $statsByCampaign->get($campaign->id, collect());
            $isAllDenied = $allDeniedCampaignIds->contains($campaign->id);
            $isReferralDenied = $referralDeniedCampaignIds->contains($campaign->id);

            foreach ($units as $unit) {
                if ($unit->course_id === null) {
                    $completedCount = 0;
                    $approvedCount = 0;
                    foreach ($campaignStatRows as $row) {
                        if ($splitCourseIds->contains($row->course_id)) continue;
                        $completedCount += (int) $row->completed_count;
                        $approvedCount  += (int) $row->approved_count;
                    }
                } else {
                    $statRow = $campaignStatRows->firstWhere('course_id', $unit->course_id);
                    $completedCount = (int) ($statRow->completed_count ?? 0);
                    $approvedCount  = (int) ($statRow->approved_count ?? 0);
                }

                $reflectionKey  = $campaign->id . ':' . ($unit->course_id ?? 'base');
                $reflection     = $reflectionsByKey->get($reflectionKey);
                $reflectCount   = $reflection?->reflection_count ?? 0;

                if ($completedCount < 1 && !$reflection) continue;

                $unitPrice   = $unit->unit_price;
                $grossUnit   = $unit->course ? $unit->course->grossProfit() : ($campaign->gross_profit ?? 0);

                $displayRows->push((object) [
                    'campaign'           => $campaign,
                    'course_id'          => $unit->course_id,
                    'label_suffix'       => $unit->label_suffix,
                    'is_base'            => $unit->course_id === null,
                    'has_split'          => $units->count() > 1,
                    'completed_count'    => $completedCount,
                    'approved_count'     => $approvedCount,
                    'reflect_count'      => $reflectCount,
                    'unit_price'         => $unitPrice,
                    'gross_profit_unit'  => $grossUnit,
                    'sales'              => $reflectCount * $unitPrice,
                    'gross'              => $reflectCount * $grossUnit,
                    'is_all_denied'      => $isAllDenied,
                    'is_referral_denied' => $isReferralDenied,
                    'is_low_reflect'     => $completedCount > 10 && $reflectCount / $completedCount <= 0.7,
                ]);
            }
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
            $visibleCampaignIds = $displayRows->pluck('campaign.id')->unique();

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
            'displayRows',
            'year', 'month', 'mode', 'months', 'addableCampaigns',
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
            ['campaign_id' => $campaign->id, 'course_id' => null, 'period_year' => $validated['year'], 'period_month' => $validated['month']],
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
            // コース指定設定で案件単価が異なるコースの行を更新する場合のみ指定される（2026-12-30追加）
            'course_id'        => 'nullable|integer|exists:campaign_courses,id',
        ]);

        CampaignApprovalReflection::updateOrCreate(
            [
                'campaign_id'  => $campaign->id,
                'course_id'    => $validated['course_id'] ?? null,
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
        // 全否認・紹介全否認は案件全体の実績フラグでコースごとには分けられないため、常にcourse_id=nullの
        // 通常コース分の行に立てる（コース分割の有無に関わらず）
        $reflection = CampaignApprovalReflection::firstOrCreate(
            ['campaign_id' => $campaign->id, 'course_id' => null, 'period_year' => $validated['year'], 'period_month' => $validated['month']],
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
            ['campaign_id' => $campaign->id, 'course_id' => null, 'period_year' => $validated['year'], 'period_month' => $validated['month']],
            ['reflection_count' => 0, 'updated_by' => Auth::id()]
        );

        $newVal = !$reflection->referral_all_denied;
        $reflection->update(['referral_all_denied' => $newVal, 'updated_by' => Auth::id()]);

        return response()->json(['referral_all_denied' => $newVal]);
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
                [$py, $pm] = Campaign::shiftedPeriod($closingDate, (int) $row->y, (int) $row->m, (int) $row->d);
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

}
