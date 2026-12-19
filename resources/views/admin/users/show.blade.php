@extends('layouts.admin')

@section('title', 'ユーザー詳細')

@section('content')
<div class="flex items-center gap-3 mb-6">
    <a href="{{ route('admin.users.index') }}"
       class="bg-pink-500 text-white px-3 py-1.5 rounded hover:bg-pink-600 text-sm">← ユーザー一覧</a>
    <h1 class="text-2xl font-bold text-gray-800 dark:text-gray-100">ユーザー詳細</h1>
</div>

<div class="grid grid-cols-1 lg:grid-cols-3 gap-4 mb-6">
    {{-- プロフィール --}}
    <div class="bg-white dark:bg-gray-800 rounded-lg shadow p-5">
        <h2 class="font-bold text-gray-700 dark:text-gray-200 mb-3">プロフィール</h2>
        <dl class="text-sm space-y-1.5">
            <div class="flex gap-2">
                <dt class="text-gray-700 dark:text-gray-400 w-28 shrink-0">ユーザーID</dt>
                <dd class="font-mono text-gray-800 dark:text-gray-200">{{ $user->bimoni_user_id ?? '-' }}</dd>
            </div>
            <div class="flex gap-2">
                <dt class="text-gray-700 dark:text-gray-400 w-28 shrink-0">登録コード</dt>
                <dd class="font-mono text-gray-800 dark:text-gray-200">
                    @if($user->referred_by_code)
                        {{ $user->referred_by_code }}
                    @elseif($user->referrer)
                        招待:{{ $user->referrer->bimoni_user_id }}（{{ $user->referrer->name }}）
                    @else
                        -
                    @endif
                </dd>
            </div>
            <div class="flex gap-2">
                <dt class="text-gray-700 dark:text-gray-400 w-28 shrink-0">氏名</dt>
                <dd class="font-medium text-gray-800 dark:text-gray-200">{{ $user->name ?? '-' }}</dd>
            </div>
            <div class="flex gap-2">
                <dt class="text-gray-700 dark:text-gray-400 w-28 shrink-0">フリガナ</dt>
                <dd class="text-gray-800 dark:text-gray-200">{{ $user->name_kana ?? '-' }}</dd>
            </div>
            <div class="flex gap-2">
                <dt class="text-gray-700 dark:text-gray-400 w-28 shrink-0">性別</dt>
                <dd class="text-gray-800 dark:text-gray-200">
                    {{ match($user->gender ?? '') { 'male' => '男性', 'female' => '女性', 'other' => 'その他', default => '-' } }}
                </dd>
            </div>
            <div class="flex gap-2">
                <dt class="text-gray-700 dark:text-gray-400 w-28 shrink-0">生年月日</dt>
                <dd class="text-gray-800 dark:text-gray-200">{{ $user->birthdate?->format('Y/m/d') ?? '-' }}</dd>
            </div>
            <div class="flex gap-2">
                <dt class="text-gray-700 dark:text-gray-400 w-28 shrink-0">登録日</dt>
                <dd class="text-gray-800 dark:text-gray-200">{{ $user->profile_completed_at?->format('Y/m/d') ?? '-' }}</dd>
            </div>
        </dl>
    </div>

    {{-- 銀行口座（内部） --}}
    <div class="bg-white dark:bg-gray-800 rounded-lg shadow p-5">
        <h2 class="font-bold text-gray-700 dark:text-gray-200 mb-3">銀行口座情報</h2>
        <dl class="text-sm space-y-1.5">
            <div class="flex gap-2">
                <dt class="text-gray-700 dark:text-gray-400 w-28 shrink-0">銀行名</dt>
                <dd class="text-gray-800 dark:text-gray-200">{{ $user->bank_name ?? '-' }}</dd>
            </div>
            <div class="flex gap-2">
                <dt class="text-gray-700 dark:text-gray-400 w-28 shrink-0">銀行コード</dt>
                <dd class="font-mono text-gray-800 dark:text-gray-200">{{ $user->bank_code ?? '-' }}</dd>
            </div>
            <div class="flex gap-2">
                <dt class="text-gray-700 dark:text-gray-400 w-28 shrink-0">支店名</dt>
                <dd class="text-gray-800 dark:text-gray-200">{{ $user->bank_branch_name ?? '-' }}</dd>
            </div>
            <div class="flex gap-2">
                <dt class="text-gray-700 dark:text-gray-400 w-28 shrink-0">支店コード</dt>
                <dd class="font-mono text-gray-800 dark:text-gray-200">{{ $user->bank_branch_code ?? '-' }}</dd>
            </div>
            <div class="flex gap-2">
                <dt class="text-gray-700 dark:text-gray-400 w-28 shrink-0">口座種別</dt>
                <dd class="text-gray-800 dark:text-gray-200">{{ $user->bank_account_type ?? '-' }}</dd>
            </div>
            <div class="flex gap-2">
                <dt class="text-gray-700 dark:text-gray-400 w-28 shrink-0">口座番号</dt>
                <dd class="font-mono text-gray-800 dark:text-gray-200">{{ $user->bank_account_number ?? '-' }}</dd>
            </div>
            <div class="flex gap-2">
                <dt class="text-gray-700 dark:text-gray-400 w-28 shrink-0">口座名義</dt>
                <dd class="text-gray-800 dark:text-gray-200">{{ $user->bank_account_name ?? '-' }}</dd>
            </div>
        </dl>
    </div>

    {{-- 統計 --}}
    <div class="bg-white dark:bg-gray-800 rounded-lg shadow p-5">
        <h2 class="font-bold text-gray-700 dark:text-gray-200 mb-3">実績サマリー</h2>
        @php
            $approvedReports = $reports->where('status', 'approved');
            $calcReportTotal = fn ($r) => $r->totalPayout();
            $pendingPay = $approvedReports->where('payment_status', 'pending')->sum($calcReportTotal);
            $paidTotal  = $approvedReports->where('payment_status', 'paid')->sum($calcReportTotal);
        @endphp
        <dl class="text-sm space-y-2">
            <div class="flex justify-between">
                <dt class="text-gray-700 dark:text-gray-400">総応募数</dt>
                <dd class="font-medium text-gray-800 dark:text-gray-200">{{ $applications->count() }} 件</dd>
            </div>
            <div class="flex justify-between">
                <dt class="text-gray-700 dark:text-gray-400">モニター実施数</dt>
                <dd class="font-medium text-gray-800 dark:text-gray-200">{{ $approvedReports->count() }} 件</dd>
            </div>
            <div class="flex justify-between">
                <dt class="text-gray-700 dark:text-gray-400">支払待ち合計</dt>
                <dd class="font-medium text-yellow-600 dark:text-yellow-400">¥{{ number_format($pendingPay) }}</dd>
            </div>
            <div class="flex justify-between">
                <dt class="text-gray-700 dark:text-gray-400">累計支払い金額</dt>
                <dd class="font-medium text-green-600 dark:text-green-400">¥{{ number_format($paidTotal) }}</dd>
            </div>
            <div class="flex justify-between">
                <dt class="text-gray-700 dark:text-gray-400">ユーザー招待数</dt>
                <dd class="font-medium text-gray-800 dark:text-gray-200">{{ $referralCount }} 名</dd>
            </div>
            <div class="flex justify-between">
                <dt class="text-gray-700 dark:text-gray-400">初回実施数</dt>
                <dd class="font-medium text-gray-800 dark:text-gray-200">{{ $referralRewards->count() }} 件</dd>
            </div>
            <div class="flex justify-between">
                <dt class="text-gray-700 dark:text-gray-400">メーカーキャンセル数</dt>
                <dd class="font-medium text-red-600 dark:text-red-400">{{ $applications->where('status', 'maker_cancelled')->count() }} 件</dd>
            </div>
            <div class="flex justify-between">
                <dt class="text-gray-700 dark:text-gray-400">購入エラー数</dt>
                <dd class="font-medium text-red-600 dark:text-red-400">{{ $applications->where('purchase_error', true)->count() }} 件</dd>
            </div>
        </dl>
    </div>
</div>

{{-- 応募履歴 --}}
<details class="bg-white dark:bg-gray-800 rounded-lg shadow overflow-hidden mb-6">
    <summary class="px-5 py-3 border-b dark:border-gray-700 font-bold text-gray-700 dark:text-gray-200 cursor-pointer select-none">
        応募履歴（{{ $applications->count() }}件）
    </summary>
    <table class="w-full text-sm">
        <thead class="bg-gray-50 dark:bg-gray-700 text-gray-800 dark:text-gray-300">
            <tr>
                <th class="px-4 py-3 text-left">応募日時</th>
                <th class="px-4 py-3 text-left">案件名</th>
                <th class="px-4 py-3 text-left">ステータス</th>
                <th class="px-4 py-3 text-left">案内日時</th>
                <th class="px-4 py-3 text-center">継続</th>
                <th class="px-4 py-3 text-left">詳細</th>
            </tr>
        </thead>
        <tbody class="divide-y dark:divide-gray-700">
            @forelse($applications as $app)
            <tr class="even:bg-gray-50 hover:bg-gray-100 dark:hover:bg-gray-750">
                <td class="px-4 py-3 text-xs text-gray-700 dark:text-gray-400 whitespace-nowrap">{{ $app->applied_at->format('Y/m/d H:i') }}</td>
                <td class="px-4 py-3 text-gray-800 dark:text-gray-200">{{ $app->campaign?->title ?? '-' }}</td>
                <td class="px-4 py-3">
                    <span class="text-xs px-2 py-0.5 rounded {{ $app->getStatusColor() }}">
                        {{ $app->getStatusLabel() }}
                    </span>
                </td>
                <td class="px-4 py-3 text-xs text-gray-700 dark:text-gray-400 whitespace-nowrap">
                    {{ $app->invited_at?->format('Y/m/d H:i') ?? '-' }}
                </td>
                <td class="px-4 py-3 text-center whitespace-nowrap">
                    @if($app->continuation_responded_at && $app->continuation_response === 'possible')
                        <span class="text-xs bg-teal-500 text-white px-1.5 py-0.5 rounded-full">OK</span>
                    @elseif($app->continuation_responded_at && $app->continuation_response === 'not_possible')
                        <span class="text-xs bg-red-500 text-white px-1.5 py-0.5 rounded-full">NG</span>
                    @elseif($app->continuation_sent_at)
                        <span class="text-xs bg-yellow-400 text-white px-1.5 py-0.5 rounded-full">確認中</span>
                    @elseif($app->continuation_wish === '希望')
                        <span class="text-xs bg-green-100 text-green-700 px-1.5 py-0.5 rounded-full">希望</span>
                    @elseif($app->continuation_wish === '不可')
                        <span class="text-xs bg-gray-100 text-gray-500 px-1.5 py-0.5 rounded-full">不可</span>
                    @else
                        <span class="text-xs text-gray-400">-</span>
                    @endif
                </td>
                <td class="px-4 py-3">
                    <a href="{{ route('admin.applications.show', $app) }}" class="inline-block text-xs bg-pink-500 text-white px-2.5 py-1 rounded hover:bg-pink-600">詳細</a>
                </td>
            </tr>
            @empty
            <tr>
                <td colspan="6" class="px-4 py-8 text-center text-gray-700 dark:text-gray-500">応募履歴がありません</td>
            </tr>
            @endforelse
        </tbody>
    </table>
</details>

{{-- モニター報告履歴 --}}
<details class="bg-white dark:bg-gray-800 rounded-lg shadow overflow-hidden mb-6">
    <summary class="px-5 py-3 border-b dark:border-gray-700 font-bold text-gray-700 dark:text-gray-200 cursor-pointer select-none">
        モニター報告履歴（{{ $reports->count() }}件）
    </summary>
    <table class="w-full text-sm">
        <thead class="bg-gray-50 dark:bg-gray-700 text-gray-800 dark:text-gray-300">
            <tr>
                <th class="px-4 py-3 text-left">報告日時</th>
                <th class="px-4 py-3 text-left">案件名</th>
                <th class="px-4 py-3 text-left">報告ステータス</th>
                <th class="px-4 py-3 text-left">支払いステータス</th>
                <th class="px-4 py-3 text-right">支払い金額</th>
                <th class="px-4 py-3 text-left">支払日</th>
                <th class="px-4 py-3 text-left">詳細</th>
            </tr>
        </thead>
        <tbody class="divide-y dark:divide-gray-700">
            @forelse($reports as $report)
            <tr class="even:bg-gray-50 hover:bg-gray-100 dark:hover:bg-gray-750">
                <td class="px-4 py-3 text-xs text-gray-700 dark:text-gray-400 whitespace-nowrap">
                    {{ $report->created_at->format('Y/m/d H:i') }}
                </td>
                <td class="px-4 py-3 text-gray-800 dark:text-gray-200">{{ $report->campaign?->title ?? '-' }}</td>
                <td class="px-4 py-3">
                    <span class="text-xs px-2 py-0.5 rounded {{ $report->getStatusColor() }}">
                        {{ $report->getStatusLabel() }}
                    </span>
                </td>
                <td class="px-4 py-3">
                    @if($report->status === 'approved')
                    <span class="text-xs px-2 py-0.5 rounded
                        {{ $report->payment_status === 'paid' ? 'bg-green-500 text-white' : 'bg-yellow-500 text-white' }}">
                        {{ $report->payment_status === 'paid' ? '支払済' : '支払待ち' }}
                    </span>
                    @else
                    <span class="text-xs text-gray-700 dark:text-gray-500">-</span>
                    @endif
                </td>
                <td class="px-4 py-3 text-right font-medium text-gray-800 dark:text-gray-200">
                    @if($report->status === 'approved')
                        ¥{{ number_format($calcReportTotal($report)) }}
                    @else
                        -
                    @endif
                </td>
                <td class="px-4 py-3 text-xs text-gray-700 dark:text-gray-400">
                    {{ $report->paid_at?->format('Y/m/d') ?? '-' }}
                </td>
                <td class="px-4 py-3">
                    <a href="{{ route('admin.reports.show', $report) }}" class="inline-block text-xs bg-pink-500 text-white px-2.5 py-1 rounded hover:bg-pink-600">詳細</a>
                </td>
            </tr>
            @empty
            <tr>
                <td colspan="7" class="px-4 py-8 text-center text-gray-700 dark:text-gray-500">報告履歴がありません</td>
            </tr>
            @endforelse
        </tbody>
    </table>
</details>

{{-- 回収報告履歴 --}}
<details class="bg-white dark:bg-gray-800 rounded-lg shadow overflow-hidden mb-6">
    <summary class="px-5 py-3 border-b dark:border-gray-700 font-bold text-gray-700 dark:text-gray-200 cursor-pointer select-none">
        回収報告履歴（{{ $collectionReports->count() }}件）
    </summary>
    <table class="w-full text-sm">
        <thead class="bg-gray-50 dark:bg-gray-700 text-gray-800 dark:text-gray-300">
            <tr>
                <th class="px-4 py-3 text-left">報告日時</th>
                <th class="px-4 py-3 text-left">案件名</th>
                <th class="px-4 py-3 text-right">商品数</th>
                <th class="px-4 py-3 text-left">報告ステータス</th>
                <th class="px-4 py-3 text-left">支払いステータス</th>
                <th class="px-4 py-3 text-left">支払日</th>
                <th class="px-4 py-3 text-left">詳細</th>
            </tr>
        </thead>
        <tbody class="divide-y dark:divide-gray-700">
            @forelse($collectionReports as $cr)
            <tr class="even:bg-gray-50 hover:bg-gray-100 dark:hover:bg-gray-750">
                <td class="px-4 py-3 text-xs text-gray-700 dark:text-gray-400 whitespace-nowrap">
                    {{ $cr->created_at->format('Y/m/d H:i') }}
                </td>
                <td class="px-4 py-3 text-gray-800 dark:text-gray-200">
                    {{ $cr->campaigns()->pluck('title')->join('、') ?: '-' }}
                </td>
                <td class="px-4 py-3 text-right text-gray-800 dark:text-gray-200">{{ $cr->item_count }}</td>
                <td class="px-4 py-3">
                    <span class="text-xs px-2 py-0.5 rounded {{ $cr->getStatusColor() }}">
                        {{ $cr->getStatusLabel() }}
                    </span>
                </td>
                <td class="px-4 py-3">
                    @if($cr->status === 'approved')
                    <span class="text-xs px-2 py-0.5 rounded
                        {{ $cr->payment_status === 'paid' ? 'bg-green-500 text-white' : 'bg-yellow-500 text-white' }}">
                        {{ $cr->payment_status === 'paid' ? '支払済' : '支払待ち' }}
                    </span>
                    @else
                    <span class="text-xs text-gray-700 dark:text-gray-500">-</span>
                    @endif
                </td>
                <td class="px-4 py-3 text-xs text-gray-700 dark:text-gray-400">
                    {{ $cr->paid_at?->format('Y/m/d') ?? '-' }}
                </td>
                <td class="px-4 py-3">
                    <a href="{{ route('admin.collection_reports.show', $cr) }}" class="inline-block text-xs bg-pink-500 text-white px-2.5 py-1 rounded hover:bg-pink-600">詳細</a>
                </td>
            </tr>
            @empty
            <tr>
                <td colspan="7" class="px-4 py-8 text-center text-gray-700 dark:text-gray-500">回収報告履歴がありません</td>
            </tr>
            @endforelse
        </tbody>
    </table>
</details>

{{-- ユーザー招待履歴 --}}
<details class="bg-white dark:bg-gray-800 rounded-lg shadow overflow-hidden mb-6">
    <summary class="px-5 py-3 border-b dark:border-gray-700 font-bold text-gray-700 dark:text-gray-200 cursor-pointer select-none">
        ユーザー招待履歴（{{ $referralRewards->count() }}件）
    </summary>
    <table class="w-full text-sm">
        <thead class="bg-gray-50 dark:bg-gray-700 text-gray-800 dark:text-gray-300">
            <tr>
                <th class="px-4 py-3 text-left">発生日時</th>
                <th class="px-4 py-3 text-left">招待した相手</th>
                <th class="px-4 py-3 text-right">招待報酬</th>
                <th class="px-4 py-3 text-left">支払いステータス</th>
                <th class="px-4 py-3 text-left">支払日</th>
            </tr>
        </thead>
        <tbody class="divide-y dark:divide-gray-700">
            @forelse($referralRewards as $rr)
            <tr class="even:bg-gray-50 hover:bg-gray-100 dark:hover:bg-gray-750">
                <td class="px-4 py-3 text-xs text-gray-700 dark:text-gray-400 whitespace-nowrap">
                    {{ $rr->created_at->format('Y/m/d H:i') }}
                </td>
                <td class="px-4 py-3 text-gray-800 dark:text-gray-200">
                    {{ $rr->referredUser?->name ?? '-' }}（{{ $rr->referredUser?->bimoni_user_id ?? '-' }}）
                </td>
                <td class="px-4 py-3 text-right font-medium text-gray-800 dark:text-gray-200">
                    ¥{{ number_format($rr->amount) }}
                </td>
                <td class="px-4 py-3">
                    <span class="text-xs px-2 py-0.5 rounded
                        {{ $rr->payment_status === 'paid' ? 'bg-green-500 text-white' : 'bg-yellow-500 text-white' }}">
                        {{ $rr->payment_status === 'paid' ? '支払済' : '支払待ち' }}
                    </span>
                </td>
                <td class="px-4 py-3 text-xs text-gray-700 dark:text-gray-400">
                    {{ $rr->paid_at?->format('Y/m/d') ?? '-' }}
                </td>
            </tr>
            @empty
            <tr>
                <td colspan="5" class="px-4 py-8 text-center text-gray-700 dark:text-gray-500">招待履歴がありません</td>
            </tr>
            @endforelse
        </tbody>
    </table>
</details>

{{-- メーカーキャンセル履歴 --}}
@php $makerCancellations = $applications->where('status', 'maker_cancelled'); @endphp
<details class="bg-white dark:bg-gray-800 rounded-lg shadow overflow-hidden mb-6">
    <summary class="px-5 py-3 border-b dark:border-gray-700 font-bold text-gray-700 dark:text-gray-200 cursor-pointer select-none">
        メーカーキャンセル履歴（{{ $makerCancellations->count() }}件）
    </summary>
    <table class="w-full text-sm">
        <thead class="bg-gray-50 dark:bg-gray-700 text-gray-800 dark:text-gray-300">
            <tr>
                <th class="px-4 py-3 text-left">案内日時</th>
                <th class="px-4 py-3 text-left">案件名</th>
                <th class="px-4 py-3 text-left">ステータス</th>
                <th class="px-4 py-3 text-left">詳細</th>
            </tr>
        </thead>
        <tbody class="divide-y dark:divide-gray-700">
            @forelse($makerCancellations as $app)
            <tr class="even:bg-gray-50 hover:bg-gray-100 dark:hover:bg-gray-750">
                <td class="px-4 py-3 text-xs text-gray-700 dark:text-gray-400 whitespace-nowrap">
                    {{ $app->invited_at?->format('Y/m/d H:i') ?? '-' }}
                </td>
                <td class="px-4 py-3 text-gray-800 dark:text-gray-200">{{ $app->campaign?->title ?? '-' }}</td>
                <td class="px-4 py-3">
                    <span class="text-xs px-2 py-0.5 rounded {{ $app->getStatusColor() }}">
                        {{ $app->getStatusLabel() }}
                    </span>
                </td>
                <td class="px-4 py-3">
                    <a href="{{ route('admin.applications.show', $app) }}" class="inline-block text-xs bg-pink-500 text-white px-2.5 py-1 rounded hover:bg-pink-600">詳細</a>
                </td>
            </tr>
            @empty
            <tr>
                <td colspan="4" class="px-4 py-8 text-center text-gray-700 dark:text-gray-500">メーカーキャンセル履歴がありません</td>
            </tr>
            @endforelse
        </tbody>
    </table>
</details>

{{-- 購入エラー履歴 --}}
@php $purchaseErrors = $applications->where('purchase_error', true); @endphp
<details class="bg-white dark:bg-gray-800 rounded-lg shadow overflow-hidden">
    <summary class="px-5 py-3 border-b dark:border-gray-700 font-bold text-gray-700 dark:text-gray-200 cursor-pointer select-none">
        購入エラー履歴（{{ $purchaseErrors->count() }}件）
    </summary>
    <table class="w-full text-sm">
        <thead class="bg-gray-50 dark:bg-gray-700 text-gray-800 dark:text-gray-300">
            <tr>
                <th class="px-4 py-3 text-left">案内日時</th>
                <th class="px-4 py-3 text-left">案件名</th>
                <th class="px-4 py-3 text-left">ステータス</th>
                <th class="px-4 py-3 text-left">詳細</th>
            </tr>
        </thead>
        <tbody class="divide-y dark:divide-gray-700">
            @forelse($purchaseErrors as $app)
            <tr class="even:bg-gray-50 hover:bg-gray-100 dark:hover:bg-gray-750">
                <td class="px-4 py-3 text-xs text-gray-700 dark:text-gray-400 whitespace-nowrap">
                    {{ $app->invited_at?->format('Y/m/d H:i') ?? '-' }}
                </td>
                <td class="px-4 py-3 text-gray-800 dark:text-gray-200">{{ $app->campaign?->title ?? '-' }}</td>
                <td class="px-4 py-3">
                    <span class="text-xs px-2 py-0.5 rounded {{ $app->getStatusColor() }}">
                        {{ $app->getStatusLabel() }}
                    </span>
                </td>
                <td class="px-4 py-3">
                    <a href="{{ route('admin.applications.show', $app) }}" class="inline-block text-xs bg-pink-500 text-white px-2.5 py-1 rounded hover:bg-pink-600">詳細</a>
                </td>
            </tr>
            @empty
            <tr>
                <td colspan="4" class="px-4 py-8 text-center text-gray-700 dark:text-gray-500">購入エラー履歴がありません</td>
            </tr>
            @endforelse
        </tbody>
    </table>
</details>
@endsection
