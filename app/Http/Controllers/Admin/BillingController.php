<?php

namespace App\Http\Controllers\Admin;

use App\Http\Controllers\Controller;
use App\Models\Application;
use App\Models\BillingCarryover;
use App\Models\BillingSetting;
use App\Models\Campaign;
use App\Models\CampaignBillingRecord;
use Carbon\Carbon;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;

class BillingController extends Controller
{
    // 支払い日（payment_timing）→ 何ヶ月前の実績月を集計対象にするか
    private const OFFSET_MONTHS = ['翌月末' => 1, '翌々月末' => 2];

    public function index(Request $request)
    {
        $year  = (int)($request->input('year',  now()->year));
        $month = (int)($request->input('month', now()->month));
        $mode  = $request->input('mode', 'monthly'); // monthly or cumulative

        $campaigns = Campaign::whereNotNull('payment_timing')
            ->orderBy('sort_order')->orderBy('id')
            ->get();

        $invoiceEnabled = BillingSetting::current()->invoice_enabled;
        $invoiceMultiplier = $invoiceEnabled ? 1 : 0.98;

        if ($mode === 'monthly') {
            $billingRecords = CampaignBillingRecord::where('payment_year', $year)
                ->where('payment_month', $month)
                ->get()->keyBy('campaign_id');

            $carryIn  = BillingCarryover::incomingFor($year, $month);
            $carryOut = (int) (BillingCarryover::where('year', $year)->where('month', $month)->value('amount') ?? 0);
        } else {
            $billingRecords = CampaignBillingRecord::selectRaw(
                    'campaign_id, SUM(confirmed_count) as confirmed_count, SUM(expense) as expense, MAX(is_all_denied) as is_all_denied'
                )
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
                $perf = Carbon::createFromDate($year, $month, 1)->subMonthsNoOverflow($offset);
                $approvedCount = Application::where('campaign_id', $campaign->id)
                    ->whereIn('status', ['approved', 'point_granted'])
                    ->whereYear('completed_at', $perf->year)
                    ->whereMonth('completed_at', $perf->month)
                    ->count();
            } else {
                $approvedCount = Application::where('campaign_id', $campaign->id)
                    ->whereIn('status', ['approved', 'point_granted'])
                    ->count();
            }

            $record = $billingRecords->get($campaign->id);
            $confirmedCount = $record->confirmed_count ?? 0;
            $expense        = $record->expense ?? 0;
            $note           = $record->note ?? '';
            $isAllDenied    = (bool) ($record->is_all_denied ?? false);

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

    public function toggleAllDenied(Request $request, Campaign $campaign)
    {
        $validated = $request->validate([
            'year'  => 'required|integer',
            'month' => 'required|integer',
        ]);

        $record = CampaignBillingRecord::firstOrCreate(
            ['campaign_id' => $campaign->id, 'payment_year' => $validated['year'], 'payment_month' => $validated['month']],
            ['updated_by' => Auth::id()]
        );

        $newVal = !$record->is_all_denied;
        $record->update(['is_all_denied' => $newVal, 'updated_by' => Auth::id()]);

        return response()->json(['is_all_denied' => $newVal]);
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
        $validated = $request->validate(['invoice_enabled' => 'required|boolean']);

        BillingSetting::current()->update(['invoice_enabled' => $validated['invoice_enabled']]);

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
