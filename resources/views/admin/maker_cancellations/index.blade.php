@extends('layouts.admin')

@section('title', 'メーカーキャンセル履歴')

@section('content')
<h1 class="text-2xl font-bold text-gray-800 dark:text-gray-100 mb-4">メーカーキャンセル履歴</h1>

{{-- フィルター --}}
<form method="GET" class="bg-white dark:bg-gray-800 rounded-lg shadow p-3 mb-4 flex gap-3 items-end flex-wrap">
    <div>
        <label class="block text-xs text-gray-700 dark:text-gray-400 mb-1">案件</label>
        <select name="campaign_id" class="border dark:border-gray-600 dark:bg-gray-700 dark:text-gray-200 rounded px-2 py-1 text-sm">
            <option value="">すべて</option>
            @foreach($campaigns as $c)
                <option value="{{ $c->id }}" @selected(request('campaign_id') == $c->id)>{{ $c->title }}</option>
            @endforeach
        </select>
    </div>
    <div>
        <label class="block text-xs text-gray-700 dark:text-gray-400 mb-1">検索</label>
        <input type="text" name="q" value="{{ request('q') }}" placeholder="ユーザーID/LINE名/氏名/フリガナ"
               class="border dark:border-gray-600 dark:bg-gray-700 dark:text-gray-200 rounded px-2 py-1 text-sm w-52">
    </div>
    <button type="submit" class="bg-pink-500 text-white px-3 py-1.5 rounded text-sm hover:bg-pink-600">絞り込み</button>
    <a href="{{ route('admin.maker_cancellations.index') }}" class="bg-gray-500 text-white px-3 py-1.5 rounded text-sm hover:bg-gray-600">リセット</a>
</form>

{{-- テーブル --}}
<div class="bg-white dark:bg-gray-800 rounded-lg shadow overflow-x-auto">
    <table class="w-full text-xs">
        <thead class="bg-gray-50 dark:bg-gray-700 text-gray-800 dark:text-gray-300">
            <tr>
                <th class="px-3 py-2 text-left whitespace-nowrap">案内日時</th>
                <th class="px-3 py-2 text-left whitespace-nowrap">案件名</th>
                <th class="px-3 py-2 text-left whitespace-nowrap">LINE表示名</th>
                <th class="px-3 py-2 text-left whitespace-nowrap">名前</th>
                <th class="px-3 py-2 text-left whitespace-nowrap">フリガナ</th>
                <th class="px-3 py-2 text-left whitespace-nowrap">ステータス</th>
                <th class="px-3 py-2 text-left whitespace-nowrap">操作</th>
            </tr>
        </thead>
        <tbody class="divide-y dark:divide-gray-700">
            @forelse($applications as $app)
            @php $user = $app->user; @endphp
            <tr class="even:bg-gray-50 hover:bg-gray-100 dark:hover:bg-gray-750">
                <td class="px-3 py-2 whitespace-nowrap text-gray-700 dark:text-gray-400">
                    {{ $app->invited_at?->format('m/d H:i') ?? '-' }}
                    @if($app->invited_end_at)
                        〜{{ $app->invited_end_at->format('H:i') }}
                    @endif
                </td>
                <td class="px-3 py-2 whitespace-nowrap font-medium dark:text-gray-200">{{ $app->campaign?->title ?? '不明' }}</td>
                <td class="px-3 py-2 text-gray-700 dark:text-gray-400">{{ $user?->line_display_name ?? '-' }}</td>
                <td class="px-3 py-2 font-medium whitespace-nowrap dark:text-gray-200">{{ $user?->name ?? '（未登録）' }}</td>
                <td class="px-3 py-2 text-gray-700 dark:text-gray-400">{{ $user?->name_kana ?? '-' }}</td>
                <td class="px-3 py-2 whitespace-nowrap">
                    <span class="px-1.5 py-0.5 rounded text-xs {{ $app->getStatusColor() }}">{{ $app->getStatusLabel() }}</span>
                </td>
                <td class="px-3 py-2 whitespace-nowrap">
                    @if($user)
                    <a href="{{ route('admin.users.show', $user) }}"
                       class="bg-gray-500 text-white px-1.5 py-0.5 rounded hover:bg-gray-600 text-xs">ユーザー詳細</a>
                    @endif
                </td>
            </tr>
            @empty
            <tr>
                <td colspan="7" class="px-4 py-8 text-center text-gray-500 dark:text-gray-400">メーカーキャンセルの応募がありません</td>
            </tr>
            @endforelse
        </tbody>
    </table>
</div>
<div class="mt-4">{{ $applications->links() }}</div>
@endsection
