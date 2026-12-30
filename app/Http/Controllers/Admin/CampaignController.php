<?php

namespace App\Http\Controllers\Admin;

use App\Http\Controllers\Controller;
use App\Models\Campaign;
use App\Models\Category;
use App\Models\Tag;
use App\Services\CampaignClosureService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\View\View;

class CampaignController extends Controller
{
    public function index(Request $request): View
    {
        $status = $request->input('status', 'published');

        $query = Campaign::with('category')
            ->withCount([
                'applications as applications_total_count',
                'applications as applications_pending_count' => fn ($q) => $q->where('status', 'pending'),
                'applications as applications_completed_count' => fn ($q) => $q->whereIn('status', ['completed', 'reported', 'approved', 'point_granted']),
            ])
            ->orderBy('sort_order')->orderBy('id')
            ->where('status', $status);

        if ($request->filled('campaign_type')) {
            $query->where('campaign_type', $request->campaign_type);
        }
        if ($request->filled('pr_media')) {
            $query->where('pr_media', $request->pr_media);
        }
        if ($request->filled('q')) {
            $query->where('title', 'like', '%' . $request->q . '%');
        }

        $campaigns = $query->paginate(50)->withQueryString();

        $statusCounts = Campaign::selectRaw('status, count(*) as count')
            ->groupBy('status')
            ->pluck('count', 'status');

        return view('admin.campaigns.index', compact('campaigns', 'status', 'statusCounts'));
    }

    public function create(): View
    {
        $categories = Category::orderBy('name')->get();
        $tags = Tag::orderBy('name')->get();
        return view('admin.campaigns.create', compact('categories', 'tags'));
    }

    public function store(Request $request): RedirectResponse
    {
        $validated = $request->validate($this->rules());
        $validated['created_by'] = Auth::guard('web')->id();

        if ($request->hasFile('thumbnail')) {
            $validated['thumbnail'] = $request->file('thumbnail')->store('campaigns', 'public');
        }
        if ($request->hasFile('monitor_video')) {
            $validated['monitor_video'] = $request->file('monitor_video')->store('campaigns/videos', 'public');
        }
        if ($request->hasFile('monitor_video_thumbnail')) {
            $validated['monitor_video_thumbnail'] = $request->file('monitor_video_thumbnail')->store('campaigns/video_thumbnails', 'public');
        }

        $courses = $validated['courses'] ?? [];
        unset($validated['courses']);
        $validated['course_settings_enabled']  = ($validated['course_settings_enabled'] ?? '0') === '1';
        $validated['course_selection_enabled'] = ($validated['course_selection_enabled'] ?? '0') === '1';
        $validated['collection_available']     = ($validated['collection_available'] ?? '1') === '1';
        $validated['has_return_fee']           = ($validated['has_return_fee'] ?? '0') === '1';

        $duplicateCampaignIds = $validated['duplicate_campaign_ids'] ?? [];
        unset($validated['duplicate_campaign_ids']);

        $this->applyCooperationFormula($validated, $request);
        $campaign = Campaign::create($validated);
        $campaign->tags()->sync($validated['tags'] ?? []);
        $this->syncCourses($campaign, $courses);
        $this->syncDuplicateProhibitions($campaign, $duplicateCampaignIds);
        $this->recalculateGrossProfit($campaign);

        return redirect()->route('admin.campaigns.index')->with('success', '案件を登録しました。');
    }

    public function show(Campaign $campaign): View
    {
        $campaign->load('category', 'tags');
        return view('admin.campaigns.show', compact('campaign'));
    }

    public function edit(Campaign $campaign): View
    {
        $categories = Category::orderBy('name')->get();
        $tags = Tag::orderBy('name')->get();
        $campaign->load('tags', 'formFields', 'courses', 'duplicateProhibitedCampaigns');
        return view('admin.campaigns.edit', compact('campaign', 'categories', 'tags'));
    }

    // 案件名で検索（重複禁止商品の候補表示用）
    public function search(Request $request): JsonResponse
    {
        $request->validate(['name' => 'required|string|min:1']);

        $campaigns = Campaign::where('title', 'like', '%' . $request->name . '%')
            ->when($request->filled('exclude_id'), fn($q) => $q->where('id', '!=', $request->exclude_id))
            ->orderBy('title')
            ->limit(20)
            ->get(['id', 'title']);

        return response()->json($campaigns);
    }

    public function update(Request $request, Campaign $campaign): RedirectResponse
    {
        $validated = $request->validate($this->rules());

        if ($request->hasFile('thumbnail')) {
            if ($campaign->thumbnail) {
                \Illuminate\Support\Facades\Storage::disk('public')->delete($campaign->thumbnail);
            }
            $validated['thumbnail'] = $request->file('thumbnail')->store('campaigns', 'public');
        }
        if ($request->hasFile('monitor_video')) {
            if ($campaign->monitor_video) {
                \Illuminate\Support\Facades\Storage::disk('public')->delete($campaign->monitor_video);
            }
            $validated['monitor_video'] = $request->file('monitor_video')->store('campaigns/videos', 'public');
        }
        if ($request->hasFile('monitor_video_thumbnail')) {
            if ($campaign->monitor_video_thumbnail) {
                \Illuminate\Support\Facades\Storage::disk('public')->delete($campaign->monitor_video_thumbnail);
            }
            $validated['monitor_video_thumbnail'] = $request->file('monitor_video_thumbnail')->store('campaigns/video_thumbnails', 'public');
        }

        $validated['capacity'] = $request->filled('capacity') ? (int) $request->capacity : null;

        $courses = $validated['courses'] ?? [];
        unset($validated['courses']);
        $validated['course_settings_enabled']  = ($validated['course_settings_enabled'] ?? '0') === '1';
        $validated['course_selection_enabled'] = ($validated['course_selection_enabled'] ?? '0') === '1';
        $validated['collection_available']     = ($validated['collection_available'] ?? '1') === '1';
        $validated['has_return_fee']           = ($validated['has_return_fee'] ?? '0') === '1';

        $duplicateCampaignIds = $validated['duplicate_campaign_ids'] ?? [];
        unset($validated['duplicate_campaign_ids']);

        $this->applyCooperationFormula($validated, $request);

        $campaign->update($validated);
        $campaign->tags()->sync($validated['tags'] ?? []);
        $this->syncCourses($campaign, $courses);
        $this->syncDuplicateProhibitions($campaign, $duplicateCampaignIds);
        $this->recalculateGrossProfit($campaign);

        return redirect()->route('admin.campaigns.index')->with('success', '案件を更新しました。');
    }

    // 既存コースはid一致で更新し、削除された行だけ消す（全削除→再作成だと
    // applications.course_id が nullOnDelete で毎回nullに巻き戻ってしまうバグがあったため）
    private function syncCourses(Campaign $campaign, array $courses): void
    {
        $existingIds = $campaign->courses()->pluck('id')->all();
        $keepIds = [];

        foreach ($courses as $i => $row) {
            if (empty($row['name'])) continue;
            // 継続前提（継続が確定している）と継続判定の有無（単発コースで実際に継続するか確認・追跡するか）は
            // 全く別の概念。継続判定は単発コース側にのみ持たせる
            $isSingle = ($row['course_type'] ?? '単発') === '単発';
            $isContinuationPremised = !$isSingle;
            $judgmentEnabled = $isSingle && (string) ($row['continuation_judgment_enabled'] ?? '0') === '1';
            // 継続前提（確定、2〜6回）・単発+継続判定有（未確定、目標継続率で期待値化、2〜6回）
            // どちらも回数・継続購入費を使う（2026-12-11: 継続前提の上限を3回から4回に拡張、2026-12-24: さらに6回に拡張）
            $usesContinuationFees = $isContinuationPremised || $judgmentEnabled;
            $count = (int) ($row['continuation_count'] ?? 0);

            $attrs = [
                'name'                 => $row['name'],
                'initial_purchase_fee' => $row['initial_purchase_fee'] ?? 0,
                'course_type'          => $row['course_type'] ?? '単発',
                'continuation_count'   => $usesContinuationFees ? ($row['continuation_count'] ?? null) : null,
                'continuation_judgment_enabled' => $judgmentEnabled,
                'continuation_rate'    => $judgmentEnabled ? ($row['continuation_rate'] ?? null) : null,
                'continuation_fee_2'   => $usesContinuationFees ? ($row['continuation_fee_2'] ?? 0) : null,
                'continuation_fee_3'   => ($usesContinuationFees && $count >= 3) ? ($row['continuation_fee_3'] ?? 0) : null,
                'continuation_fee_4'   => ($usesContinuationFees && $count >= 4) ? ($row['continuation_fee_4'] ?? 0) : null,
                'continuation_fee_5'   => ($usesContinuationFees && $count >= 5) ? ($row['continuation_fee_5'] ?? 0) : null,
                'continuation_fee_6'   => ($usesContinuationFees && $count >= 6) ? ($row['continuation_fee_6'] ?? 0) : null,
                // 空欄=案件共通の協力金/継続協力金を使う（0円を明示的に設定したい場合と区別するためnullのまま保持）
                'cooperation_fee'              => filled($row['cooperation_fee'] ?? null) ? (int) $row['cooperation_fee'] : null,
                'continuation_cooperation_fee' => filled($row['continuation_cooperation_fee'] ?? null) ? (int) $row['continuation_cooperation_fee'] : null,
                // 空欄=通常コースの案件単価を使う（成果反映管理・売上請求管理での件数分けはこの値が
                // 入っているコースのみ対象。nullのまま保持し、0円との区別を可能にする）
                'campaign_unit_price'  => filled($row['campaign_unit_price'] ?? null) ? (int) $row['campaign_unit_price'] : null,
                'percentage'           => $row['percentage'] ?? 0,
                'invite_message'       => $row['invite_message'] ?? null,
                'sort_order'           => $i,
            ];

            $id = $row['id'] ?? null;
            if ($id && in_array((int) $id, $existingIds, true)) {
                $campaign->courses()->where('id', $id)->update($attrs);
                $keepIds[] = (int) $id;
            } else {
                $created = $campaign->courses()->create($attrs);
                $keepIds[] = $created->id;
            }
        }

        $campaign->courses()->whereNotIn('id', $keepIds)->delete();
    }

    // 重複禁止商品: どちらの案件を編集しても同じ関係が見えるよう双方向に同期する
    private function syncDuplicateProhibitions(Campaign $campaign, array $ids): void
    {
        $ids = array_values(array_unique(array_filter($ids, fn($id) => (int) $id !== $campaign->id)));
        $old = $campaign->duplicateProhibitedCampaigns()->pluck('campaigns.id')->all();

        $campaign->duplicateProhibitedCampaigns()->sync($ids);

        foreach (array_diff($ids, $old) as $otherId) {
            Campaign::find($otherId)?->duplicateProhibitedCampaigns()->syncWithoutDetaching([$campaign->id]);
        }
        foreach (array_diff($old, $ids) as $otherId) {
            Campaign::find($otherId)?->duplicateProhibitedCampaigns()->detach($campaign->id);
        }
    }

    // 粗利はJSのリアルタイム計算に依存すると保存タイミング次第でズレるため、
    // コース保存後にモニターコストをサーバー側で再計算して確定させる
    private function recalculateGrossProfit(Campaign $campaign): void
    {
        $campaign->load('courses');
        $campaign->update([
            'gross_profit' => (int) round(($campaign->campaign_unit_price ?? 0) - $campaign->calculatedMonitorCost()),
        ]);
    }

    public function updateStatus(Request $request, Campaign $campaign, CampaignClosureService $closureService): RedirectResponse
    {
        $request->validate(['status' => 'required|in:published,paused,proposal_stopped,closed,draft']);

        $wasClosed = $campaign->status === 'closed';
        $campaign->update(['status' => $request->status]);

        if ($request->status === 'closed' && !$wasClosed) {
            $closureService->handleClosure($campaign, Auth::guard('web')->id());
        }

        return back()->with('success', 'ステータスを更新しました。');
    }

    public function destroy(Campaign $campaign): RedirectResponse
    {
        $campaign->delete();
        return redirect()->route('admin.campaigns.index')->with('success', '案件を削除しました。');
    }

    public function duplicate(Campaign $campaign): RedirectResponse
    {
        $new = $campaign->replicate();
        $new->title      = $campaign->title . '（コピー）';
        $new->status     = 'draft';
        $new->sort_order = Campaign::max('sort_order') + 1;

        // replicate()はファイルパスの文字列だけをコピーし実ファイルは複製しないため、
        // このままだと複製元・複製先が同じファイルを参照してしまう。
        // 片方の画像/動画を差し替えた際に旧ファイルが削除され、もう片方も再生できなくなるバグがあったため、
        // 複製時に実ファイルも独立してコピーする
        foreach (['thumbnail', 'monitor_video', 'monitor_video_thumbnail'] as $field) {
            if ($campaign->$field) {
                $new->$field = $this->duplicateStoredFile($campaign->$field);
            }
        }

        $new->save();
        $new->tags()->sync($campaign->tags->pluck('id'));

        // course_settings_enabled等のCampaign側フラグはreplicate()で複製されるが、
        // コース本体（campaign_coursesテーブルの行、別テーブルのhasMany）はreplicate()では
        // コピーされないため、個別に複製する（2026-10-10発覚・修正）
        foreach ($campaign->courses as $course) {
            $newCourse = $course->replicate();
            $newCourse->campaign_id = $new->id;
            $newCourse->save();
        }

        return redirect()->route('admin.campaigns.edit', $new)->with('success', '案件を複製しました。');
    }

    private function duplicateStoredFile(string $path): ?string
    {
        $disk = \Illuminate\Support\Facades\Storage::disk('public');
        if (!$disk->exists($path)) {
            return $path;
        }

        $newPath = dirname($path) . '/' . \Illuminate\Support\Str::random(40) . '.' . pathinfo($path, PATHINFO_EXTENSION);
        $disk->copy($path, $newPath);

        return $newPath;
    }

    public function toggleVisible(Campaign $campaign): RedirectResponse
    {
        $campaign->update(['is_visible' => !$campaign->is_visible]);
        return back()->with('success', '表示設定を変更しました。');
    }

    public function syncFormFields(Request $request, Campaign $campaign): RedirectResponse
    {
        $fieldIds = $request->input('form_field_ids', []);
        $sync = [];
        foreach ($fieldIds as $order => $id) {
            $sync[$id] = ['sort_order' => $order];
        }
        $campaign->formFields()->sync($sync);
        return back()->with('success', '応募フォームフィールドを更新しました。');
    }

    public function reorder(Request $request): JsonResponse
    {
        $validated = $request->validate(['ids' => 'required|array', 'ids.*' => 'integer']);
        $ids = $validated['ids'];

        foreach ($ids as $order => $id) {
            Campaign::where('id', $id)->update(['sort_order' => $order]);
        }

        // リストにない案件は末尾に
        $offset = count($ids);
        Campaign::whereNotIn('id', $ids)->orderBy('sort_order')->get()
            ->each(fn($c, $i) => $c->update(['sort_order' => $offset + $i]));

        return response()->json(['ok' => true]);
    }

    private function applyCooperationFormula(array &$validated, $request): void
    {
        // 初回協力金: 空欄 or 数値
        $raw = trim($request->input('cooperation_fee', ''));
        if ($raw !== '') {
            $extra = (int) $raw;
            $validated['cooperation_fee']         = $extra;
            $validated['cooperation_fee_formula'] = '初回購入費+' . $extra . '円';
        } else {
            $validated['cooperation_fee']         = null;
            $validated['cooperation_fee_formula'] = null;
        }

        // 継続協力金: 空欄 or 数値
        $rawCont = trim($request->input('continuation_cooperation_fee', ''));
        if ($rawCont !== '') {
            $extraCont = (int) $rawCont;
            $validated['continuation_cooperation_fee']         = $extraCont;
            $validated['continuation_cooperation_fee_formula'] = '継続購入費+' . $extraCont . '円';
        } else {
            $validated['continuation_cooperation_fee']         = null;
            $validated['continuation_cooperation_fee_formula'] = null;
        }

        // 粗利を自動計算して保存
        $initial   = (float) ($validated['initial_purchase_fee']   ?? 0);
        $recurring = (float) ($validated['recurring_purchase_fee'] ?? 0);
        $rate      = (float) ($validated['continuation_rate']      ?? 0);
        $coop      = (float) ($validated['cooperation_fee']        ?? 0);
        $referral  = (float) ($validated['referral_fee']           ?? 0);
        $unitPrice = (float) ($validated['campaign_unit_price']    ?? 0);
        $monitorCost = $initial + $recurring * ($rate / 100) + $coop + $referral;
        $validated['gross_profit'] = (int) round($unitPrice - $monitorCost);
    }

    private function rules(): array
    {
        return [
            'title'                  => 'required|string|max:255',
            'campaign_type'          => 'required|in:experience,product,pr',
            'status'                 => 'required|in:draft,published,paused,proposal_stopped,closed',
            'category_id'            => 'nullable|exists:categories,id',
            'pr_media'               => 'nullable|in:AD,IF,LINE,monitor',
            'description'            => 'nullable|string',
            'requirements'           => 'nullable|string',
            'notes'                  => 'nullable|string',
            'cancellation_info'      => 'nullable|string',
            'monitor_guide'          => 'nullable|string',
            'link'                   => 'nullable|url|max:500',
            'monitor_invite_message' => 'nullable|string',
            'monitor_end_message'    => 'nullable|string',
            'monitor_video'           => 'nullable|mimes:mp4,mov,avi,webm|max:204800',
            'monitor_video_thumbnail' => 'nullable|image|max:5120',
            'product_name'           => 'nullable|string|max:255',
            'product_price'          => 'nullable|integer|min:0',
            'cooperation_fee'              => 'nullable|integer|min:0',
            'continuation_cooperation_fee' => 'nullable|integer|min:0',
            'referral_fee'           => 'required|integer|in:0,500,1000',
            'campaign_unit_price'    => 'nullable|integer|min:0',
            'initial_purchase_fee'   => 'nullable|integer|min:0',
            'recurring_purchase_fee' => 'nullable|integer|min:0',
            'gross_profit'           => 'nullable|integer',
            'continuation_rate'      => 'nullable|numeric|min:0|max:100',
            'continuation_rate_calc_from' => 'nullable|date',
            'has_return_fee'         => 'nullable|in:0,1',
            'return_method'          => 'nullable|string|max:255',
            'return_fee'             => 'nullable|integer|min:0',
            'continuation_condition' => 'nullable|in:2回前提,3回前提',
            'course_settings_enabled'          => 'nullable|in:0,1',
            'course_normal_name'               => 'nullable|string|max:255',
            'course_normal_percentage'         => 'nullable|numeric|min:0|max:100',
            'course_selection_enabled'         => 'nullable|in:0,1',
            'courses'                          => 'nullable|array',
            'courses.*.id'                     => 'nullable|integer',
            'courses.*.name'                   => 'nullable|string|max:255',
            'courses.*.initial_purchase_fee'   => 'nullable|integer|min:0',
            'courses.*.course_type'            => 'nullable|in:単発,継続前提',
            'courses.*.continuation_count'     => 'nullable|in:2,3,4,5,6',
            'courses.*.continuation_judgment_enabled' => 'nullable|boolean',
            'courses.*.continuation_rate'      => 'nullable|numeric|min:0|max:100',
            'courses.*.continuation_fee_2'     => 'nullable|integer|min:0',
            'courses.*.continuation_fee_3'     => 'nullable|integer|min:0',
            'courses.*.continuation_fee_4'     => 'nullable|integer|min:0',
            'courses.*.continuation_fee_5'     => 'nullable|integer|min:0',
            'courses.*.continuation_fee_6'     => 'nullable|integer|min:0',
            'courses.*.cooperation_fee'               => 'nullable|integer|min:0',
            'courses.*.continuation_cooperation_fee'  => 'nullable|integer|min:0',
            'courses.*.campaign_unit_price'            => 'nullable|integer|min:0',
            'courses.*.percentage'             => 'nullable|numeric|min:0|max:100',
            'courses.*.invite_message'         => 'nullable|string',
            'collection_requirement'    => 'nullable|in:回収必須,回収不要',
            'collection_available'      => 'nullable|in:0,1',
            'collection_count_judgment' => 'nullable|integer|in:1,2,3',
            'closing_date'           => 'nullable|in:20日,25日,月末',
            'payment_timing'         => 'nullable|in:翌月末,翌々月末',
            'target_gender_ratio'    => 'nullable|string|max:50',
            'target_male_ratio'      => 'nullable|integer|min:0|max:100',
            'target_female_ratio'    => 'nullable|integer|min:0|max:100',
            'capacity'               => 'nullable|integer|min:1',
            'solicitation_target'    => 'nullable|integer|min:0',
            'application_start_at'   => 'nullable|date',
            'application_end_at'     => 'nullable|date|after_or_equal:application_start_at',
            'tags'                   => 'nullable|array',
            'tags.*'                 => 'exists:tags,id',
            'duplicate_campaign_ids'   => 'nullable|array',
            'duplicate_campaign_ids.*' => 'exists:campaigns,id',
            'thumbnail'              => 'nullable|image|max:5120',
        ];
    }
}
