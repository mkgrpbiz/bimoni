<?php

namespace App\Models;

use Carbon\Carbon;
use Illuminate\Database\Eloquent\Model;

class Campaign extends Model
{
    protected $fillable = [
        'category_id', 'title', 'campaign_type', 'status', 'pr_media',
        'description', 'requirements', 'notes',
        'cancellation_info',
        'cancellation_method', 'cancellation_phone', 'cancellation_hours',
        'cancellation_mypage_url', 'cancellation_inquiry_form_url', 'cancellation_email', 'cancellation_visible', 'cancellation_draft',
        'monitor_guide', 'link', 'monitor_video', 'monitor_video_thumbnail',
        'monitor_invite_message', 'monitor_end_message',
        'product_name', 'product_price',
        'cooperation_fee', 'cooperation_fee_formula',
        'continuation_cooperation_fee', 'continuation_cooperation_fee_formula',
        'continuation_condition', 'course_settings_enabled', 'course_normal_name', 'course_normal_percentage',
        'course_selection_enabled',
        'referral_fee', 'campaign_unit_price',
        'initial_purchase_fee', 'recurring_purchase_fee', 'gross_profit',
        'continuation_rate', 'continuation_rate_calc_from', 'closing_date', 'payment_timing',
        'has_return_fee', 'return_method', 'return_fee',
        'collection_info',
        'collection_requirement', 'collection_available', 'collection_count_judgment',
        'target_gender_ratio', 'target_male_ratio', 'target_female_ratio',
        'capacity', 'solicitation_target', 'thumbnail',
        'application_start_at', 'application_end_at', 'created_by',
        'sort_order', 'is_visible',
        'application_image_enabled', 'report_image_enabled',
        'application_show_fields',
    ];

    protected function casts(): array
    {
        return [
            'application_start_at'   => 'date',
            'application_end_at'     => 'date',
            'continuation_rate_calc_from' => 'date',
            'application_show_fields' => 'array',
            'cancellation_visible'    => 'boolean',
            'cancellation_draft'      => 'boolean',
            'course_settings_enabled' => 'boolean',
            'course_selection_enabled' => 'boolean',
            'collection_available'    => 'boolean',
            'has_return_fee'          => 'boolean',
        ];
    }

    public function category()            { return $this->belongsTo(Category::class); }
    public function tags()                { return $this->belongsToMany(Tag::class); }
    public function applications()        { return $this->hasMany(Application::class); }
    public function dailySlots()          { return $this->hasMany(CampaignDailySlot::class)->orderBy('target_date'); }
    public function createdBy()           { return $this->belongsTo(Admin::class, 'created_by'); }
    public function approvalReflections() { return $this->hasMany(CampaignApprovalReflection::class); }
    public function bonuses()             { return $this->hasMany(CampaignBonus::class); }
    public function activeBonus()         { return $this->bonuses()->where('start_at', '<=', now())->where('end_at', '>=', now())->latest('start_at'); }
    public function formFields()          { return $this->belongsToMany(FormField::class, 'campaign_form_fields')->withPivot('sort_order')->orderByPivot('sort_order'); }
    public function duplicateProhibitedCampaigns() {
        return $this->belongsToMany(Campaign::class, 'campaign_duplicate_prohibitions', 'campaign_id', 'duplicate_campaign_id');
    }
    public function courses()             { return $this->hasMany(CampaignCourse::class)->orderBy('sort_order'); }

    // 継続率集計の起算日。案件個別に設定（募集条件変更等で過去分を除外したい場合）が
    // あればそちらを優先し、なければ全案件共通の起算日（2026-06-01、旧体制除外）を使う
    public function continuationRateCutoff(): string
    {
        $default = '2026-06-01';
        if (!$this->continuation_rate_calc_from) {
            return $default;
        }
        return $this->continuation_rate_calc_from->toDateString() > $default
            ? $this->continuation_rate_calc_from->toDateString()
            : $default;
    }

    // コース設定が有効な場合、通常案内％分の既定コスト＋各コースの初回/継続購入費×％の加重平均でモニターコストを算出。
    // 協力金（cooperation_fee）はコースごとに個別設定できる（CampaignCourse.cooperation_fee）が、
    // 協力金自体は従来通り案件共通分を1回だけ単純加算し、コース別オーバーライドは「案件共通との差額」だけを
    // そのコースの％で加重して加算する。オーバーライドが無ければ差額は常に0なので、本番の既存案件に
    // 実際にあった「通常％+各コース％の合計が100%になっていない」ケース（合計65%・合計0%の案件が実在した）でも
    // 旧ロジック（単純加算）の結果と完全に一致する。差額方式ではなく単純に(cost+coop)を%で加重する実装だと、
    // ％合計が100%からズレている既存案件だけ次回保存時にモニターコスト・粗利が意図せず変わってしまうため注意
    // 成果反映管理・売上請求管理での件数集計単位。コースごとに案件単価（campaign_unit_price）が
    // 設定されている場合のみ、その単価が通常コースと異なるコストとして扱えるよう案件名（コース名）で
    // 件数を分けて管理できるようにする（2026-12-30追加）。案件単価が空欄のコースは通常コースの単価を
    // 使うため分けず、通常コース分（course_idがnull、または単価未設定コースの応募）にまとめる。
    // 1件目は必ず通常コース分（course=null）で、単価override持ちのコースが無ければこれ1件のみ返す
    public function billingUnits(): \Illuminate\Support\Collection
    {
        $splitCourses = $this->course_settings_enabled
            ? $this->courses->filter(fn ($c) => $c->campaign_unit_price !== null)
            : collect();

        $units = collect([(object) [
            'course_id'    => null,
            'course'       => null,
            'label_suffix' => null,
            'unit_price'   => $this->campaign_unit_price ?? 0,
        ]]);

        foreach ($splitCourses as $course) {
            $units->push((object) [
                'course_id'    => $course->id,
                'course'       => $course,
                'label_suffix' => $course->name,
                'unit_price'   => $course->campaign_unit_price,
            ]);
        }

        return $units;
    }

    public function calculatedMonitorCost(): float
    {
        $referral = $this->referral_fee ?? 0;
        $coop = $this->cooperation_fee ?? 0;
        $normalCost = ($this->initial_purchase_fee ?? 0)
            + ($this->recurring_purchase_fee ?? 0) * (($this->continuation_rate ?? 0) / 100);

        // 初回解約返送費は継続しなかった場合（＝初回解約した場合）にのみ発生するコストなので、
        // 継続率の「裏側」の確率（1-継続率）を掛けた期待値として加算する
        if ($this->has_return_fee) {
            $normalCost += ($this->return_fee ?? 0) * (1 - ($this->continuation_rate ?? 0) / 100);
        }

        if ($this->course_settings_enabled && $this->courses->isNotEmpty()) {
            $weighted = $normalCost * (($this->course_normal_percentage ?? 0) / 100);
            $weighted += $this->courses->sum(function ($c) use ($coop) {
                $coopDelta = ($c->cooperation_fee ?? $coop) - $coop;
                return ($c->cost() + $coopDelta) * (($c->percentage ?? 0) / 100);
            });
            return $weighted + $coop + $referral;
        }

        return $normalCost + $coop + $referral;
    }

    // 締め日（closing_date）に応じて、指定した期間（$year/$month）に対応する完了日の集計範囲を返す。
    // 20日/25日締めは「前月の締め日翌日〜今月の締め日」を今月分として扱う（月末締め・未設定は暦月そのまま）。
    // 成果反映管理（ApprovalReflectionController）・売上請求管理（BillingController）の両方で使うため、
    // 締め日関連ロジックは必ずここに集約する（片方だけ直して食い違うバグを防ぐため）
    public function closingWindow(int $year, int $month): array
    {
        $monthStart = Carbon::createFromDate($year, $month, 1);

        return match ($this->closing_date) {
            '20日' => [
                $monthStart->copy()->subMonthNoOverflow()->day(21)->startOfDay(),
                $monthStart->copy()->day(20)->endOfDay(),
            ],
            '25日' => [
                $monthStart->copy()->subMonthNoOverflow()->day(26)->startOfDay(),
                $monthStart->copy()->day(25)->endOfDay(),
            ],
            default => [
                $monthStart->copy()->startOfDay(),
                $monthStart->copy()->endOfMonth()->endOfDay(),
            ],
        };
    }

    // closingWindow()の終了日時そのもの（＝この期間の締め日）。今日がこれを過ぎていれば
    // この期間の実績は確定済みとみなせる
    public function closingDateForPeriod(int $year, int $month): Carbon
    {
        [, $end] = $this->closingWindow($year, $month);

        return $end;
    }

    // 完了日（$y/$m/$d）が締め日（$closingDate）基準でどの期間（年月）に属するかを返す。
    // closingWindow()と表裏の関係にあり、ロジックは必ず一致させること
    public static function shiftedPeriod(?string $closingDate, int $y, int $m, int $d): array
    {
        $cutoff = match ($closingDate) {
            '20日' => 20,
            '25日' => 25,
            default => null,
        };

        if ($cutoff === null || $d <= $cutoff) {
            return [$y, $m];
        }

        $next = Carbon::createFromDate($y, $m, 1)->addMonthNoOverflow();

        return [$next->year, $next->month];
    }

    // 継続前提（'2回前提'/'3回前提'）商品の合計購入回数。継続前提でなければnull
    public function continuationRoundCount(): ?int
    {
        return match ($this->continuation_condition) {
            '2回前提' => 2,
            '3回前提' => 3,
            default   => null,
        };
    }

    public function getTypeLabel(): string
    {
        return match($this->campaign_type) {
            'experience' => '体験モニター',
            'product'    => '商品モニター',
            'pr'         => 'PRモニター',
            'recovery'   => '回収サービス',
            default      => $this->campaign_type,
        };
    }

    public function getStatusLabel(): string
    {
        return match($this->status) {
            'draft'             => '下書き',
            'published'         => '公開中',
            'paused'            => '募集停止',
            'proposal_stopped'  => '打診ストップ',
            'closed'            => '案内終了',
            default     => $this->status,
        };
    }

    // 「解約方法管理」機能（案件編集とは別画面）で使う項目が1つでも入力されているか
    public function hasCancellationInfo(): bool
    {
        return filled($this->cancellation_method)
            || filled($this->cancellation_phone)
            || filled($this->cancellation_hours)
            || filled($this->cancellation_mypage_url)
            || filled($this->cancellation_inquiry_form_url)
            || filled($this->cancellation_email);
    }

    public function getPrMediaLabel(): string
    {
        return match($this->pr_media) {
            'AD'      => 'AD',
            'IF'      => 'IF',
            'LINE'    => 'LINE',
            'monitor' => 'モニター',
            default   => $this->pr_media ?? '-',
        };
    }

    // メッセージテンプレートの{{変数}}を実際の値に置換
    public function resolveTemplate(string $template): string
    {
        return str_replace(
            ['{{商品名}}', '{{初回購入費}}', '{{モニター協力金}}', '{{解約について}}', '{{モニター案内文}}', '{{リンク}}', '{{コース名}}'],
            [
                $this->title ?? '',
                $this->initial_purchase_fee ? number_format($this->initial_purchase_fee) . '円' : '',
                number_format($this->cooperation_fee) . 'P',
                $this->cancellation_info ?? '',
                $this->monitor_guide ?? '',
                $this->link ?? '',
                $this->course_normal_name ?? '',
            ],
            $template
        );
    }

    // フォーミュラから数値合計を返す（"3000+500" → 3500, "500" → 500）
    public static function parseCooperationFormula(string $formula): int
    {
        if (str_contains($formula, '+')) {
            return array_sum(array_map('intval', explode('+', $formula)));
        }
        return (int) $formula;
    }

    // 協力金の "extra" 部分（フォーミュラの + 以降）を返す
    public function getCooperationExtraAttribute(): ?int
    {
        if (!$this->cooperation_fee_formula || !str_contains($this->cooperation_fee_formula, '+')) {
            return null;
        }
        $parts = explode('+', $this->cooperation_fee_formula);
        return (int) trim(end($parts));
    }

    public function getContinuationCooperationExtraAttribute(): ?int
    {
        if (!$this->continuation_cooperation_fee_formula || !str_contains($this->continuation_cooperation_fee_formula, '+')) {
            return null;
        }
        $parts = explode('+', $this->continuation_cooperation_fee_formula);
        return (int) trim(end($parts));
    }

    // 商品金額 = 初回購入費 + 継続購入費 × 継続率
    public function getProductCostAttribute(): int
    {
        $initial  = (int)($this->initial_purchase_fee ?? 0);
        $cont     = (int)($this->recurring_purchase_fee ?? 0);
        $rate     = (float)($this->continuation_rate ?? 0) / 100;
        return $initial + (int)($cont * $rate);
    }
}
