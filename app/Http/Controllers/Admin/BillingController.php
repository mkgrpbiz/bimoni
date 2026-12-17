<?php

namespace App\Http\Controllers\Admin;

use App\Http\Controllers\Controller;
use App\Models\Application;
use App\Models\BillingCarryover;
use App\Models\BillingInvoiceSetting;
use App\Models\Campaign;
use App\Models\CampaignApprovalReflection;
use App\Models\CampaignBillingRecord;
use Carbon\Carbon;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;

class BillingController extends Controller
{
    // 支払い日（payment_timing）→ 何ヶ月前の実績月を集計対象にするか
    private const OFFSET_MONTHS = ['翌月末' => 1, '翌々月末' => 2];

    private const COMPLETED_STATUSES = ['completed', 'reported', 'approved', 'point_granted'];

    // 管理者管理の閲覧可能メニュー設定（accessible_menus）で許可された管理者のみアクセス可。
    // URLを直接叩いた場合もここで弾く。
    private function ensureBillingAccess(): void
    {
        abort_unless(Auth::guard('web')->user()?->canAccessMenu('billing'), 403);
    }

    public function index(Request $request)
    {
        $this->ensureBillingAccess();

        $year  = (int)($request->input('year',  now()->year));
        $month = (int)($request->input('month', now()->month));
        $mode  = $request->input('mode', 'monthly'); // monthly or cumulative

        $campaigns = Campaign::whereNotNull('payment_timing')
            ->orderBy('sort_order')->orderBy('id')
            ->get();

        // インボイス設定は月ごとに切り替えられる（加入前はOFFにしておき、加入した月からONにする運用）。
        // 累計モードでもyear/monthは常に算出済み（未指定時は現在月）なので、そのまま使う
        $invoiceEnabled = BillingInvoiceSetting::enabledFor($year, $month);
        $invoiceMultiplier = $invoiceEnabled ? 1 : 0.98;

        // 確定件数・経費・備考・全否認は常に「この支払い月（year/month。累計モードは未指定なら現在月）」
        // の1レコードだけを編集対象にする。累計モードで変わるのは承認件数・暫定売上（全期間合算）のみ
        $billingRecords = CampaignBillingRecord::where('payment_year', $year)
            ->where('payment_month', $month)
            ->get()->keyBy('campaign_id');

        if ($mode === 'monthly') {
            $carryIn  = BillingCarryover::incomingFor($year, $month);
            $carryOut = (int) (BillingCarryover::where('year', $year)->where('month', $month)->value('amount') ?? 0);
        } else {
            // 累計モードもこの機能の運用開始月（MIN_PAYMENT_YEAR/MIN_PAYMENT_MONTH）の支払い分から集計する。
            // 支払いタイミング（翌月末=1ヶ月前, 翌々月末=2ヶ月前）によって対応する実績月の下限が異なるため、
            // オフセットごとに実績月の下限を計算してから集計する（オフセットの種類は現状1・2の2通りのみ）
            $reflectionsCumulativeByOffset = [];
            $minPerfByOffset = [];
            foreach (array_unique(self::OFFSET_MONTHS) as $offsetVal) {
                $minPerf = Carbon::createFromDate(self::MIN_PAYMENT_YEAR, self::MIN_PAYMENT_MONTH, 1)
                    ->subMonthsNoOverflow($offsetVal);
                $minPerfByOffset[$offsetVal] = $minPerf;
                $reflectionsCumulativeByOffset[$offsetVal] = CampaignApprovalReflection::selectRaw(
                        'campaign_id, SUM(reflection_count) as reflection_count'
                    )
                    ->where(function ($q) use ($minPerf) {
                        $q->where('period_year', '>', $minPerf->year)
                            ->orWhere(function ($q2) use ($minPerf) {
                                $q2->where('period_year', $minPerf->year)->where('period_month', '>=', $minPerf->month);
                            });
                    })
                    ->groupBy('campaign_id')
                    ->get()->keyBy('campaign_id');
            }

            $carryIn  = 0;
            $carryOut = 0;
        }

        $rows = collect();
        $provisionalSales = 0;
        $confirmedSales    = 0;
        $totalExpense      = 0;

        foreach ($campaigns as $campaign) {
            $offset = self::OFFSET_MONTHS[$campaign->payment_timing] ?? null;
            if ($offset === null) continue;

            // 承認反映管理と連動: この支払い月に対応する実績月の「反映数」「全否認」をそのまま使う
            // （Applicationテーブルを直接数えるとスタッフが承認反映側で手動調整・全否認にした結果と
            // ズレるため、必ずCampaignApprovalReflection経由で参照する）。全否認フラグは累計モードでも
            // この1ヶ月分のまま（全否認ボタンが対象とする期間と常に一致させるため）
            $perf = Carbon::createFromDate($year, $month, 1)->subMonthsNoOverflow($offset);
            $reflection = CampaignApprovalReflection::where('campaign_id', $campaign->id)
                ->where('period_year', $perf->year)
                ->where('period_month', $perf->month)
                ->first();
            $isAllDenied = (bool) ($reflection->is_all_denied ?? false);
            $perfYear  = $perf->year;
            $perfMonth = $perf->month;

            // 実施完了数（Application.completed_at基準）は締め日（closing_date）を考慮した実績月の
            // 範囲で数える必要があるため、成果反映管理（ApprovalReflectionController）と同じ
            // Campaign::closingWindow()を使う（単純な暦月集計だと20日/25日締めの案件がズレる）
            if ($mode === 'monthly') {
                $approvedCount  = $reflection->reflection_count ?? 0;
                [$windowStart, $windowEnd] = $campaign->closingWindow($perfYear, $perfMonth);
                $completedCount = Application::where('campaign_id', $campaign->id)
                    ->whereIn('status', self::COMPLETED_STATUSES)
                    ->whereBetween('completed_at', [$windowStart, $windowEnd])
                    ->count();
            } else {
                $approvedCount  = $reflectionsCumulativeByOffset[$offset]->get($campaign->id)->reflection_count ?? 0;
                $minPerf = $minPerfByOffset[$offset];
                [$cumulativeStart] = $campaign->closingWindow($minPerf->year, $minPerf->month);
                $completedCount = Application::where('campaign_id', $campaign->id)
                    ->whereIn('status', self::COMPLETED_STATUSES)
                    ->where('completed_at', '>=', $cumulativeStart)
                    ->count();
            }

            $record = $billingRecords->get($campaign->id);
            $confirmedCount = $record->confirmed_count ?? 0;
            $expense        = $record->expense ?? 0;
            $note           = $record->note ?? '';
            $nextMonthBillingCount = $record->next_month_billing_count ?? 0;
            $isDone         = (bool) ($record->is_done ?? false);

            // 前月持越: 承認タイミングの都合で前月に「翌月請求件数」として退避された分を、
            // この月の暫定売上にそのまま合算する（スプレッド管理からの移行に合わせるため）
            $prev = Carbon::createFromDate($year, $month, 1)->subMonthNoOverflow();
            $carryInRecord = CampaignBillingRecord::where('campaign_id', $campaign->id)
                ->where('payment_year', $prev->year)
                ->where('payment_month', $prev->month)
                ->first();
            $carryInCount = $carryInRecord->next_month_billing_count ?? 0;

            if ($approvedCount < 1 && !$record && $carryInCount < 1) continue;

            // 直近で経費を入力した過去の月（現在表示中の月より前）を案件名の横に参考表示する
            $pastExpenseRecord = CampaignBillingRecord::where('campaign_id', $campaign->id)
                ->where('expense', '>', 0)
                ->where(function ($q) use ($year, $month) {
                    $q->where('payment_year', '<', $year)
                        ->orWhere(function ($q2) use ($year, $month) {
                            $q2->where('payment_year', $year)->where('payment_month', '<', $month);
                        });
                })
                ->orderByDesc('payment_year')->orderByDesc('payment_month')
                ->first();

            $unitPrice = $campaign->campaign_unit_price ?? 0;
            // 暫定売上は全否認でも0にしない（承認反映管理と違い、このページでは参考値としてそのまま出す）。
            // インボイス控除は確定売上にのみ適用する（暫定はあくまで参考値のため控除前の金額のまま）。
            // 確定売上は全否認なら0になる
            $provisional = (int) round(($approvedCount + $carryInCount) * $unitPrice);
            $confirmed   = $isAllDenied ? 0 : (int) round($confirmedCount * $unitPrice * $invoiceMultiplier);

            $provisionalSales += $provisional;
            $confirmedSales   += $confirmed;
            $totalExpense     += $expense;

            $rows->push((object)[
                'campaign'        => $campaign,
                'completed_count' => $completedCount,
                'approved_count'  => $approvedCount,
                'provisional'     => $provisional,
                'confirmed_count' => $confirmedCount,
                'confirmed'       => $confirmed,
                'expense'         => $expense,
                'note'            => $note,
                'is_all_denied'   => $isAllDenied,
                'perf_year'       => $perfYear,
                'perf_month'      => $perfMonth,
                'past_expense_month'  => $pastExpenseRecord->payment_month ?? null,
                'past_expense_amount' => $pastExpenseRecord->expense ?? null,
                'carry_in_count'  => $carryInCount,
                'next_month_billing_count' => $nextMonthBillingCount,
                'is_done'         => $isDone,
            ]);
        }

        $months = $this->availableMonths();

        // 請求額 = 確定売上 - 前月繰越金 - 経費
        $billingAmount = $confirmedSales - $carryIn - $totalExpense;

        // 売上確定進捗カード用の集計。合計実施完了数・合計成果反映数には前月持越分も含める
        // （暫定売上の算出と揃えるため。成果反映数が持越分込みなのに実施完了数だけ含まないと数字が食い違う）
        $totalCompletedCount = $rows->sum('completed_count') + $rows->sum('carry_in_count');
        $totalApprovedCount  = $rows->sum('approved_count') + $rows->sum('carry_in_count');
        $totalConfirmedCount = $rows->sum('confirmed_count');

        $doneCampaignCount  = $rows->where('is_done', true)->count();
        $totalCampaignCount = $rows->count();
        $undoneCampaignCount = $totalCampaignCount - $doneCampaignCount;
        $doneCampaignRate   = $totalCampaignCount > 0 ? (int) round($doneCampaignCount / $totalCampaignCount * 100) : 0;

        // 確定率＝確定件数/実施完了数、売上確定率＝確定売上/暫定売上。どちらも確定済み（is_done）の
        // 案件だけを対象に集計する（未確定の案件は計算に入れない。以前は「対象期間の全案件が
        // is_done」でないと丸ごとnullにしていたが、一部だけ確定済みでもその分だけ計算できる方が実用的なため変更）
        if ($mode === 'monthly') {
            $doneRows = $rows->where('is_done', true);
            $doneCompletedSum      = $doneRows->sum('completed_count') + $doneRows->sum('carry_in_count');
            $doneConfirmedCountSum = $doneRows->sum('confirmed_count');
            $doneProvisionalSum    = $doneRows->sum('provisional');
            $doneConfirmedSalesSum = $doneRows->sum('confirmed');

            $confirmedCountRate = $doneCompletedSum > 0 ? (int) round($doneConfirmedCountSum / $doneCompletedSum * 100) : null;
            $salesConfirmedRate = $doneProvisionalSum > 0 ? (int) round($doneConfirmedSalesSum / $doneProvisionalSum * 100) : null;
        } else {
            $doneCompletedSum      = 0;
            $doneConfirmedCountSum = 0;
            $doneProvisionalSum    = 0;
            $doneConfirmedSalesSum = 0;

            // createFromDate()は時刻部分を現在時刻のまま引き継ぐため、startOfMonth()で時刻を
            // 0時に揃えた$endと比較すると、同じ年月でも時刻の差でlte()がfalseになり当月が
            // ループから漏れることがあった（日付だけを見たいので明示的にstartOfDay()で揃える）
            $cursor = Carbon::createFromDate(self::MIN_PAYMENT_YEAR, self::MIN_PAYMENT_MONTH, 1)->startOfDay();
            $end    = now()->copy()->startOfMonth();
            while ($cursor->lte($end)) {
                $stats = $this->monthStats($cursor->year, $cursor->month);
                $doneCompletedSum      += $stats['doneCompleted'];
                $doneConfirmedCountSum += $stats['doneConfirmedCount'];
                $doneProvisionalSum    += $stats['doneProvisional'];
                $doneConfirmedSalesSum += $stats['doneConfirmedSales'];
                $cursor->addMonthNoOverflow();
            }

            $confirmedCountRate = $doneCompletedSum > 0 ? (int) round($doneConfirmedCountSum / $doneCompletedSum * 100) : null;
            $salesConfirmedRate = $doneProvisionalSum > 0 ? (int) round($doneConfirmedSalesSum / $doneProvisionalSum * 100) : null;
        }

        $cumulativePeriodLabel = self::CUMULATIVE_PERIOD_LABEL;
        $cumulativeChartData   = $mode === 'cumulative' ? $this->cumulativePeriodChartData() : null;

        return view('admin.billing.index', compact(
            'rows', 'year', 'month', 'mode', 'months', 'cumulativePeriodLabel', 'cumulativeChartData',
            'invoiceEnabled', 'carryIn', 'carryOut',
            'provisionalSales', 'confirmedSales', 'totalExpense', 'billingAmount',
            'totalCompletedCount', 'totalApprovedCount', 'totalConfirmedCount', 'confirmedCountRate', 'salesConfirmedRate',
            'doneCampaignCount', 'totalCampaignCount', 'undoneCampaignCount', 'doneCampaignRate'
        ));
    }

    public function update(Request $request, Campaign $campaign)
    {
        $this->ensureBillingAccess();

        $validated = $request->validate([
            'year'                     => 'required|integer|min:2020|max:2099',
            'month'                    => 'required|integer|min:1|max:12',
            'confirmed_count'          => 'required|integer|min:0',
            'next_month_billing_count' => 'nullable|integer|min:0',
            'expense'                  => 'nullable|integer|min:0',
            'note'                     => 'nullable|string|max:1000',
            'is_done'                  => 'nullable|boolean',
        ]);

        CampaignBillingRecord::updateOrCreate(
            [
                'campaign_id'   => $campaign->id,
                'payment_year'  => $validated['year'],
                'payment_month' => $validated['month'],
            ],
            [
                'confirmed_count'          => $validated['confirmed_count'],
                'next_month_billing_count' => $validated['next_month_billing_count'] ?? 0,
                'expense'                 => $validated['expense'] ?? 0,
                'note'                    => $validated['note'] ?? null,
                'is_done'                 => $validated['is_done'] ?? false,
                'updated_by'              => Auth::id(),
            ]
        );

        return response()->json(['ok' => true]);
    }

    public function updateCarryover(Request $request)
    {
        $this->ensureBillingAccess();

        $validated = $request->validate([
            'year'   => 'required|integer|min:2020|max:2099',
            'month'  => 'required|integer|min:1|max:12',
            'amount' => 'required|integer',
        ]);

        BillingCarryover::updateOrCreate(
            ['year' => $validated['year'], 'month' => $validated['month']],
            ['amount' => $validated['amount'], 'updated_by' => Auth::id()]
        );

        return response()->json(['ok' => true]);
    }

    public function updateInvoiceSetting(Request $request)
    {
        $this->ensureBillingAccess();

        $validated = $request->validate([
            'year'            => 'required|integer|min:2020|max:2099',
            'month'           => 'required|integer|min:1|max:12',
            'invoice_enabled' => 'required|boolean',
        ]);

        BillingInvoiceSetting::updateOrCreate(
            ['year' => $validated['year'], 'month' => $validated['month']],
            ['invoice_enabled' => $validated['invoice_enabled']]
        );

        return response()->json(['ok' => true]);
    }

    // この機能の運用開始月（2026年11月末請求分）より前は表示しない
    private const MIN_PAYMENT_YEAR  = 2026;
    private const MIN_PAYMENT_MONTH = 11;

    // 累計選択肢のラベル（現在は「2期」固定。次の期が必要になったら手動で追加する）
    private const CUMULATIVE_PERIOD_LABEL = '2026/10〜2027/9（2期累計）';

    // 「2期」は支払い月ベースで12ヶ月固定（MIN_PAYMENT_YEAR/MONTHが開始月）
    private const CUMULATIVE_PERIOD_LENGTH_MONTHS = 12;

    // 累計モードのグラフ用に、「2期」内の支払い月を1ヶ月ずつmonthStats()で集計する
    // （まだ来ていない月は0/nullのまま出す。確定率・売上確定率はその月が全完了の場合のみ算出）
    private function cumulativePeriodChartData(): array
    {
        $labels = [];
        $provisional = [];
        $confirmedSales = [];
        $totalApproved = [];
        $totalConfirmed = [];
        $confirmedCountRate = [];
        $salesConfirmedRate = [];

        $cursor = Carbon::createFromDate(self::MIN_PAYMENT_YEAR, self::MIN_PAYMENT_MONTH, 1);
        for ($i = 0; $i < self::CUMULATIVE_PERIOD_LENGTH_MONTHS; $i++) {
            $stats = $this->monthStats($cursor->year, $cursor->month);

            $labels[]          = $cursor->format('n') . '月';
            $provisional[]     = $stats['provisional'];
            $confirmedSales[]  = $stats['confirmedSales'];
            $totalApproved[]   = $stats['totalApproved'];
            $totalConfirmed[]  = $stats['totalConfirmed'];
            $confirmedCountRate[] = $stats['doneCompleted'] > 0
                ? (int) round($stats['doneConfirmedCount'] / $stats['doneCompleted'] * 100) : null;
            $salesConfirmedRate[] = $stats['doneProvisional'] > 0
                ? (int) round($stats['doneConfirmedSales'] / $stats['doneProvisional'] * 100) : null;

            $cursor->addMonthNoOverflow();
        }

        return compact('labels', 'provisional', 'confirmedSales', 'totalApproved', 'totalConfirmed', 'confirmedCountRate', 'salesConfirmedRate');
    }

    // 確定率・売上確定率の累計集計用。指定した支払い月1ヶ月分だけの承認件数・確定件数・
    // 暫定/確定売上・完了件数を、index()のメインループと同じ条件で計算する（画面表示用の$rowsは作らない軽量版）
    private function monthStats(int $year, int $month): array
    {
        $campaigns = Campaign::whereNotNull('payment_timing')->get();
        $billingRecords = CampaignBillingRecord::where('payment_year', $year)
            ->where('payment_month', $month)
            ->get()->keyBy('campaign_id');
        $invoiceMultiplier = BillingInvoiceSetting::enabledFor($year, $month) ? 1 : 0.98;

        $totalApproved  = 0;
        $totalConfirmed = 0;
        $provisional    = 0;
        $confirmedSales = 0;

        // 確定率・売上確定率用。確定済み（is_done）の案件だけを対象に集計する
        $doneCompleted      = 0;
        $doneConfirmedCount = 0;
        $doneProvisional    = 0;
        $doneConfirmedSales = 0;

        foreach ($campaigns as $campaign) {
            $offset = self::OFFSET_MONTHS[$campaign->payment_timing] ?? null;
            if ($offset === null) continue;

            $perf = Carbon::createFromDate($year, $month, 1)->subMonthsNoOverflow($offset);
            $reflection = CampaignApprovalReflection::where('campaign_id', $campaign->id)
                ->where('period_year', $perf->year)
                ->where('period_month', $perf->month)
                ->first();
            $isAllDenied   = (bool) ($reflection->is_all_denied ?? false);
            $approvedCount = $reflection->reflection_count ?? 0;

            $record         = $billingRecords->get($campaign->id);
            $confirmedCount = $record->confirmed_count ?? 0;
            $isDone         = (bool) ($record->is_done ?? false);

            $prev = Carbon::createFromDate($year, $month, 1)->subMonthNoOverflow();
            $carryInRecord = CampaignBillingRecord::where('campaign_id', $campaign->id)
                ->where('payment_year', $prev->year)
                ->where('payment_month', $prev->month)
                ->first();
            $carryInCount = $carryInRecord->next_month_billing_count ?? 0;

            if ($approvedCount < 1 && !$record && $carryInCount < 1) continue;

            $unitPrice = $campaign->campaign_unit_price ?? 0;
            $rowProvisional    = ($approvedCount + $carryInCount) * $unitPrice;
            $rowConfirmedSales = $isAllDenied ? 0 : round($confirmedCount * $unitPrice * $invoiceMultiplier);

            $totalApproved  += $approvedCount + $carryInCount;
            $totalConfirmed += $confirmedCount;
            $provisional    += $rowProvisional;
            $confirmedSales += $rowConfirmedSales;

            if ($isDone) {
                [$windowStart, $windowEnd] = $campaign->closingWindow($perf->year, $perf->month);
                $completedCount = Application::where('campaign_id', $campaign->id)
                    ->whereIn('status', self::COMPLETED_STATUSES)
                    ->whereBetween('completed_at', [$windowStart, $windowEnd])
                    ->count();

                $doneCompleted      += $completedCount + $carryInCount;
                $doneConfirmedCount += $confirmedCount;
                $doneProvisional    += $rowProvisional;
                $doneConfirmedSales += $rowConfirmedSales;
            }
        }

        return compact('totalApproved', 'totalConfirmed', 'provisional', 'confirmedSales',
            'doneCompleted', 'doneConfirmedCount', 'doneProvisional', 'doneConfirmedSales');
    }

    // 運用開始月〜翌々月までを選択肢にする（支払いは最大翌々月末のため、先の月も選べるようにしておく）
    private function availableMonths(): array
    {
        $months = [];
        for ($i = 2; $i >= -12; $i--) {
            $d = now()->copy()->addMonthsNoOverflow($i)->startOfMonth();
            if ($d->year < self::MIN_PAYMENT_YEAR || ($d->year === self::MIN_PAYMENT_YEAR && $d->month < self::MIN_PAYMENT_MONTH)) {
                continue;
            }
            // 表示は実績月寄りの「Y/n」を主表示にし、実際の支払い月を（n月末請求）で添える
            $mainDate = $d->copy()->subMonthNoOverflow();
            $months[] = ['year' => $d->year, 'month' => $d->month, 'label' => $mainDate->format('Y/n') . '（' . $d->month . '月末請求）'];
        }
        return $months;
    }
}
