@extends('layouts.admin')

@section('title', 'バナー設定')

@section('content')
<h1 class="text-2xl font-bold text-gray-800 dark:text-gray-100 mb-4">バナー設定</h1>

@if(session('success'))
    <div class="bg-green-100 text-green-800 px-4 py-2 rounded mb-4 text-sm">{{ session('success') }}</div>
@endif

<form method="POST" action="{{ route('admin.banner_settings.update') }}" enctype="multipart/form-data"
      class="bg-white dark:bg-gray-800 rounded-lg shadow p-6 space-y-8 max-w-2xl">
    @csrf
    @method('PUT')

    <div>
        <label class="block text-sm font-medium text-gray-700 dark:text-gray-300 mb-1">
            キャンペーンタイトルバナー
        </label>
        <p class="text-xs text-gray-500 dark:text-gray-400 mb-2">
            会員の案件一覧ページで「期間限定キャンペーン実施中」の見出し部分に表示されます。未設定の場合は従来の文字タイトルが表示されます。
        </p>
        @if($setting->campaign_title_banner)
            <img src="{{ asset('storage/' . $setting->campaign_title_banner) }}" alt="キャンペーンタイトルバナー"
                 class="mb-2 rounded border dark:border-gray-600 max-w-full h-auto">
        @endif
        <input type="file" name="campaign_title_banner" accept="image/*"
               class="block w-full text-sm text-gray-700 dark:text-gray-300">
        @error('campaign_title_banner')<p class="text-red-500 text-xs mt-1">{{ $message }}</p>@enderror
    </div>

    <hr class="border-gray-200 dark:border-gray-600">

    <div>
        <label class="block text-sm font-medium text-gray-700 dark:text-gray-300 mb-1">
            体験モニター見出しバナー
        </label>
        <p class="text-xs text-gray-500 dark:text-gray-400 mb-2">
            会員の案件一覧ページで「体験モニター」の見出し部分に表示されます。未設定の場合は従来の文字見出しが表示されます。
        </p>
        @if($setting->experience_type_banner)
            <img src="{{ asset('storage/' . $setting->experience_type_banner) }}" alt="体験モニター見出しバナー"
                 class="mb-2 rounded border dark:border-gray-600 max-w-full h-auto">
        @endif
        <input type="file" name="experience_type_banner" accept="image/*"
               class="block w-full text-sm text-gray-700 dark:text-gray-300">
        @error('experience_type_banner')<p class="text-red-500 text-xs mt-1">{{ $message }}</p>@enderror
    </div>

    <hr class="border-gray-200 dark:border-gray-600">

    <div>
        <label class="block text-sm font-medium text-gray-700 dark:text-gray-300 mb-1">
            商品モニター見出しバナー
        </label>
        <p class="text-xs text-gray-500 dark:text-gray-400 mb-2">
            会員の案件一覧ページで「商品モニター」の見出し部分に表示されます。未設定の場合は従来の文字見出しが表示されます。
        </p>
        @if($setting->product_type_banner)
            <img src="{{ asset('storage/' . $setting->product_type_banner) }}" alt="商品モニター見出しバナー"
                 class="mb-2 rounded border dark:border-gray-600 max-w-full h-auto">
        @endif
        <input type="file" name="product_type_banner" accept="image/*"
               class="block w-full text-sm text-gray-700 dark:text-gray-300">
        @error('product_type_banner')<p class="text-red-500 text-xs mt-1">{{ $message }}</p>@enderror
    </div>

    <hr class="border-gray-200 dark:border-gray-600">

    <div>
        <label class="block text-sm font-medium text-gray-700 dark:text-gray-300 mb-1">
            PRモニター見出しバナー
        </label>
        <p class="text-xs text-gray-500 dark:text-gray-400 mb-2">
            会員の案件一覧ページで「PRモニター」の見出し部分に表示されます。未設定の場合は従来の文字見出しが表示されます。
        </p>
        @if($setting->pr_type_banner)
            <img src="{{ asset('storage/' . $setting->pr_type_banner) }}" alt="PRモニター見出しバナー"
                 class="mb-2 rounded border dark:border-gray-600 max-w-full h-auto">
        @endif
        <input type="file" name="pr_type_banner" accept="image/*"
               class="block w-full text-sm text-gray-700 dark:text-gray-300">
        @error('pr_type_banner')<p class="text-red-500 text-xs mt-1">{{ $message }}</p>@enderror
    </div>

    <hr class="border-gray-200 dark:border-gray-600">

    <div>
        <label class="block text-sm font-medium text-gray-700 dark:text-gray-300 mb-1">
            お友達招待プログラムバナー
        </label>
        <p class="text-xs text-gray-500 dark:text-gray-400 mb-2">
            会員マイページの「お友達招待プログラム」ボタンの代わりに表示されるリンクバナーです。未設定の場合は従来のボタンが表示されます。
        </p>
        @if($setting->referral_program_banner)
            <img src="{{ asset('storage/' . $setting->referral_program_banner) }}" alt="お友達招待プログラムバナー"
                 class="mb-2 rounded border dark:border-gray-600 max-w-full h-auto">
        @endif
        <input type="file" name="referral_program_banner" accept="image/*"
               class="block w-full text-sm text-gray-700 dark:text-gray-300">
        @error('referral_program_banner')<p class="text-red-500 text-xs mt-1">{{ $message }}</p>@enderror
    </div>

    <button type="submit" class="bg-pink-500 text-white px-6 py-2 rounded text-sm hover:bg-pink-600">
        保存
    </button>
</form>
@endsection
