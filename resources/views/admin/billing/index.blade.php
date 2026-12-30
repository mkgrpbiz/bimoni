@extends('layouts.admin')

@section('title', '売上・請求管理')

@if($mode === 'cumulative')
@push('head')
<script src="https://cdn.jsdelivr.net/npm/chart.js@4.4.0/dist/chart.umd.min.js"></script>
@endpush
@endif

@section('content')
<div class="flex items-center gap-3 mb-5 flex-wrap">
    <h1 class="text-2xl font-bold text-gray-800">売上・請求管理</h1>

    <form method="GET" id="billing-selector-form">
        <select name="selector" onchange="handleSelectorChange(this)"
                class="border rounded px-3 py-2 text-sm font-bold text-gray-800 bg-white">
            <option value="cumulative" @selected($mode === 'cumulative')>{{ $cumulativePeriodLabel }}</option>
            @foreach($months as $m)
                <option value="{{ $m['year'] }}-{{ $m['month'] }}"
                    @selected($mode === 'monthly' && $m['year'] === $year && $m['month'] === $month)>
                    {{ $m['label'] }}
                </option>
            @endforeach
        </select>
        <input type="hidden" name="mode"  id="inp-mode"  value="{{ $mode }}">
        <input type="hidden" name="year"  id="inp-year"  value="{{ $year }}">
        <input type="hidden" name="month" id="inp-month" value="{{ $month }}">
    </form>
</div>

@if(session('success'))
<div class="bg-green-100 text-green-800 px-4 py-2 rounded mb-4 text-sm">{{ session('success') }}</div>
@endif

{{-- サマリーカード --}}
<div class="grid grid-cols-2 md:grid-cols-{{ $mode === 'cumulative' ? 4 : 5 }} gap-3 mb-5">
    <div class="bg-white rounded-lg shadow p-4">
        <p class="text-xs text-gray-700 mb-1">暫定売上</p>
        <p class="text-xl font-bold text-gray-800">¥{{ number_format($provisionalSales) }}</p>
    </div>
    <div class="bg-white rounded-lg shadow p-4">
        <p class="text-xs text-gray-700 mb-1">確定売上</p>
        <p class="text-xl font-bold text-pink-600">¥{{ number_format($confirmedSales) }}</p>
        @if(!$invoiceEnabled)
            <p class="text-xs text-gray-400">（インボイス調整２％控除済）</p>
        @endif
    </div>
    @if($mode !== 'cumulative')
    <div class="bg-white rounded-lg shadow p-4">
        <p class="text-xs text-gray-700 mb-1">前月繰越金</p>
        <p class="text-xl font-bold text-gray-800">¥{{ number_format($carryIn) }}</p>
    </div>
    @endif
    <div class="bg-white rounded-lg shadow p-4">
        <p class="text-xs text-gray-700 mb-1">経費</p>
        <p class="text-xl font-bold text-red-600">¥{{ number_format($totalExpense) }}</p>
    </div>
    <div class="bg-white rounded-lg shadow p-4">
        <p class="text-xs text-gray-700 mb-1">請求額</p>
        <p class="text-xl font-bold text-gray-800">¥{{ number_format($billingAmount) }}</p>
    </div>
</div>

{{-- 売上確定状況サマリーカード --}}
<div class="grid grid-cols-2 md:grid-cols-5 gap-3 mb-5">
    <div class="bg-white rounded-lg shadow p-4">
        <p class="text-xs text-gray-700 mb-1">合計実施完了数</p>
        <p class="text-xl font-bold text-gray-800">{{ number_format($totalCompletedCount) }}</p>
    </div>
    <div class="bg-white rounded-lg shadow p-4">
        <p class="text-xs text-gray-700 mb-1">合計成果反映数</p>
        <p class="text-xl font-bold text-gray-800">{{ number_format($totalApprovedCount) }}</p>
    </div>
    <div class="bg-white rounded-lg shadow p-4">
        <p class="text-xs text-gray-700 mb-1">合計確定件数</p>
        <p class="text-xl font-bold text-gray-800">{{ number_format($totalConfirmedCount) }}</p>
    </div>
    <div class="bg-white rounded-lg shadow p-4">
        <p class="text-xs text-gray-700 mb-1">確定率<span class="text-gray-400">（確定済み案件で計算）</span></p>
        <p class="text-xl font-bold text-gray-800">{{ $confirmedCountRate === null ? '－' : $confirmedCountRate.'%' }}</p>
    </div>
    <div class="bg-white rounded-lg shadow p-4">
        <p class="text-xs text-gray-700 mb-1">確定粗利<span class="text-gray-400">（確定済み案件で計算）</span></p>
        <p class="text-xl font-bold text-gray-800">¥{{ number_format($totalConfirmedGrossProfit) }}</p>
    </div>
</div>

{{-- 売上確定進捗 --}}
@if($mode !== 'cumulative')
<div class="bg-white rounded-lg shadow p-4 mb-5">
    <div class="flex items-center justify-between mb-3">
        <p class="font-bold text-gray-800">売上確定進捗</p>
        <p class="font-bold text-gray-800 text-lg">{{ $doneCampaignCount }} / {{ $totalCampaignCount }}案件</p>
    </div>
    <div class="w-full bg-gray-200 rounded-full h-2 mb-2">
        <div class="bg-pink-500 h-2 rounded-full" style="width: {{ $doneCampaignRate }}%"></div>
    </div>
    <div class="flex items-center justify-between mb-3 text-sm">
        <span class="text-gray-600">確定済み：{{ $doneCampaignCount }}件</span>
        <span class="text-amber-700 font-bold">未確定：{{ $undoneCampaignCount }}件</span>
    </div>
    <button type="button" id="undone-filter-toggle" onclick="toggleUndoneFilter(this)"
            class="w-full flex items-center justify-center gap-2 border rounded-lg py-2 text-sm text-gray-600 hover:bg-gray-50">
        <svg xmlns="http://www.w3.org/2000/svg" class="h-4 w-4" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2">
            <path stroke-linecap="round" stroke-linejoin="round" d="M3 4h18l-7 8v6l-4 2v-8L3 4z"/>
        </svg>
        未確定案件のみ表示
    </button>
</div>
@endif

{{-- 2期累計の推移グラフ --}}
@if($mode === 'cumulative')
<div class="grid grid-cols-1 md:grid-cols-2 gap-4 mb-5">
    <div class="bg-white rounded-lg shadow p-4">
        <h3 class="text-sm font-bold text-gray-700 mb-3">暫定売上・確定売上・確定粗利（{{ $cumulativePeriodLabel }}）</h3>
        <canvas id="chart-billing-sales" height="200"></canvas>
    </div>
    <div class="bg-white rounded-lg shadow p-4">
        <h3 class="text-sm font-bold text-gray-700 mb-3">合計成果反映数・合計確定件数（{{ $cumulativePeriodLabel }}）</h3>
        <canvas id="chart-billing-count" height="200"></canvas>
    </div>
</div>
@endif

{{-- 売上内訳（アコーディオン） --}}
<details class="bg-white rounded-lg shadow mb-5" {{ $mode === 'cumulative' ? '' : 'open' }}>
    <summary class="cursor-pointer select-none px-4 py-3 font-bold text-gray-800 text-sm">
        売上内訳（{{ $mode === 'monthly' ? "{$year}年{$month}月 月末請求分" : '累計' }}）
        <span class="font-normal text-xs text-gray-400">※成果反映数・暫定売上・全否認は成果反映管理と連動しています</span>
        @if($mode === 'cumulative')
            <span class="font-normal text-xs text-gray-400">※確定件数・経費・備考は{{ $year }}年{{ $month }}月分の入力です（成果反映数・暫定売上のみ全期間合計）</span>
        @endif
    </summary>

    <div class="divide-y" id="billing-rows" data-invoice-enabled="{{ $invoiceEnabled ? '1' : '0' }}">
        @forelse($rows as $row)
        @php
            $campaign = $row->campaign;
            // 翌月請求件数（next_month_billing_count）は確定が遅れているだけで漏れではないため、確定率の分子に含める（2026-12-26修正）
            $isLowConfirm = $row->is_done && $row->completed_count > 10 && ($row->confirmed_count + $row->next_month_billing_count) / $row->completed_count <= 0.7;
        @endphp
        <div class="p-4 {{ $row->is_all_denied ? 'bg-red-50' : ($isLowConfirm ? 'bg-yellow-100' : ($row->is_done ? 'bg-green-50' : '')) }}" data-campaign="{{ $campaign->id }}"
             data-course="{{ $row->course_id ?? '' }}"
             data-unit-price="{{ (int) $row->unit_price }}"
             data-done="{{ $row->is_done ? '1' : '0' }}"
             data-completed="{{ $row->completed_count }}">
            {{-- 上段 --}}
            <p class="font-medium text-gray-800 text-sm mb-2">
                @if($row->is_base)
                    {{ $campaign->title }}@if($row->has_split)（{{ $campaign->course_normal_name ?: '通常コース' }}）@endif
                @else
                    <span class="text-gray-600">└ {{ $campaign->title }}（{{ $row->label_suffix }}）</span>
                @endif
                @if($row->past_expense_month)
                    <span class="ml-1 text-xs text-gray-400">（過去経費：{{ $row->past_expense_month }}月{{ number_format($row->past_expense_amount) }}円）</span>
                @endif
                @if($row->is_all_denied)
                    <span class="ml-1 text-xs bg-red-500 text-white px-1.5 py-0.5 rounded">全否認</span>
                @endif
                @if($row->is_done && $row->completed_count > 0 && ($row->confirmed_count + $row->next_month_billing_count) / $row->completed_count <= 0.7)
                    <span class="ml-1 text-xs text-red-600 font-bold">（⚠️確定率70%以下）</span>
                @endif
            </p>
            <div class="flex items-end gap-4 flex-wrap mb-3 text-sm">
                <div>
                    <p class="text-xs text-gray-400">締日</p>
                    <p class="text-gray-700">{{ $campaign->closing_date ?? '-' }}</p>
                </div>
                <div>
                    <p class="text-xs text-gray-400">支払い日</p>
                    <p class="text-gray-700">{{ $campaign->payment_timing ?? '-' }}</p>
                </div>
                <div>
                    <p class="text-xs text-gray-400">単価</p>
                    <p class="text-gray-700">¥{{ number_format($row->unit_price) }}</p>
                </div>
                <div>
                    <p class="text-xs text-gray-400">経費</p>
                    <input type="number" min="0" value="{{ $row->expense }}" @disabled($row->is_done)
                           class="billing-expense border rounded px-2 py-1 text-sm w-28 disabled:bg-gray-100 disabled:text-gray-500">
                </div>
                <div class="flex-1 min-w-[160px]">
                    <p class="text-xs text-gray-400">備考</p>
                    <input type="text" value="{{ $row->note }}" maxlength="1000" @disabled($row->is_done)
                           class="billing-note border rounded px-2 py-1 text-sm w-full disabled:bg-gray-100 disabled:text-gray-500">
                </div>
            </div>

            {{-- 下段 --}}
            <div class="flex items-end gap-4">
                <div class="flex-1 min-w-0">
                    <p class="text-xs text-gray-400">
                        実施完了数
                        @if($mode === 'monthly' && $row->perf_year)
                            <span class="text-gray-300">（{{ $row->perf_year }}年{{ $row->perf_month }}月実績）</span>
                        @elseif($mode === 'cumulative')
                            <span class="text-gray-300">（全期間合計）</span>
                        @endif
                    </p>
                    <p class="text-sm font-medium text-gray-800">{{ $row->completed_count }}</p>
                </div>
                <div class="flex-1 min-w-0">
                    <p class="text-xs text-gray-400">
                        成果反映数
                        @if($mode === 'monthly' && $row->perf_year)
                            <span class="text-gray-300">（{{ $row->perf_year }}年{{ $row->perf_month }}月実績）</span>
                        @elseif($mode === 'cumulative')
                            <span class="text-gray-300">（全期間合計）</span>
                        @endif
                    </p>
                    <p class="text-sm font-medium text-gray-800">{{ $row->approved_count }}</p>
                </div>
                @if($row->carry_in_count > 0)
                <div class="flex-1 min-w-0">
                    <p class="text-xs text-gray-400">前月持越</p>
                    <p class="text-sm font-medium text-gray-800">{{ $row->carry_in_count }}</p>
                </div>
                @endif
                <div class="flex-1 min-w-0">
                    <p class="text-xs text-gray-400">暫定売上</p>
                    <p class="text-sm font-medium text-gray-800 billing-provisional">¥{{ number_format($row->provisional) }}</p>
                </div>
                <div class="flex-1 min-w-0">
                    <p class="text-xs text-gray-400">確定件数</p>
                    <input type="number" min="0" value="{{ $row->confirmed_count }}" @disabled($row->is_done)
                           class="billing-confirmed-count border rounded px-2 py-1 text-sm w-full disabled:bg-gray-100 disabled:text-gray-500">
                </div>
                <div class="flex-1 min-w-0">
                    <p class="text-xs text-gray-400">確定売上</p>
                    <p class="text-sm font-bold text-pink-600">
                        <span class="billing-confirmed-sales">¥{{ number_format($row->confirmed) }}</span>
                        @if(!$invoiceEnabled)
                            <span class="billing-confirmed-sales-note text-xs text-gray-400 font-normal">（インボイス調整２％控除済）</span>
                        @endif
                    </p>
                </div>
                @if($row->is_done)
                <div class="flex-1 min-w-0">
                    <p class="text-xs text-gray-400">確定粗利</p>
                    <p class="text-sm font-bold text-gray-800">¥{{ number_format($row->gross_profit) }}</p>
                </div>
                @endif
                <div class="flex-1 min-w-0">
                    <p class="text-xs text-gray-400">翌月請求件数</p>
                    <input type="number" min="0" value="{{ $row->next_month_billing_count }}" @disabled($row->is_done)
                           class="billing-next-month-count border rounded px-2 py-1 text-sm w-full disabled:bg-gray-100 disabled:text-gray-500">
                </div>

                <div class="flex items-center gap-2 shrink-0">
                    @if($row->is_base)
                    <button onclick="toggleDenied({{ $campaign->id }}, {{ $row->perf_year }}, {{ $row->perf_month }}, this)"
                            data-denied="{{ $row->is_all_denied ? '1' : '0' }}"
                            title="成果反映管理（{{ $row->perf_year }}年{{ $row->perf_month }}月分）と連動します"
                            class="text-xs {{ $row->is_all_denied ? 'bg-red-500 text-white' : 'bg-gray-500 text-white' }} px-2 py-1 rounded hover:opacity-80">
                        {{ $row->is_all_denied ? '全否認中' : '全否認' }}
                    </button>
                    @endif
                    <button onclick="toggleDone({{ $campaign->id }}, this)"
                            class="billing-done-btn text-xs {{ $row->is_done ? 'bg-gray-500 text-white' : 'bg-pink-500 text-white' }} px-3 py-1 rounded hover:opacity-80">
                        {{ $row->is_done ? '編集' : '完了' }}
                    </button>
                </div>
            </div>
        </div>
        @empty
        <p class="text-sm text-gray-400 p-4">対象の案件がありません。</p>
        @endforelse
    </div>
</details>

{{-- 繰り越し金 --}}
@if($mode === 'monthly')
<div class="bg-white rounded-lg shadow p-4 flex items-center gap-3 mb-5">
    <span class="text-sm font-medium text-gray-700">翌月への繰り越し金:</span>
    <input type="number" id="carryover-input" value="{{ $carryOut }}"
           class="border rounded px-2 py-1.5 text-sm w-40">
    <button onclick="saveCarryover(this)"
            class="text-xs bg-indigo-500 text-white px-3 py-1.5 rounded hover:bg-indigo-600">保存</button>
    <span class="text-xs text-gray-400">保存すると{{ \Carbon\Carbon::createFromDate($year, $month, 1)->addMonthNoOverflow()->format('Y年n月') }}の「前月繰越金」に自動反映されます</span>
</div>

{{-- インボイス設定（月ごと） --}}
<div class="bg-white rounded-lg shadow p-4 flex items-center gap-3">
    <span class="text-sm font-medium text-gray-700">{{ $year }}年{{ $month }}月のインボイス:</span>
    <button type="button" id="invoice-toggle"
            data-enabled="{{ $invoiceEnabled ? '1' : '0' }}"
            class="relative inline-flex h-5 w-9 items-center rounded-full transition-colors {{ $invoiceEnabled ? 'bg-pink-500' : 'bg-gray-400' }}">
        <span class="inline-block h-4 w-4 transform rounded-full bg-white transition-transform {{ $invoiceEnabled ? 'translate-x-4' : 'translate-x-1' }}"></span>
    </button>
    <span id="invoice-label" class="text-sm text-gray-700 font-medium">{{ $invoiceEnabled ? 'ON（通常の売上金額）' : 'OFF（売上金額から2%控除）' }}</span>
    <span class="text-xs text-gray-400">月ごとに設定できます（例: インボイス未加入の月はOFF、加入後の月はON）</span>
</div>
@endif

<script>
function csrfToken() {
    return document.querySelector('meta[name="csrf-token"]').content;
}

function handleSelectorChange(sel) {
    const modeInput = document.getElementById('inp-mode');
    if (sel.value === 'cumulative') {
        modeInput.value = 'cumulative';
    } else {
        const [y, m] = sel.value.split('-');
        modeInput.value = 'monthly';
        document.getElementById('inp-year').value  = y;
        document.getElementById('inp-month').value = m;
    }
    sel.form.submit();
}

function recalcRow(block) {
    const unitPrice = parseInt(block.dataset.unitPrice) || 0;
    // invoice-toggleは月次モードの繰り越し金セクション内にしか存在しないため、
    // 常に存在するbilling-rowsコンテナ側の値を参照する（累計モードでも動くように）
    const invoiceOn = document.getElementById('billing-rows').dataset.invoiceEnabled === '1';
    const multiplier = invoiceOn ? 1 : 0.98;
    const denied = block.querySelector('[data-denied]')?.dataset.denied === '1';

    const confirmedCountInput = block.querySelector('.billing-confirmed-count');
    if (confirmedCountInput) {
        const confirmedCount = parseInt(confirmedCountInput.value) || 0;
        const confirmedSales = denied ? 0 : Math.round(confirmedCount * unitPrice * multiplier);
        block.querySelector('.billing-confirmed-sales').textContent = '¥' + confirmedSales.toLocaleString();
    }
}

function setDoneState(block, isDone) {
    block.dataset.done = isDone ? '1' : '0';
    block.querySelectorAll('.billing-expense, .billing-note, .billing-confirmed-count, .billing-next-month-count')
        .forEach(input => { input.disabled = isDone; });

    const isAllDenied = block.querySelector('[data-denied]')?.dataset.denied === '1';
    const completed = parseInt(block.dataset.completed) || 0;
    const confirmedCount = parseInt(block.querySelector('.billing-confirmed-count').value) || 0;
    const nextMonthCount = parseInt(block.querySelector('.billing-next-month-count').value) || 0;
    const isLowConfirm = isDone && !isAllDenied && completed > 10 && (confirmedCount + nextMonthCount) / completed <= 0.7;

    block.classList.toggle('bg-yellow-100', isLowConfirm);
    block.classList.toggle('bg-green-50', isDone && !isAllDenied && !isLowConfirm);

    const btn = block.querySelector('.billing-done-btn');
    btn.textContent = isDone ? '編集' : '完了';
    btn.classList.toggle('bg-gray-500', isDone);
    btn.classList.toggle('bg-pink-500', !isDone);

    applyUndoneFilter();
}

let _undoneFilterActive = false;

function applyUndoneFilter() {
    document.querySelectorAll('#billing-rows [data-campaign]').forEach(row => {
        const isDone = row.dataset.done === '1';
        row.style.display = (_undoneFilterActive && isDone) ? 'none' : '';
    });
}

function toggleUndoneFilter(btn) {
    _undoneFilterActive = !_undoneFilterActive;
    applyUndoneFilter();
    btn.classList.toggle('bg-pink-50', _undoneFilterActive);
    btn.classList.toggle('border-pink-400', _undoneFilterActive);
    btn.classList.toggle('text-pink-600', _undoneFilterActive);
}

async function toggleDone(campaignId, btn) {
    const block = btn.closest('[data-campaign]');
    const newDone = block.dataset.done !== '1';
    const year  = {{ $year }};
    const month = {{ $month }};
    const confirmedCount = block.querySelector('.billing-confirmed-count').value;
    const nextMonthBillingCount = block.querySelector('.billing-next-month-count').value;
    const expense = block.querySelector('.billing-expense').value;
    const note = block.querySelector('.billing-note').value;
    const courseId = block.dataset.course || null;

    btn.disabled = true;

    const res = await fetch(`/admin/billing/${campaignId}`, {
        method: 'PATCH',
        headers: { 'Content-Type': 'application/json', 'X-CSRF-TOKEN': csrfToken() },
        body: JSON.stringify({ year, month, confirmed_count: confirmedCount, next_month_billing_count: nextMonthBillingCount, expense, note, is_done: newDone, course_id: courseId }),
    });

    if (res.ok) {
        recalcRow(block);
        setDoneState(block, newDone);
    }
    btn.disabled = false;
}

async function toggleDenied(campaignId, perfYear, perfMonth, btn) {
    // 承認反映管理（CampaignApprovalReflection）の既存エンドポイントをそのまま呼ぶことで、
    // 全否認フラグを常に承認反映管理側と連動させる（このページ独自のフラグは持たない）
    const res = await fetch(`/admin/approval-reflections/${campaignId}/toggle-denied`, {
        method: 'PATCH',
        headers: { 'Content-Type': 'application/json', 'X-CSRF-TOKEN': csrfToken() },
        body: JSON.stringify({ year: perfYear, month: perfMonth }),
    });
    if (res.ok) location.reload();
}

async function saveCarryover(btn) {
    const input = document.getElementById('carryover-input');
    const year  = {{ $year }};
    const month = {{ $month }};

    btn.disabled = true;
    btn.textContent = '…';

    const res = await fetch(`/admin/billing-carryover`, {
        method: 'PUT',
        headers: { 'Content-Type': 'application/json', 'X-CSRF-TOKEN': csrfToken() },
        body: JSON.stringify({ year, month, amount: input.value }),
    });

    if (res.ok) {
        btn.textContent = '✓';
        setTimeout(() => { btn.textContent = '保存'; btn.disabled = false; }, 1500);
    } else {
        btn.textContent = 'エラー'; btn.disabled = false;
    }
}

document.getElementById('invoice-toggle')?.addEventListener('click', async function () {
    const newVal = this.dataset.enabled === '1' ? '0' : '1';
    const res = await fetch(`/admin/billing-invoice-setting`, {
        method: 'PUT',
        headers: { 'Content-Type': 'application/json', 'X-CSRF-TOKEN': csrfToken() },
        body: JSON.stringify({ year: {{ $year }}, month: {{ $month }}, invoice_enabled: newVal === '1' }),
    });
    if (res.ok) location.reload();
});

document.querySelectorAll('.billing-confirmed-count').forEach(input => {
    input.addEventListener('input', () => recalcRow(input.closest('[data-campaign]')));
});

@if($mode === 'cumulative')
const billingChartData = @json($cumulativeChartData);

new Chart(document.getElementById('chart-billing-sales'), {
    type: 'line',
    data: {
        labels: billingChartData.labels,
        datasets: [
            {
                label: '暫定売上',
                data: billingChartData.provisional,
                borderColor: '#ec4899',
                backgroundColor: 'rgba(236,72,153,0.08)',
                tension: 0.3,
                fill: true,
            },
            {
                label: '確定売上',
                data: billingChartData.confirmedSales,
                borderColor: '#8b5cf6',
                backgroundColor: 'rgba(139,92,246,0.08)',
                tension: 0.3,
                fill: true,
            },
            {
                label: '確定粗利',
                data: billingChartData.grossProfit,
                borderColor: '#10b981',
                backgroundColor: 'rgba(16,185,129,0.08)',
                tension: 0.3,
                fill: true,
            },
        ],
    },
    options: {
        responsive: true,
        plugins: { legend: { position: 'bottom' } },
        scales: { y: { ticks: { callback: v => '¥' + v.toLocaleString() } } },
    },
});

new Chart(document.getElementById('chart-billing-count'), {
    type: 'line',
    data: {
        labels: billingChartData.labels,
        datasets: [
            {
                label: '合計成果反映数',
                data: billingChartData.totalApproved,
                borderColor: '#ec4899',
                backgroundColor: 'rgba(236,72,153,0.08)',
                tension: 0.3,
                fill: true,
            },
            {
                label: '合計確定件数',
                data: billingChartData.totalConfirmed,
                borderColor: '#8b5cf6',
                backgroundColor: 'rgba(139,92,246,0.08)',
                tension: 0.3,
                fill: true,
            },
        ],
    },
    options: {
        responsive: true,
        plugins: { legend: { position: 'bottom' } },
        scales: { y: { ticks: { callback: v => v.toLocaleString() + '件' } } },
    },
});
@endif
</script>
@endsection
