<?php

namespace App\Http\Controllers\Admin;

use App\Http\Controllers\Controller;
use App\Models\Application;
use App\Models\Campaign;
use App\Models\MonitorReport;
use App\Services\LineMessagingService;
use App\Services\UserReferralService;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\View\View;

class ReportController extends Controller
{
    public function index(Request $request): View
    {
        $status = $request->input('status', 'pending');

        $query = MonitorReport::with(['user', 'campaign', 'images', 'application.course'])
            ->where('status', $status)
            ->latest();

        if ($request->filled('q')) {
            $query->whereHas('user', function ($q) use ($request) {
                $q->where('bimoni_user_id', 'like', '%' . $request->q . '%')
                  ->orWhere('line_display_name', 'like', '%' . $request->q . '%')
                  ->orWhere('name', 'like', '%' . $request->q . '%')
                  ->orWhere('name_kana', 'like', '%' . $request->q . '%');
            });
        }

        $reports = $query->paginate(20)->withQueryString();

        $counts = MonitorReport::selectRaw('status, count(*) as count')
            ->groupBy('status')
            ->pluck('count', 'status');

        return view('admin.reports.index', compact('reports', 'status', 'counts'));
    }

    public function show(MonitorReport $report): View
    {
        $report->load(['user', 'campaign', 'application.course', 'images', 'reviewedBy']);

        $duplicates = $report->campaign_id
            ? MonitorReport::with(['images', 'application.course'])
                ->where('user_id', $report->user_id)
                ->where('campaign_id', $report->campaign_id)
                ->where('id', '!=', $report->id)
                ->latest()
                ->get()
            : collect();

        $campaigns = Campaign::orderBy('sort_order')->orderBy('id')->get(['id', 'title', 'status']);

        // 「その他」報告を応募と紐付けるための候補（同じユーザーの応募。既に別の報告が紐付いている応募は
        // 選ぶと確実に重複になるため除外する）。継続前提（2回前提/3回前提）商品は2回目・3回目を
        // 個別の候補として出せるよう、応募単位ではなく「応募×回数」単位で候補を作る
        $linkedApplicationIds = MonitorReport::where('id', '!=', $report->id)
            ->whereNotNull('application_id')
            ->pluck('application_id');
        $linkedRoundKeys = MonitorReport::where('id', '!=', $report->id)
            ->whereNotNull('application_id')
            ->whereNotNull('continuation_round')
            ->get(['application_id', 'continuation_round'])
            ->map(fn($r) => $r->application_id . ':' . $r->continuation_round)
            ->all();

        $candidateApplications = Application::with(['campaign:id,title,continuation_condition', 'course'])
            ->where('user_id', $report->user_id)
            ->orderByDesc('applied_at')
            ->get();

        $linkableOptions = collect();
        foreach ($candidateApplications as $la) {
            $roundCount = $la->continuationRoundCount();
            if ($roundCount) {
                // 初回相当（round=null）は従来通り、他の報告が1件でも紐付いていれば除外
                if (!$linkedApplicationIds->contains($la->id)) {
                    $linkableOptions->push(['application' => $la, 'round' => null]);
                }
                // 2回目・3回目は回ごとに個別判定（同じ応募に複数の継続報告を許容するため）
                foreach (range(2, $roundCount) as $round) {
                    if (!in_array($la->id . ':' . $round, $linkedRoundKeys)) {
                        $linkableOptions->push(['application' => $la, 'round' => $round]);
                    }
                }
            } elseif (!$linkedApplicationIds->contains($la->id)) {
                $linkableOptions->push(['application' => $la, 'round' => null]);
            }
        }

        return view('admin.reports.show', compact('report', 'duplicates', 'campaigns', 'linkableOptions'));
    }

    public function approve(MonitorReport $report, UserReferralService $userReferralService): RedirectResponse
    {
        $report->update([
            'status'      => 'approved',
            'reviewed_by' => Auth::guard('web')->id(),
            'reviewed_at' => now(),
            'reject_reason' => null,
        ]);

        $report->application?->update([
            'status'      => 'approved',
            'approved_at' => now(),
        ]);

        $userReferralService->grantForApprovedReport($report->fresh('user'));

        return back()->with('success', '報告を承認しました。');
    }

    public function reject(Request $request, MonitorReport $report, LineMessagingService $lineService): RedirectResponse
    {
        $request->validate(['reject_reason' => 'required|string|max:500']);

        $report->update([
            'status'        => 'rejected',
            'reject_reason' => $request->reject_reason,
            'reviewed_by'   => Auth::guard('web')->id(),
            'reviewed_at'   => now(),
        ]);

        $report->application?->update(['status' => 'reported']);

        $productLabel = $report->campaign?->title ?? 'その他報告';

        $msg = "【モニター報告について】\n"
            . "{$productLabel}\n\n"
            . "差戻しとなりました。\n\n"
            . "理由：{$request->reject_reason}\n\n"
            . "お手数ですが、内容をご確認の上、再度報告フォームよりご報告ください。";

        $lineService->sendPush($report->user_id, $msg, 'report_rejection');

        return back()->with('success', '差戻し・LINE通知を送信しました。');
    }

    public function revert(MonitorReport $report): RedirectResponse
    {
        $report->update([
            'status'        => 'pending',
            'reviewed_by'   => null,
            'reviewed_at'   => null,
            'reject_reason' => null,
        ]);

        $report->application?->update(['status' => 'reported']);

        return back()->with('success', '承認待ちに戻しました。');
    }

    public function updateCampaign(Request $request, MonitorReport $report, UserReferralService $userReferralService): RedirectResponse
    {
        $request->validate([
            'campaign_id' => 'required|exists:campaigns,id',
        ]);

        // 紹介単価のスナップショットも案件変更のタイミングで更新する（変更後の案件の現在単価を使う）
        $report->update([
            'campaign_id'  => $request->campaign_id,
            'referral_fee' => Campaign::find($request->campaign_id)?->referral_fee,
        ]);

        $userReferralService->grantForApprovedReport($report->fresh('user'));

        return $this->redirectWithDuplicateWarning($report->fresh(), '案件を変更しました。');
    }

    public function updatePurchaseType(Request $request, MonitorReport $report, UserReferralService $userReferralService): RedirectResponse
    {
        $request->validate([
            'purchase_type' => 'required|in:initial,continuation,other',
        ]);

        $data = ['purchase_type' => $request->purchase_type];

        // キャンペーンボーナスは初回購入のみ対象。継続/その他に変更した場合は取り消し、
        // 初回に変更した場合でまだ未設定なら応募から補完する
        if ($request->purchase_type !== 'initial') {
            $data['bonus_amount'] = null;
        } elseif (blank($report->bonus_amount) && $report->application) {
            $data['bonus_amount'] = $report->application->bonus_amount;
        }

        $report->update($data);

        // 「その他」で承認済みだった報告を後からinitialへ修正した場合など、
        // approve()時点では対象外だった報告がここで初めて招待報酬の対象になることがあるため再チェックする
        $userReferralService->grantForApprovedReport($report->fresh('user'));

        return $this->redirectWithDuplicateWarning($report->fresh(), '報告種別を変更しました。');
    }

    // 「その他」報告を、実際に応募済みのApplicationと紐付ける。
    // 案件変更・報告種別変更だけでは application_id が入らず、同じ応募に対する
    // 重複報告の検知（通常の応募経由フローが使う仕組み）が効かないまま二重支払いが起きたことがあったため、
    // 応募と紐付けた場合はここで確実に重複チェックし、campaign_id・bonus_amountも応募から引き継ぐ
    public function linkApplication(Request $request, MonitorReport $report, UserReferralService $userReferralService): RedirectResponse
    {
        $request->validate([
            'application_id'     => 'required|exists:applications,id',
            'continuation_round' => 'nullable|integer|in:2,3,4,5,6',
        ]);

        $application = Application::where('id', $request->application_id)
            ->where('user_id', $report->user_id)
            ->first();

        if (!$application) {
            return back()->with('error', 'この応募は対象ユーザーのものではありません。');
        }

        if ($request->continuation_round) {
            // 継続前提商品の2回目・3回目: 同じ応募・同じ回の非却下報告がある場合のみ重複とみなす
            $duplicate = MonitorReport::where('application_id', $application->id)
                ->where('id', '!=', $report->id)
                ->where('status', '!=', 'rejected')
                ->where('continuation_round', $request->continuation_round)
                ->first();
        } else {
            // リンク元の報告はまだ「その他」のままのことが多く、その時点のpurchase_typeで比較しても
            // 意味がないため、応募に既に紐づいている初回/継続（回数指定なし）報告の有無そのものをチェックする
            $duplicate = MonitorReport::where('application_id', $application->id)
                ->where('id', '!=', $report->id)
                ->where('status', '!=', 'rejected')
                ->whereNull('continuation_round')
                ->whereIn('purchase_type', ['initial', 'continuation'])
                ->first();
        }

        if ($duplicate) {
            return back()->with('error', "この応募には既に報告（report_id={$duplicate->id}、{$duplicate->getStatusLabel()}）が紐付いています。重複の可能性があるため紐付けを中止しました。");
        }

        // キャンペーンボーナスは初回購入のみ対象。continuation_round指定時（継続の2・3回目）や
        // 既にpurchase_typeがcontinuationに設定されている場合は対象外
        $bonusAmount = ($request->continuation_round || $report->purchase_type === 'continuation')
            ? null
            : ($report->bonus_amount ?? $application->bonus_amount);

        $report->update([
            'application_id'     => $application->id,
            'campaign_id'        => $application->campaign_id,
            'referral_fee'       => $application->campaign?->referral_fee,
            'bonus_amount'       => $bonusAmount,
            'continuation_round' => $request->continuation_round,
        ]);

        $userReferralService->grantForApprovedReport($report->fresh('user'));

        return back()->with('success', '応募と紐付けました。');
    }

    // linkApplication()で紐付けた内容を取り消し、「その他」の状態に戻す
    // （linkApplication()がセットする項目をそのまま元に戻す形。紐付けた後に「その他」へ戻す手段が
    // 無かったため、ここで紐付け解除とpurchase_typeの「その他」への変更を1回の操作でできるようにする）
    public function unlinkApplication(MonitorReport $report): RedirectResponse
    {
        $report->update([
            'application_id'     => null,
            'campaign_id'        => null,
            'referral_fee'       => null,
            'bonus_amount'       => null,
            'continuation_round' => null,
            'purchase_type'      => 'other',
        ]);

        return back()->with('success', '紐付けを解除し、「その他」に戻しました。');
    }

    // 案件変更・報告種別変更の直後に、同じユーザー・同じ案件・同じ報告種別で
    // 既に他の報告（却下済み以外）が無いか確認し、あれば警告を出す
    private function redirectWithDuplicateWarning(MonitorReport $report, string $successMessage): RedirectResponse
    {
        $redirect = back()->with('success', $successMessage);

        if (!$report->campaign_id || $report->purchase_type === 'other') {
            return $redirect;
        }

        $duplicate = MonitorReport::where('user_id', $report->user_id)
            ->where('campaign_id', $report->campaign_id)
            ->where('purchase_type', $report->purchase_type)
            ->where('continuation_round', $report->continuation_round)
            ->where('id', '!=', $report->id)
            ->where('status', '!=', 'rejected')
            ->first();

        if ($duplicate) {
            $redirect->with('warning', "同じユーザー・案件・報告種別の報告が他にもあります（report_id={$duplicate->id}、ステータス: {$duplicate->getStatusLabel()}）。重複していないか下の「重複申請チェック」欄で必ず確認してください。");
        }

        return $redirect;
    }

    public function adjust(Request $request, MonitorReport $report): RedirectResponse
    {
        $request->validate([
            'adjustment_amount' => 'required|integer|not_in:0',
            'adjustment_reason' => 'required|string|max:255',
        ]);

        $report->update([
            'adjustment_amount' => $request->adjustment_amount,
            'adjustment_reason' => $request->adjustment_reason,
        ]);

        return back()->with('success', '金額を修正しました。');
    }
}
