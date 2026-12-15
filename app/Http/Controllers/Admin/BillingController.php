<?php

namespace App\Http\Controllers\Admin;

use App\Http\Controllers\Controller;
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

    // 承認反映管理（CampaignApprovalReflection）と同じ、旧体制期間を除外するSQL条件
    private const EXCLUDE_PERIOD_SQL = "(period_year > 2026 OR (period_year = 2026 AND period_month >= 2))";

    public function index(Request $request)
    {
        $year  = (int)($request->input('year',  now()->year));
        $month = (int)($request->input('month', now()->month));
        $mode  = $request->input('mode', 'monthly'); // monthly or cumulative

        $campaigns = Campaign::whereNotNull('payment_timing')
            ->orderBy('sort_order')->orderBy('id')
            ->get();

        // インボイス設定は月ごとに切り替えられる（加入前はOFFにしておき、加入した月からONにする運用）。
        // 累計モードは複数月をまたぐため単純化し、現在の月の設定を代表値として使う
        $invoiceEnabled = BillingInvoiceSetting::enabledFor(
            $mode === 'monthly' ? $year : now()->year,
            $mode === 'monthly' ? $month : now()->month
        );
        $invoiceMultiplier = $invoiceEnabled ? 1 : 0.98;

        if ($mode === 'monthly') {
            $billingRecords = CampaignBillingRecord::where('payment_year', $year)
                ->where('payment_month', $month)
                ->get()->keyBy('campaign_id');

            $carryIn  = BillingCarryover::incomingFor($year, $month);
            $carryOut = (int) (BillingCarryover::where('year', $year)->where('month', $month)->value('amount') ?? 0);
        } else {
            $billingRecords = CampaignBillingRecord::selectRaw(
                    'campaign_id, SUM(confirmed_count) as confirmed_count, SUM(expense) as expense'
                )
                ->groupBy('campaign_id')
                ->get()->keyBy('campaign_id');

            // 承認反映管理の累計モードと同じ基準（旧体制期間除外）で反映数・全否認を集計
            $reflectionsCumulative = CampaignApprovalReflection::selectRaw(
                    'campaign_id, SUM(reflection_count) as reflection_count, MAX(is_all_denied) as is_all_denied'
                )
                ->whereRaw(self::EXCLUDE_PERIOD_SQL)
                ->groupBy('campaign_id')
                ->get()->keyBy('campaign_id');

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

            if ($mode === 'monthly') {
                // 承認反映管理と連動: この支払い月に対応する実績月の「反映数」をそのまま承認件数として使う
                // （Applicationテーブルを直接数えるとスタッフが承認反映側で手動調整・全否認にした結果と
                // ズレるため、必ずCampaignApprovalReflection経由で参照する）
                $perf = Carbon::createFromDate($year, $month, 1)->subMonthsNoOverflow($offset);
                $reflection = CampaignApprovalReflection::where('campaign_id', $campaign->id)
                    ->where('period_year', $perf->year)
                    ->where('period_month', $perf->month)
                    ->first();
                $approvedCount = $reflection->reflection_count ?? 0;
                $isAllDenied   = (bool) ($reflection->is_all_denied ?? false);
                $perfYear  = $perf->year;
                $perfMonth = $perf->month;
            } else {
                $reflection = $reflectionsCumulative->get($campaign->id);
                $approvedCount = $reflection->reflection_count ?? 0;
                $isAllDenied   = (bool) ($reflection->is_all_denied ?? false);
                $perfYear  = null;
                $perfMonth = null;
            }

            $record = $billingRecords->get($campaign->id);
            $confirmedCount = $record->confirmed_count ?? 0;
            $expense        = $record->expense ?? 0;
            $note           = $record->note ?? '';

            if ($approvedCount < 1 && !$record) continue;

            $unitPrice = $campaign->campaign_unit_price ?? 0;
            $provisional = $isAllDenied ? 0 : (int) round($approvedCount * $unitPrice * $invoiceMultiplier);
            $confirmed   = $isAllDenied ? 0 : (int) round($confirmedCount * $unitPrice * $invoiceMultiplier);

            $provisionalSales += $provisional;
            $confirmedSales   += $confirmed;
            $totalExpense     += $expense;

            $rows->push((object)[
                'campaign'        => $campaign,
                'approved_count'  => $approvedCount,
                'provisional'     => $provisional,
                'confirmed_count' => $confirmedCount,
                'confirmed'       => $confirmed,
                'expense'         => $expense,
                'note'            => $note,
                'is_all_denied'   => $isAllDenied,
                'perf_year'       => $perfYear,
                'perf_month'      => $perfMonth,
            ]);
        }

        $months = $this->availableMonths();

        return view('admin.billing.index', compact(
            'rows', 'year', 'month', 'mode', 'months',
            'invoiceEnabled', 'carryIn', 'carryOut',
            'provisionalSales', 'confirmedSales', 'totalExpense'
        ));
    }

    public function update(Request $request, Campaign $campaign)
    {
        $validated = $request->validate([
            'year'            => 'required|integer|min:2020|max:2099',
            'month'           => 'required|integer|min:1|max:12',
            'confirmed_count' => 'required|integer|min:0',
            'expense'         => 'nullable|integer|min:0',
            'note'            => 'nullable|string|max:1000',
        ]);

        CampaignBillingRecord::updateOrCreate(
            [
                'campaign_id'   => $campaign->id,
                'payment_year'  => $validated['year'],
                'payment_month' => $validated['month'],
            ],
            [
                'confirmed_count' => $validated['confirmed_count'],
                'expense'         => $validated['expense'] ?? 0,
                'note'            => $validated['note'] ?? null,
                'updated_by'      => Auth::id(),
            ]
        );

        return response()->json(['ok' => true]);
    }

    public function updateCarryover(Request $request)
    {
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

    // 直近12ヶ月〜翌々月までを選択肢にする（支払いは最大翌々月末のため、先の月も選べるようにしておく）
    private function availableMonths(): array
    {
        $months = [];
        for ($i = 2; $i >= -12; $i--) {
            $d = now()->copy()->addMonthsNoOverflow($i)->startOfMonth();
            $months[] = ['year' => $d->year, 'month' => $d->month, 'label' => $d->format('Y年n月')];
        }
        return $months;
    }
}
