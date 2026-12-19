<?php

namespace App\Http\Controllers\Admin;

use App\Http\Controllers\Controller;
use App\Models\Application;
use App\Models\ApplicationStatusLog;
use App\Models\Campaign;
use App\Models\CampaignDailySlot;
use App\Models\LineMessageJob;
use App\Models\User;
use App\Services\LineMessagingService;
use Carbon\Carbon;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Illuminate\View\View;

class ApplicationController extends Controller
{
    // 目標継続率に達するために、今後の完了報告が全て継続OKだった場合にあと何件必要か
    // （新規完了報告が増えると分母も増えるため、単純な引き算では算出できない）
    private function neededOkCountForTargetRate(int $total, int $okCount, float $targetRatePercent): int
    {
        $targetRate = $targetRatePercent / 100;
        if ($targetRate >= 1) {
            return 0;
        }
        $needed = ($targetRate * $total - $okCount) / (1 - $targetRate);
        return max(0, (int) ceil($needed));
    }

    // アラート: 未達成目標継続率（実施完了以上のデータで計算）
    // 起算日は案件ごとに継続率計算対象を絞れるcontinuationRateCutoff()を使うため、
    // 集計はキャンペーンをまたいだ一括グループ集計ではなく1件ずつ問い合わせる
    private function continuationRateAlerts(): Collection
    {
        $contCampaigns = Campaign::whereNotNull('continuation_rate')->where('continuation_rate', '>', 0)->whereIn('status', ['published', 'paused'])->get();
        $contCompletedStatuses = ['completed', 'reported', 'approved', 'point_granted'];

        return $contCampaigns->map(function ($c) use ($contCompletedStatuses) {
            $stats = Application::where('campaign_id', $c->id)
                ->whereIn('status', $contCompletedStatuses)
                ->where('completed_at', '>=', $c->continuationRateCutoff())
                ->whereNull('course_id')
                ->selectRaw('COUNT(*) as total, COALESCE(SUM(continuation_response = "possible"), 0) as ok_count')
                ->first();
            return ['campaign' => $c, 'stats' => $stats];
        })->filter(function ($row) {
            $s = $row['stats'];
            return $s && $s->total > 0 && ($s->ok_count / $s->total * 100) < $row['campaign']->continuation_rate;
        })->map(function ($row) {
            $c = $row['campaign'];
            $s = $row['stats'];
            $needed = $this->neededOkCountForTargetRate($s->total, $s->ok_count, (float) $c->continuation_rate);
            return ['campaign' => $c, 'actual' => round($s->ok_count / $s->total * 100), 'target' => (int) $c->continuation_rate, 'needed' => $needed];
        })->values();
    }

    // 指定日の目標打診件数に対して実際の打診（案内）件数が未達成の案件一覧（当日/翌日どちらでも使う共通ロジック）
    private function buildUnderAlerts(string $date, array $activeStatuses): Collection
    {
        $slots = CampaignDailySlot::where('target_date', $date)
            ->where('planned_count', '>', 0)
            ->whereHas('campaign', fn($q) => $q->whereIn('status', ['published', 'paused']))
            ->with('campaign:id,title')
            ->get();

        $underAlerts = collect();
        foreach ($slots as $slot) {
            $booked = Application::where('campaign_id', $slot->campaign_id)
                ->whereIn('status', $activeStatuses)
                ->whereNotNull('invited_at')
                ->whereDate('invited_at', $date)
                ->count();
            if ($booked < $slot->planned_count) {
                $pendingCount = Application::where('campaign_id', $slot->campaign_id)->where('status', 'pending')->count();
                $underAlerts->push(['slot' => $slot, 'booked' => $booked, 'planned' => $slot->planned_count, 'pending' => $pendingCount]);
            }
        }
        return $underAlerts->sortBy('pending')->values();
    }

    public function index(Request $request): View
    {
        $campaignStatus = $request->input('status', 'published');

        $query = Application::with(['user', 'campaign.courses', 'course', 'lineMessageJobs'])
            ->whereHas('campaign', fn($q) => $q->where('status', $campaignStatus))
            ->latest('applied_at');

        if ($request->filled('campaign_id')) {
            $query->where('campaign_id', $request->campaign_id);
        }
        if ($request->filled('q')) {
            $query->whereHas('user', fn($q) =>
                $q->where('bimoni_user_id', 'like', '%'.$request->q.'%')
                  ->orWhere('line_display_name', 'like', '%'.$request->q.'%')
                  ->orWhere('name', 'like', '%'.$request->q.'%')
                  ->orWhere('name_kana', 'like', '%'.$request->q.'%')
            );
        }

        $applications = $query->paginate(30)->withQueryString();

        // 他案件状況・48h制限の計算
        $userIds = $applications->pluck('user_id')->unique();

        // 同ユーザーの全関連応募を取得（進行中 + 48h以内に終了した案件）
        // PR+IF案件は他案件状況に影響しないため除外
        $cutoff = now()->subHours(48);
        $allUserApps = Application::with('campaign:id,title,campaign_type,pr_media')
            ->whereIn('user_id', $userIds)
            ->where(function ($q) use ($cutoff) {
                $q->whereIn('status', ['line_contacted', 'scheduled', 'confirming'])
                  ->orWhere(function ($q2) use ($cutoff) {
                      $q2->whereIn('status', ['completed', 'reported', 'approved', 'point_granted'])
                         ->where(fn($q3) => $q3->where('invited_end_at', '>=', $cutoff)
                                               ->orWhere('invited_at', '>=', $cutoff));
                  });
            })
            ->whereHas('campaign', fn($q) => $q->where(
                fn($q2) => $q2->where('campaign_type', '!=', 'pr')->orWhere('pr_media', '!=', 'IF')
            ))
            ->get()
            ->groupBy('user_id');

        $makerCancelledUserIds = $this->getMakerCancelledUserIds($userIds);

        $applications->getCollection()->transform(function (Application $app) use ($allUserApps, $makerCancelledUserIds) {
            // 自分自身は除いた他案件
            $others = $allUserApps->get($app->user_id, collect())->filter(fn($o) => $o->id !== $app->id);
            $app->other_applications = $others;
            $app->unlock_at = $app->getUnlockAt($others);
            $app->is_locked = $app->isLocked($others);
            $app->user_has_maker_cancelled = $makerCancelledUserIds->contains($app->user_id);
            return $app;
        });

        $tabCounts = $this->getTabCounts();
        $campaigns = Campaign::orderBy('sort_order')->orderBy('id')->get();

        // アラート: 当日・翌日未達成打診
        $activeStatuses = ['line_contacted', 'scheduled', 'confirming', 'completed', 'reported', 'approved', 'point_granted'];
        $todayUnderAlerts    = $this->buildUnderAlerts(now()->toDateString(), $activeStatuses);
        $tomorrowUnderAlerts = $this->buildUnderAlerts(now()->addDay()->toDateString(), $activeStatuses);

        $continuationRateAlerts = $this->continuationRateAlerts();

        return view('admin.applications.index', compact(
            'applications', 'campaigns', 'campaignStatus', 'tabCounts',
            'todayUnderAlerts', 'tomorrowUnderAlerts', 'continuationRateAlerts'
        ));
    }

    public function campaignIndex(Campaign $campaign, Request $request): View
    {
        $campaign->load('courses');

        // 3段階の並び順（2026-10-14変更）: ①打診中/予約中/実施確認中（進行中で要対応）を最上位、
        // ②応募/選考中（未打診、抽選順で待機中）を中間、③完了系（実施完了以降・キャンセル）を最下位。
        // ①②の間は先着順（applied_at）ではなく、応募時点で確定したランダム値（lottery_order）で
        // 抽選的に並べる。完了系グループは従来通り案内日時（invited_at）の新しい順のまま
        $query = $campaign->applications()->with(['user', 'course', 'statusLogs.changedBy', 'lineMessageJobs'])
            ->orderByRaw("CASE
                WHEN status IN ('completed','reported','approved','point_granted','cancelled','maker_cancelled') THEN 2
                WHEN status IN ('line_contacted','scheduled','confirming') THEN 0
                ELSE 1
            END ASC")
            ->orderByRaw("CASE WHEN status IN ('completed','reported','approved','point_granted','cancelled','maker_cancelled') THEN invited_at END DESC")
            ->orderBy('lottery_order', 'asc');

        if ($request->filled('status')) {
            // 「実施完了」は他画面の実施完了サマリーと同じ定義（completed以降のステータスも含む）に揃える。
            // そうしないと承認済み・付与済みまで進んだ分がフィルターから漏れてしまう
            if ($request->status === 'completed') {
                $query->whereIn('status', ['completed', 'reported', 'approved', 'point_granted']);
            } else {
                $query->where('status', $request->status);
            }
        }
        if ($request->filled('q')) {
            $query->whereHas('user', fn($q) =>
                $q->where('name', 'like', '%'.$request->q.'%')
                  ->orWhere('name_kana', 'like', '%'.$request->q.'%')
            );
        }

        $applications = $query->paginate(50)->withQueryString();

        // 全ユーザーIDを収集して他案件情報を一括取得
        $userIds = $applications->pluck('user_id')->unique();
        $otherApplicationsMap = $this->getOtherApplicationsMap($userIds, $campaign->id);
        $makerCancelledUserIds = $this->getMakerCancelledUserIds($userIds);

        // 各応募に対して 48h 制限・他案件ステータスを付与
        $applications->getCollection()->transform(function (Application $app) use ($otherApplicationsMap, $makerCancelledUserIds) {
            $others = $otherApplicationsMap->get($app->user_id, collect());
            $app->other_applications = $others;
            $app->unlock_at = $app->getUnlockAt($others);
            $app->is_locked = $app->isLocked($others);
            $app->user_has_maker_cancelled = $makerCancelledUserIds->contains($app->user_id);
            return $app;
        });

        // ヘッダー集計
        $today    = Carbon::today();
        $tomorrow = Carbon::tomorrow();
        $dayAfter = Carbon::today()->addDays(2);

        $targetDates = [$today->toDateString(), $tomorrow->toDateString(), $dayAfter->toDateString()];

        $slots = CampaignDailySlot::where('campaign_id', $campaign->id)
            ->whereIn('target_date', $targetDates)
            ->get()
            ->keyBy(fn($s) => $s->target_date->toDateString());

        // 実際のステータス別件数を動的集計（PR打診はinvited_atがnullのためCOALESCEで対応）
        $appCounts = $campaign->applications()
            ->whereIn('status', ['line_contacted', 'scheduled', 'confirming', 'completed', 'reported', 'approved', 'point_granted'])
            ->where(function ($q) use ($targetDates) {
                $q->whereIn(DB::raw('DATE(invited_at)'), $targetDates)
                  ->orWhereIn(DB::raw('DATE(invited_end_at)'), $targetDates);
            })
            ->selectRaw('DATE(COALESCE(invited_at, invited_end_at)) as inv_date, status, COUNT(*) as cnt')
            ->groupBy(DB::raw('DATE(COALESCE(invited_at, invited_end_at))'), 'status')
            ->get()
            ->groupBy('inv_date');

        foreach ($targetDates as $dateStr) {
            $slot = $slots->get($dateStr);
            if (!$slot) continue;
            $dayCounts = $appCounts->get($dateStr, collect());
            $slot->invited_count   = $dayCounts->where('status', 'line_contacted')->sum('cnt');
            $slot->reserved_count  = $dayCounts->where('status', 'scheduled')->sum('cnt');
            $slot->completed_count = $dayCounts->filter(fn($r) => in_array($r->status, ['confirming', 'completed', 'reported', 'approved', 'point_granted']))->sum('cnt');
        }

        $completedApps = $campaign->applications()->whereIn('status', ['completed', 'reported', 'approved', 'point_granted'])->where('completed_at', '>=', $campaign->continuationRateCutoff())->with('user')->get();
        // 継続率指標はコース未指定（通常コース）の応募のみで集計する（コースの「継続」タイプは確率的な継続確認の対象ではないため）
        $normalCompletedApps = $completedApps->filter(fn($a) => $a->course_id === null);
        $summary = [
            'today'    => $slots->get($today->toDateString()),
            'tomorrow' => $slots->get($tomorrow->toDateString()),
            'day_after' => $slots->get($dayAfter->toDateString()),
            'completed_male'   => $completedApps->filter(fn($a) => $a->user?->gender === 'male')->count(),
            'completed_female' => $completedApps->filter(fn($a) => $a->user?->gender === 'female')->count(),
            'total_completed'  => $completedApps->count(),
            'target_male_ratio'   => $campaign->target_male_ratio,
            'target_female_ratio' => $campaign->target_female_ratio,
            'normal_completed_count' => $normalCompletedApps->count(),
            'continuation_ok_count' => $normalCompletedApps->where('continuation_response', 'possible')->count(),
            'total_applications' => $campaign->applications()->count(),
            'pending_count'       => $campaign->applications()->where('status', 'pending')->count(),
            'maker_cancelled_count' => $campaign->applications()->where('status', 'maker_cancelled')->count(),
            'purchase_error_count' => $campaign->applications()->where('purchase_error', true)->count(),
            'course_stats' => $campaign->course_settings_enabled
                ? collect([[
                    'name'   => $campaign->course_normal_name ?: '通常コース',
                    'target' => $campaign->course_normal_percentage,
                    'actual' => $completedApps->count() > 0
                        ? round($normalCompletedApps->count() / $completedApps->count() * 100)
                        : null,
                    'count'  => $normalCompletedApps->count(),
                ]])->merge($campaign->courses->map(function ($course) use ($completedApps) {
                    $courseCompleted = $completedApps->where('course_id', $course->id);
                    $courseOkCount = $courseCompleted->where('continuation_response', 'possible')->count();

                    return [
                        'name'   => $course->name,
                        'target' => $course->percentage,
                        'actual' => $completedApps->count() > 0
                            ? round($courseCompleted->count() / $completedApps->count() * 100)
                            : null,
                        'count'  => $courseCompleted->count(),
                        // 継続判定「有」のコースのみ、このコース内での継続率（目標vs実績）を追加表示する
                        'continuation_judgment_enabled' => $course->continuation_judgment_enabled,
                        'continuation_target' => $course->continuation_rate,
                        'continuation_actual' => $courseCompleted->count() > 0
                            ? round($courseOkCount / $courseCompleted->count() * 100)
                            : null,
                        'continuation_ok_count' => $courseOkCount,
                        'continuation_total_count' => $courseCompleted->count(),
                    ];
                }))
                : collect(),
        ];

        $allCampaigns   = Campaign::orderBy('sort_order')->orderBy('id')->get(['id', 'title', 'status']);
        $tabCounts      = $this->getTabCounts();
        $campaignStatus = $campaign->status;

        // アラート: 翌日未達成打診
        $tomorrowDate2  = now()->addDay()->toDateString();
        $activeStatuses2 = ['line_contacted', 'scheduled', 'confirming', 'completed', 'reported', 'approved', 'point_granted'];
        $tomorrowSlots2 = CampaignDailySlot::where('target_date', $tomorrowDate2)
            ->where('planned_count', '>', 0)
            ->whereHas('campaign', fn($q) => $q->whereIn('status', ['published', 'paused']))
            ->with('campaign:id,title')
            ->get();
        $tomorrowUnderAlerts = collect();
        foreach ($tomorrowSlots2 as $slot) {
            $booked = Application::where('campaign_id', $slot->campaign_id)
                ->whereIn('status', $activeStatuses2)
                ->whereNotNull('invited_at')
                ->whereDate('invited_at', $tomorrowDate2)
                ->count();
            if ($booked < $slot->planned_count) {
                $pendingCount = Application::where('campaign_id', $slot->campaign_id)->where('status', 'pending')->count();
                $tomorrowUnderAlerts->push(['slot' => $slot, 'booked' => $booked, 'planned' => $slot->planned_count, 'pending' => $pendingCount]);
            }
        }
        $tomorrowUnderAlerts = $tomorrowUnderAlerts->sortBy('pending')->values();

        $continuationRateAlerts = $this->continuationRateAlerts();

        return view('admin.applications.campaign_index', compact(
            'campaign', 'applications', 'summary', 'allCampaigns', 'tabCounts', 'campaignStatus',
            'tomorrowUnderAlerts', 'continuationRateAlerts'
        ));
    }

    public function show(Application $application): View
    {
        $application->load(['user', 'campaign.courses', 'course', 'schedules.proposedBy', 'statusLogs.changedBy']);

        $others = $this->getOtherApplicationsMap(
            collect([$application->user_id]),
            $application->campaign_id
        )->get($application->user_id, collect());

        $application->other_applications = $others;
        $application->unlock_at = $application->getUnlockAt($others);
        $application->is_locked = $application->isLocked($others);

        return view('admin.applications.show', compact('application'));
    }

    public function updateStatus(Request $request, Application $application): RedirectResponse
    {
        $request->validate([
            'status'         => 'required|in:pending,line_contacted,scheduled,confirming,completed,reported,approved,point_granted,cancelled,maker_cancelled',
            'memo'           => 'nullable|string|max:500',
            'invited_at'     => 'nullable|date',
            'invited_end_at' => 'nullable|date',
            'course_id'      => 'nullable|exists:campaign_courses,id',
            'reserve_9am'    => 'nullable|boolean',
        ]);

        // コース選択欄がある画面から送られた場合はステータスに関わらず保存する
        if ($request->has('course_id')) {
            $application->update(['course_id' => $request->course_id ?: null]);
        }

        // 応募中に戻す場合は案内日時をクリアし、残っている打診・案内・リマインドジョブもキャンセル
        // スタッフが意図的にやり直し判断をした操作なので、自動キャンセル用の未回答カウントも0に戻す
        if ($request->status === 'pending') {
            $application->update([
                'invited_at'                => null,
                'invited_end_at'            => null,
                'unanswered_proposal_count' => 0,
            ]);

            LineMessageJob::where('application_id', $application->id)
                ->whereIn('send_type', ['proposal', 'monitor_guide', 'reminder'])
                ->where('status', 'pending')
                ->update(['status' => 'canceled']);
        }

        // 打診中への変更処理
        if ($request->status === 'line_contacted') {
            $application->loadMissing('campaign');
            $isPrIf = $application->isPrIfCampaign();

            // 古い打診案内・モニター案内・リマインドジョブをキャンセル（未送信のまま残ると新しい打診と二重で届く）
            LineMessageJob::where('application_id', $application->id)
                ->whereIn('send_type', ['proposal', 'monitor_guide', 'reminder'])
                ->where('status', 'pending')
                ->update(['status' => 'canceled']);

            // 前回の打診回答を持ち越さない（残っていると再打診中なのに旧回答が表示され続ける）
            $application->update([
                'proposal_answered_at' => null,
                'proposal_answer'      => null,
            ]);

            if (!$isPrIf) {
                // 通常案件：ロック・48h制限チェック
                $others = $this->getOtherApplicationsMap(
                    collect([$application->user_id]),
                    $application->campaign_id
                )->get($application->user_id, collect());

                if ($application->isLocked($others)) {
                    return back()->with('error', 'このユーザーは現在打診不可の状態です（他案件対応中）。');
                }

                if ($request->filled('invited_at')) {
                    $earliest = $application->getEarliestNextInviteAt($others);
                    if ($earliest && Carbon::parse($request->invited_at)->lt($earliest)) {
                        return back()->with('error', $earliest->format('m/d H:i') . '〜打診可能です。');
                    }

                    $slotError = $this->validateSlotCapacity($application, $request->invited_at);
                    if ($slotError) {
                        return back()->with('error', $slotError);
                    }
                }
            }

            // 案内日時を保存（未指定の場合は古いinvited_atをクリア→旧日時残存で即期限切れになるバグ防止）
            if ($request->filled('invited_at')) {
                $application->update([
                    'invited_at'     => $request->invited_at,
                    'invited_end_at' => $request->invited_end_at,
                ]);
            } elseif ($isPrIf && $request->filled('invited_end_at')) {
                // PR打診：締め切り日時のみ設定（invited_atはユーザー確認後にセット）
                $application->update(['invited_at' => null, 'invited_end_at' => $request->invited_end_at]);
            } else {
                // invited_at 未指定：古い値が残っていると打診リンクが即期限切れになるためクリア
                $application->update(['invited_at' => null, 'invited_end_at' => null]);
            }

            // 打診トークンを生成（再打診時は新しいトークンで上書き→旧リンクを無効化）
            $application->update(['proposal_token' => Str::random(64)]);
            $application->refresh();

            // 打診 LINE ジョブ作成
            $proposalUrl = route('proposals.confirm', $application->proposal_token);

            if ($isPrIf && !$application->invited_at && $application->invited_end_at) {
                // PR打診メッセージ。締切が翌日以降の場合、深夜帯（0:00〜9:00）は実施できる時間ではないため
                // 本日分（今から24:00まで）だけ案内する。翌日分は打診ページの「{締切日}9:00〜締切時刻なら
                // 実施できます」ボタン（ProposalController::prNextDaySlotAvailable()）で別途案内する
                $deadlineLabel = $application->invited_end_at->isSameDay(now())
                    ? $application->invited_end_at->format('H:i')
                    : '24:00';
                $proposalMsg = "【PRモニター当選のご案内】\n"
                    . $application->campaign->title . "\n\n"
                    . "実施期限: 今から{$deadlineLabel}まで\n\n"
                    . "期限内に実施可能な方は下記URLから今すぐご回答ください。\n"
                    . $proposalUrl . "\n\n"
                    . "※期限までに回答がない場合、自動キャンセルとなります。";
            } elseif ($isPrIf && $application->invited_at) {
                // PR打診メッセージ（パターン2：9:00〜設定した締切時刻。スタッフが最初からこのパターンで送った場合。
                // invited_atが入っているので表示は通常打診と同じ日付+時間帯形式だが、文言・自動キャンセル挙動
                // （再抽選なし即キャンセル）はPR仕様のまま。Application::expireProposalIfNeeded()参照）
                $invitedLabel = $application->invitedLabel('m月d日') ?? '（日時未設定）';
                $proposalMsg = "【PRモニター当選のご案内】\n"
                    . $application->campaign->title . "\n\n"
                    . "実施期限: {$invitedLabel}\n\n"
                    . "期限内に実施可能な方は下記URLから今すぐご回答ください。\n"
                    . $proposalUrl . "\n\n"
                    . "※期限までに回答がない場合、自動キャンセルとなります。";
            } else {
                // 通常打診メッセージ（1回目の無回答期限切れは再抽選でpendingに戻るだけ、
                // 2回連続で無回答の場合のみcancelled。Application::expireProposalIfNeeded()参照）
                $invitedLabel = $application->invitedLabel('m月d日') ?? '（日時未設定）';

                $proposalMsg = "【モニター当選のご案内】\n"
                    . $application->campaign->title . "\n\n"
                    . "実施案内日時：{$invitedLabel}\n\n"
                    . "以下のURLよりご回答をお願いします。\n"
                    . $proposalUrl . "\n\n"
                    . "上記の時間が難しい場合は、「別日程調整」よりご都合の良い時間をご予約ください。\n\n"
                    . "※実施案内日時終了までに回答がない場合、再度抽選となり、当選後に改めてご案内いたします。\n"
                    . "※2回連続で回答がない場合は、自動キャンセルとなり、再度応募していただく必要があります。";
            }

            // 「9:00に打診送信する」チェック時は、当日9時（すでに過ぎていれば翌日9時）まで送信を予約する
            $proposalSendAt = now();
            if ($request->boolean('reserve_9am')) {
                $today9am = now()->copy()->setTime(9, 0, 0);
                $proposalSendAt = now()->lt($today9am) ? $today9am : $today9am->addDay();
            }

            LineMessageJob::create([
                'application_id' => $application->id,
                'user_id'        => $application->user_id,
                'campaign_id'    => $application->campaign_id,
                'line_user_id'   => $application->user?->line_user_id,
                'send_type'      => 'proposal',
                'message_body'   => $proposalMsg,
                'send_at'        => $proposalSendAt,
                'status'         => 'pending',
            ]);
        }

        // 予約中に管理者側から直接移行する場合も案内日時を保存
        if ($request->status === 'scheduled' && $request->filled('invited_at')) {
            $application->update([
                'invited_at'     => $request->invited_at,
                'invited_end_at' => $request->invited_end_at,
            ]);
        }

        // 手動キャンセル時、予約中の案内・リマインドLINEが後から送られてしまわないよう未送信ジョブを止める
        // （Mキャンセルも応募管理内の扱いはキャンセルと同じ）
        if (in_array($request->status, ['cancelled', 'maker_cancelled'])) {
            LineMessageJob::where('application_id', $application->id)
                ->where('status', 'pending')
                ->update(['status' => 'canceled']);
        }

        $adminId = auth('web')->id();
        $application->changeStatus($request->status, $adminId, $request->memo);

        return back()->with('success', 'ステータスを更新しました。');
    }

    public function updateNotes(Request $request, Application $application): RedirectResponse
    {
        $request->validate(['notes' => 'nullable|string']);
        $application->update(['notes' => $request->notes]);
        return back()->with('success', 'メモを保存しました。');
    }

    public function updateInviteSchedule(Request $request, Application $application): RedirectResponse
    {
        $request->validate([
            'invited_at'              => 'nullable|date',
            'invited_end_at'          => 'nullable|date',
            'continuation_invite_date' => 'nullable|date',
        ]);

        $application->update($request->only(['invited_at', 'invited_end_at', 'continuation_invite_date']));
        return back()->with('success', '案内日時を保存しました。');
    }

    public function updateContinuation(Request $request, Application $application): RedirectResponse
    {
        $request->validate([
            'continuation_wish'     => 'nullable|in:希望,不可',
            'continuation_response' => 'nullable|in:possible,not_possible',
        ]);

        $response = $request->continuation_response ?: null;

        $application->update([
            'continuation_wish'         => $request->continuation_wish ?: null,
            'continuation_response'     => $response,
            'continuation_responded_at' => $response ? now() : null,
        ]);

        return back()->with('success', '継続情報を更新しました。');
    }

    public function updateCourse(Request $request, Application $application): RedirectResponse
    {
        $request->validate([
            'course_id' => 'nullable|exists:campaign_courses,id',
        ]);

        $application->update(['course_id' => $request->course_id ?: null]);

        return back()->with('success', 'コースを更新しました。');
    }

    public function updatePurchaseError(Request $request, Application $application): RedirectResponse
    {
        $request->validate([
            'purchase_error' => 'required|boolean',
        ]);

        $application->update(['purchase_error' => $request->boolean('purchase_error')]);

        return back()->with('success', $request->boolean('purchase_error') ? '購入エラーフラグをONにしました。' : '購入エラーフラグをOFFにしました。');
    }

    public function sendContinuationRequest(Application $application, LineMessagingService $lineService): RedirectResponse
    {
        $application->loadMissing('campaign');

        // 再送時も新しいトークンで上書き → 旧リンクを無効化
        $application->update([
            'continuation_token'        => Str::random(64),
            'continuation_response'     => null,
            'continuation_responded_at' => null,
            'continuation_sent_at'      => now(),
        ]);
        $application->refresh();

        $campaign   = $application->campaign;
        $confirmUrl = route('continuation.confirm', $application->continuation_token);

        $msg = "【継続購入のご案内】\n"
            . $campaign->title . "\n\n"
            . "継続購入についてのご希望をお聞かせください。\n\n"
            . "以下のURLよりご回答をお願いします。\n"
            . $confirmUrl . "\n\n"
            . "こちらの回答は受信から24時間で自動的に【継続NG】になりますので、継続希望の場合は時間内に回答をお願いいたします。";

        $lineService->sendPush($application->user_id, $msg, 'continuation_request', $application->id);

        return back()->with('success', '継続依頼LINEを送信しました。');
    }

    // 打診予約一覧
    public function proposalReservationIndex(Request $request): View
    {
        $query = Application::with(['user', 'campaign:id,title,campaign_type,pr_media', 'lineMessageJobs'])
            ->whereIn('status', ['line_contacted', 'scheduled', 'confirming'])
            ->orderBy('invited_at');

        if ($request->filled('campaign_id')) {
            $query->where('campaign_id', $request->campaign_id);
        }
        if ($request->filled('q')) {
            $query->whereHas('user', fn($q) =>
                $q->where('bimoni_user_id', 'like', '%'.$request->q.'%')
                  ->orWhere('line_display_name', 'like', '%'.$request->q.'%')
                  ->orWhere('name', 'like', '%'.$request->q.'%')
                  ->orWhere('name_kana', 'like', '%'.$request->q.'%')
            );
        }

        $applications = $query->paginate(50)->withQueryString();

        // 他案件状況・ロック情報を付与
        $userIds = $applications->getCollection()->pluck('user_id')->filter()->unique();
        $campaignId = $request->filled('campaign_id') ? (int)$request->campaign_id : null;
        $otherApplicationsMap = $userIds->isNotEmpty()
            ? $this->getOtherApplicationsMap($userIds, $campaignId ?? 0)
            : collect();

        $applications->getCollection()->transform(function (Application $app) use ($otherApplicationsMap) {
            $others = $otherApplicationsMap->get($app->user_id, collect());
            $app->other_applications = $others;
            $app->unlock_at  = $app->getUnlockAt($others);
            $app->is_locked  = $app->isLocked($others);
            return $app;
        });

        $dismissed = session('dismissed_alerts', []);

        // アラート1: 同案件・同時刻ダブルブッキング（今後のみ）
        $duplicateAlerts = Application::whereIn('status', ['line_contacted', 'scheduled', 'confirming'])
            ->whereNotNull('invited_at')
            ->where('invited_at', '>=', now())
            ->select('campaign_id', 'invited_at', \Illuminate\Support\Facades\DB::raw('COUNT(*) as cnt'))
            ->groupBy('campaign_id', 'invited_at')
            ->having('cnt', '>', 1)
            ->with('campaign:id,title')
            ->get()
            ->filter(fn($d) => !($dismissed['dup_' . $d->campaign_id . '_' . \Carbon\Carbon::parse($d->invited_at)->timestamp] ?? false));

        // アラート2: 同案件・日次目標件数オーバー（active予約のみカウント）
        $overCapacityAlerts = collect();
        $activeStatuses = ['line_contacted', 'scheduled', 'confirming'];
        $dailySlots = CampaignDailySlot::where('target_date', '>=', now()->toDateString())
            ->where('target_date', '<=', now()->addDays(7)->toDateString())
            ->where('planned_count', '>', 0)
            ->get();

        foreach ($dailySlots as $slot) {
            $overKey = 'over_' . $slot->campaign_id . '_' . $slot->target_date->toDateString();
            if ($dismissed[$overKey] ?? false) continue;
            $bookedCount = Application::where('campaign_id', $slot->campaign_id)
                ->whereIn('status', $activeStatuses)
                ->whereNotNull('invited_at')
                ->whereDate('invited_at', $slot->target_date)
                ->count();
            if ($bookedCount > $slot->planned_count) {
                $overCapacityAlerts->push([
                    'slot'        => $slot,
                    'booked'      => $bookedCount,
                    'planned'     => $slot->planned_count,
                    'dismiss_key' => $overKey,
                ]);
            }
        }

        $campaigns = Campaign::orderBy('title')->get(['id', 'title']);

        return view('admin.proposal_reservations.index', compact(
            'applications', 'campaigns', 'duplicateAlerts', 'overCapacityAlerts'
        ));
    }

    // メーカーキャンセル履歴（status=maker_cancelledの応募一覧。状況確認と同じ検索UIを使う）
    public function makerCancellationIndex(Request $request): View
    {
        $query = Application::with(['user', 'campaign:id,title'])
            ->where('status', 'maker_cancelled')
            ->orderByDesc('invited_at');

        if ($request->filled('campaign_id')) {
            $query->where('campaign_id', $request->campaign_id);
        }
        if ($request->filled('q')) {
            $query->whereHas('user', fn($q) =>
                $q->where('bimoni_user_id', 'like', '%'.$request->q.'%')
                  ->orWhere('line_display_name', 'like', '%'.$request->q.'%')
                  ->orWhere('name', 'like', '%'.$request->q.'%')
                  ->orWhere('name_kana', 'like', '%'.$request->q.'%')
            );
        }

        $applications = $query->paginate(50)->withQueryString();
        $campaigns = Campaign::orderBy('title')->get(['id', 'title']);

        return view('admin.maker_cancellations.index', compact('applications', 'campaigns'));
    }

    // 再打診送信
    public function sendReProposal(Request $request, Application $application): RedirectResponse
    {
        $request->validate([
            'invited_at'     => 'nullable|date',
            'invited_end_at' => 'nullable|date',
            'memo'           => 'nullable|string|max:500',
        ]);

        if (!in_array($application->status, ['line_contacted', 'scheduled'])) {
            return back()->with('error', '打診中または予約中の応募のみ再打診できます。');
        }

        $application->loadMissing(['campaign', 'user']);

        // 古い打診案内・モニター案内・リマインドジョブをキャンセル（未送信のまま残ると新しい打診と二重で届く）
        LineMessageJob::where('application_id', $application->id)
            ->whereIn('send_type', ['proposal', 'monitor_guide', 'reminder'])
            ->where('status', 'pending')
            ->update(['status' => 'canceled']);

        $prevStatus = $application->status;

        // 案内日時・ステータスリセット
        $updateData = [
            'status'               => 'line_contacted',
            'reserved_at'          => null,
            'proposal_answered_at' => null,
            'proposal_answer'      => null,
            'invited_at'           => $request->invited_at,
            'invited_end_at'       => $request->invited_end_at,
            'is_re_proposal'       => true,
        ];

        // PR打診（invited_atなし、invited_end_atのみ）
        $isPrIf = $application->isPrIfCampaign();
        if ($isPrIf && !$request->filled('invited_at') && $request->filled('invited_end_at')) {
            $updateData['invited_at'] = null;
        }

        $application->update($updateData);

        if (!$application->proposal_token) {
            $application->update(['proposal_token' => Str::random(64)]);
        }
        $application->refresh();

        ApplicationStatusLog::create([
            'application_id' => $application->id,
            'from_status'    => $prevStatus,
            'to_status'      => 'line_contacted',
            'changed_by'     => auth('web')->id(),
            'memo'           => '再打診送信' . ($request->memo ? '：' . $request->memo : ''),
        ]);

        // 再打診LINEメッセージ
        $proposalUrl = route('proposals.confirm', $application->proposal_token);

        if ($isPrIf && !$application->invited_at && $application->invited_end_at) {
            $dayNames      = ['日', '月', '火', '水', '木', '金', '土'];
            $deadlineLabel = $application->invited_end_at->format('m月d日(')
                . $dayNames[$application->invited_end_at->dayOfWeek]
                . $application->invited_end_at->format(') H:i');
            $invitedLabel  = '今から' . $deadlineLabel . 'まで';
        } else {
            $invitedLabel = $application->invitedLabel('m月d日') ?? '（日時未設定）';
        }

        $proposalMsg = "【再打診のご案内】\n"
            . $application->campaign->title . "\n\n"
            . "申し訳ございませんが、ご指定の時間にご案内が出来なくなりました。\n"
            . "再度日程調整をお願いいたします。\n\n"
            . "新しい案内日時: {$invitedLabel}\n\n"
            . "以下のURLよりご回答をお願いします。\n"
            . $proposalUrl;

        LineMessageJob::create([
            'application_id' => $application->id,
            'user_id'        => $application->user_id,
            'campaign_id'    => $application->campaign_id,
            'line_user_id'   => $application->user?->line_user_id,
            'send_type'      => 'proposal',
            'message_body'   => $proposalMsg,
            'send_at'        => now(),
            'status'         => 'pending',
        ]);

        return back()->with('success', '再打診を送信しました。');
    }

    // 手動打診の日時が「同一案件・同一日時の重複」「日別目標打診数」を超えていないか確認（PR打診は対象外）
    private function validateSlotCapacity(Application $application, string $invitedAt): ?string
    {
        $invitedAtCarbon = Carbon::parse($invitedAt);
        $date = $invitedAtCarbon->toDateString();
        $activeStatuses = ['line_contacted', 'scheduled', 'confirming', 'completed', 'reported', 'approved', 'point_granted'];

        $exactSlotTaken = Application::where('campaign_id', $application->campaign_id)
            ->where('id', '!=', $application->id)
            ->whereIn('status', $activeStatuses)
            ->where('invited_at', $invitedAtCarbon)
            ->exists();
        if ($exactSlotTaken) {
            return 'この日時はすでに他の応募で埋まっています。';
        }

        $dailySlot = CampaignDailySlot::where('campaign_id', $application->campaign_id)
            ->where('target_date', $date)
            ->first();
        if ($dailySlot && $dailySlot->planned_count !== null) {
            $dailyBooked = Application::where('campaign_id', $application->campaign_id)
                ->where('id', '!=', $application->id)
                ->whereIn('status', $activeStatuses)
                ->whereDate('invited_at', $date)
                ->count();
            if ($dailyBooked >= $dailySlot->planned_count) {
                return 'この日はすでに目標打診数に達しています。';
            }
        }

        return null;
    }

    private function getTabCounts(): \Illuminate\Support\Collection
    {
        return collect([
            'published'        => Application::whereHas('campaign', fn($q) => $q->where('status', 'published'))->count(),
            'paused'           => Application::whereHas('campaign', fn($q) => $q->where('status', 'paused'))->count(),
            'proposal_stopped' => Application::whereHas('campaign', fn($q) => $q->where('status', 'proposal_stopped'))->count(),
            'closed'           => Application::whereHas('campaign', fn($q) => $q->where('status', 'closed'))->count(),
            'draft'            => Application::whereHas('campaign', fn($q) => $q->where('status', 'draft'))->count(),
        ]);
    }

    // ユーザーIDリストに対して、指定案件以外の関連応募を一括取得
    // PR+IF案件は他案件状況・次回案内可能の対象外のため除外
    private function getOtherApplicationsMap(Collection $userIds, int $currentCampaignId): Collection
    {
        $cutoff = now()->subHours(48);

        return Application::with('campaign:id,title,campaign_type,pr_media')
            ->whereIn('user_id', $userIds)
            ->where('campaign_id', '!=', $currentCampaignId)
            ->where(function ($q) use ($cutoff) {
                $q->whereIn('status', ['line_contacted', 'scheduled', 'confirming'])
                  ->orWhere(function ($q2) use ($cutoff) {
                      $q2->whereIn('status', ['completed', 'reported', 'approved', 'point_granted'])
                         ->where(fn($q3) => $q3->where('invited_end_at', '>=', $cutoff)
                                               ->orWhere('invited_at', '>=', $cutoff));
                  });
            })
            ->whereHas('campaign', fn($q) => $q->where(
                fn($q2) => $q2->where('campaign_type', '!=', 'pr')->orWhere('pr_media', '!=', 'IF')
            ))
            ->get()
            ->groupBy('user_id');
    }

    // ユーザーIDリストのうち、Mキャンセル（メーカー都合のキャンセル）履歴があるユーザーIDの集合
    // 応募管理一覧で名前・フリガナを赤字にする判定に使う
    private function getMakerCancelledUserIds(Collection $userIds): Collection
    {
        return Application::where('status', 'maker_cancelled')
            ->whereIn('user_id', $userIds)
            ->pluck('user_id')
            ->unique();
    }
}
