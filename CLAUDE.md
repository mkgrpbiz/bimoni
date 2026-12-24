# BIMONI 開発メモ

## プロジェクト概要
美容モニターキャンペーン管理システム。代理店が招待コードでユーザーを集め、ユーザーがモニター案件に応募・報告する。

## 技術スタック
- **フレームワーク**: Laravel 11 (Blade, Eloquent)
- **認証**: LINE LIFF（会員）/ セッション（管理画面・ポータル）
- **ローカル環境**: Laragon (`C:\laragon\www\bimoni`)
- **本番/STG**: Xserver (`sv16576`)

---

## サーバー・デプロイ

### SSH接続
```bash
ssh -i "$env:USERPROFILE\.ssh\xserver.key" -p 10022 mkgrp@sv16576.xserver.jp
```

### デプロイ手順（STG）
自動デプロイは廃止（GitHub Actionsのワークフローは削除済み）。mainにpushしたあと、毎回SSHで手動デプロイが必要：
```bash
cd /home/mkgrp/bimoni
git pull
php8.3 artisan migrate --force
php8.3 artisan view:clear
php8.3 artisan route:clear
```
> STGのURL: `https://stg.bimoni.online` / DB: `mkgrp_bimonistg` / LINE公式: `@204zmull`
> STGのcronは `schedule:run` を毎分実行。`proposals:auto-cancel`（5分ごと）と `line:send-messages`（毎分）が動く。

### デプロイ手順（本番）
```bash
cd /home/mkgrp/bimoni_prod
git pull
php8.3 artisan migrate --force
php8.3 artisan view:clear
php8.3 artisan route:clear
```
> 本番URL: `https://app.bimoni.online` / DB: `mkgrp_bimoni` / LINE公式: `@367styyv`
> 本番cronも同様に `schedule:run` を毎分実行。

> **注意**: サーバーのデフォルトPHPは8.0。必ず `php8.3` を使う。

### DBバックアップ
Xserver側にDB自動バックアップの設定がなく、コース機能のバグでデータが消えた際に復元手段が一切なかった教訓から追加（2026-07-28）。
- 毎日4:10に `/home/mkgrp/db_backups/backup.sh` がcron実行され、STG・本番両方を`mysqldump | gzip`で `/home/mkgrp/db_backups/{stg,prod}_YYYYmmdd.sql.gz` に保存
- 30日以上前のファイルは自動削除（`find -mtime +30 -delete`）
- 手動実行: `ssh ... "/bin/bash /home/mkgrp/db_backups/backup.sh"`
> **STGと本番のLINEチャンネル・トークンは絶対に混ぜない**（チャンネルが別々）

### Git（ローカル）
```powershell
& "C:\laragon\bin\git\cmd\git.exe" add -A
& "C:\laragon\bin\git\cmd\git.exe" commit -m "メッセージ"
& "C:\laragon\bin\git\cmd\git.exe" push origin main
```
> Laragonのgitはシステムパスに入っていないのでフルパス指定が必要。

---

## 主要モデル・DB設計

### User
- `bimoni_user_id`: 独自ID（例: BMN010001）。BMN + 6桁、10001スタート、登録順自動採番
- `referred_by_code`: 登録時に使った招待コード（どのコードから来たか）
- `referral_code` は**廃止**。ユーザー個人の紹介コードは存在しない
- `imported_from`: `'spreadsheet'`（CSVインポート）/ `'new'`（LINE通常登録）
- `transfer_registered_at`: 引き継ぎ登録フロー（`member.transfer`）を経由して登録した日時
- `new_register_confirmed_at`: 通常新規登録ユーザーを管理画面で「確定済み」にした日時

### Agent（代理店）
- 親子構造（`parent_id`）。親は子を複数持てる
- `getAllCodeStrings()`: 自分＋子の全コード文字列を返す
- `portalUrl()`: ポータルログインURL

### AgentReferralCode（招待コード）
- 代理店に紐づく招待コード（1代理店複数持てる）
- 登録者がいない場合のみ削除可能

### ReferralPaymentStatus
- 月次の紹介報酬支払い状況を管理

### CollectionReport（回収報告）
- `cooperation_fee`: 自動計算（`calcFee($itemCount, $shippingFee)`: **5個以上は 800円×商品数＋送料**、4個以下は 800円×商品数のみ（送料なし））
- `tracking_number`: 追跡番号（重複スキップキー）
- `box_image` / `label_image`: 添付画像パス（null許容）
- `estimated_arrival_date`: 到着予定日（null許容、`?->format()` でnull安全に）
- `adjustment_amount`: 金額修正。**実際の合計金額は必ず `totalFee()`（`cooperation_fee + adjustment_amount`）経由で参照する**（協力金管理の集計・CSV/全銀エクスポート・ダッシュボードKPI・会員マイページの支払予定額・回収管理一覧など）。過去に`cooperation_fee`を直接`sum()`していた箇所が複数あり、金額修正が一切反映されない不具合があった

### MonitorReport
- `purchase_type`: ENUM('initial', 'continuation', 'other')
- `bonus_amount`: nullable unsignedInteger。キャンペーン列の金額（インポート時）またはapplication.bonus_amountからコピー（会員報告時）
- `purchase_amount`: 実際にかかったモニター経費
- 協力金の表示・計算: `purchase_amount + (cooperation_fee or continuation_cooperation_fee) + bonus_amount`
- **継続報告（`purchase_type='continuation'`）の協力金は必ず `campaign.continuation_cooperation_fee` を使う**（`cooperation_fee` を使うと初回金額になるバグ）

### Campaign
- **`status`**: ENUM('draft'下書き, 'published'公開中, 'paused'募集停止, 'proposal_stopped'打診ストップ, 'closed'案内終了)。`proposal_stopped`は2026-10-23追加、`paused`と`closed`の間の状態
  - **「打診ストップ」の意味**: 募集停止（新規応募受付停止）はしてるけど、既存の待機中応募への打診（案内）は続けてる状態から、さらに打診自体も一時止めたい時に使う。案内終了（完全終了）とは違い、応募・報告等の進捗管理は継続する
  - `ApplicationController::buildUnderAlerts()`（当日/翌日未達成打診アラート）と`campaignIndex()`内の重複実装（翌日未達成）は`whereIn('status', ['published', 'paused'])`のままで`proposal_stopped`を含めていない＝**自動的に未達成アラートから除外される**（除外のために何かを書いたわけではなく、対象リストに加えなかっただけ）。`continuationRateAlerts()`（未達成目標継続率）も同様に対象外
  - `admin/applications`・`admin/campaigns`の案件ステータスタブ（`campaign_index.blade.php`にも同じタブが重複実装されているため**3箇所**: `campaigns/index.blade.php`・`applications/index.blade.php`・`applications/campaign_index.blade.php`）には追加済みなので、打診ストップ中でも応募の進捗（打診中・予約中・実施確認中など）は`admin/applications`から引き続き閲覧できる
  - 打診再開は`published`（公開中）に手動で戻すだけ。特別な復帰処理は無い
  - `CampaignController::updateStatus()`のバリデーション（`in:published,paused,proposal_stopped,closed,draft`）と`rules()`（`in:draft,published,paused,proposal_stopped,closed`）の両方に追加済み。DBは`ALTER TABLE ... ENUM(...)`で拡張（`2026_10_23_120000_add_proposal_stopped_to_campaigns_status.php`）
  - 広告代理店共有ポータル（`ad_agency_share`）・`admin/daily-slots`一覧のタブには意図的に追加していない（内部運用の概念のため外部向け・日別目標管理までは広げなかった）
- `collection_requirement`: ENUM('回収必須', '回収不要') nullable（旧称「回収前提」。2026-07-14に「前提」という表現が分かりにくいため「必須」に改称、マイグレーションで既存データも一括変換済み）
  - 条件チェックは必ず `=== '回収必須'`（truthy判定だと'回収不要'でも引っかかる）
  - 回収必須の場合、応募フォームに警告メッセージ表示
- `collection_info`: DBカラムは残存しているがフォーム・会員ページからは削除済み（未使用）
- **解約方法管理（`admin/cancellation-settings`、案件編集とは別画面）**: `cancellation_method`（自由記述）/`cancellation_phone`/`cancellation_hours`/`cancellation_mypage_url`/`cancellation_inquiry_form_url`（お問い合わせフォームURL、2026-09-11追加）/`cancellation_email`の6項目。1つでも入力があれば`Campaign::hasCancellationInfo()`がtrueになり、`cancellation_visible`かつ`cancellation_draft=false`の場合に会員向け解約方法一覧（`member/cancellations`）に表示される。AI OFFICE連携の下書き作成・全体テンプレートclone対象フィールド（`AiOfficeCampaignDraftController`/`AiOfficeCampaignReadController::CLONEABLE_FIELDS`）にも含まれるため、**新しい解約関連フィールドを追加する時はこの6箇所すべてに反映すること**: ①マイグレーション ②`Campaign.$fillable` ③`hasCancellationInfo()` ④`CancellationSettingController::update()`のバリデーション ⑤管理画面編集フォーム・一覧 ⑥会員向け表示。加えてAI OFFICE側の`App\Support\CampaignFieldDefinitions::keys()`（別リポジトリ、手動同期が必要）
  - `{{解約について}}` LINEテンプレートは別カラムの`cancellation_info`（案件編集フォームの方）を使う。この6項目とは無関係
- LINE自動送信設定（`monitor_invite_message` / `monitor_end_message`）は案件ごとに設定。新規案件は既存案件を複製して作成する想定（デフォルト機能は廃止）
- **案件複製（`CampaignController::duplicate()`）は`thumbnail`/`monitor_video`/`monitor_video_thumbnail`の実ファイルもコピーする**（2026-09-02修正）。以前は`replicate()`でDBのファイルパス文字列だけがコピーされ複製元・複製先が同じ実ファイルを参照する状態になっており、どちらかの画像/動画を差し替えると更新処理が「旧ファイル削除」を行うためもう片方の案件でも再生・表示できなくなるバグがあった（「新規案件は複製して作成」が標準フローのため頻発していた）
- **案件複製は`CampaignCourse`（コース指定設定の各行）も個別にコピーする**（2026-10-10修正）。`replicate()`はCampaign本体のカラム（`course_settings_enabled`等）はコピーするが、別テーブルのhasMany関係である`campaign_courses`の行自体はreplicate()の対象外で複製されていなかった（コース設定が「有」のまま中身が空になるバグ）。`duplicate()`内で複製元の`$campaign->courses`を1件ずつ`replicate()`し、新しい`campaign_id`を割り当てて保存する
- `continuation_condition`: ENUM('2回前提', '3回前提') nullable。継続前提の商品用。設定すると会員応募フォームの継続希望確認欄を非表示にし、応募時点で`continuation_wish='希望'` + `continuation_response='possible'` + `continuation_responded_at=now()`を自動セット（バッジ表示は「OK」になる。`continuation_response`が`continuation_wish`より優先されるため）
  - `Campaign::continuationRoundCount()`: '2回前提'→2, '3回前提'→3, それ以外はnullを返すヘルパー
  - **`MonitorReport.continuation_round`（2026-09-07追加、STGのみ・本番未リリース）**: 継続前提商品の「何回目の継続購入か」（2 or 3、nullable）。継続前提でない商品・初回報告・その他報告は常にnull。会員報告フォームの継続選択欄と管理画面「応募と紐付け」（`admin/reports/{report}`）の両方で、継続前提商品は「商品名/2回目」「商品名/3回目」を個別候補として表示し、`(application_id, purchase_type, continuation_round)`の組み合わせで回ごとに独立して重複チェック・報告済み判定を行う（`Member\ReportController::create()`/`store()`, `Admin\ReportController::show()`/`linkApplication()`）
    - 協力金（`continuation_cooperation_fee`）は回によらず共通の1本のみ（2回目・3回目で金額を分ける仕組みはない。分けたい要望が出たら`CampaignCourse`の`continuation_fee_2`/`_3`のような列追加を検討）
    - 2回目・3回目の提出順は不問（3回目を2回目より先に、または同時に提出してもブロックしない）
    - 管理画面「応募と紐付け」の候補生成では`Application::with('campaign:id,title')`のように列を絞ると`continuation_condition`が読み込めず回数判定が効かなくなるバグがあった（`continuation_condition`を明示的に含める必要がある）
- **初回解約返送（`has_return_fee`/`return_method`/`return_fee`、2026-10-03追加）**: 初回解約時に容器返送が必要な案件向け。`has_return_fee`が有の場合のみ`return_method`（指定返送方法、自由記述）・`return_fee`（返送費用、円）を設定できる
  - `Campaign::calculatedMonitorCost()`: 返送費用は初回解約（＝継続しなかった）場合にのみ発生するコストなので、`return_fee × (1 - continuation_rate / 100)`（継続率の「裏側」の確率）として加算する。継続した場合は返送が発生しないため、目標継続率分には含めない。JS側`_form.blade.php`の`calcMonitorCost()`も同じ式で同期させること
  - 会員向け応募ページ（`member/campaigns/show.blade.php`）の「初回購入費/ポイント還元/キャンペーン」ブロックの下に、有効な場合のみ「初回解約は容器返送あり」ブロック（指定返送方法・返送費用）と、薄い赤字の注記「※報告は返送後にまとめてお願いいたします。」を表示
  - AI OFFICE連携の`AiOfficeCampaignReadController::CLONEABLE_FIELDS`/`AiOfficeCampaignDraftController`のバリデーションにも追加済み。AI OFFICE側の`CampaignFieldDefinitions::keys()`（別リポジトリ）は未同期なので、全体テンプレート機能で参照する場合は手動同期が必要
- **重複禁止商品（`Campaign.duplicateProhibitedCampaigns()`、`campaign_duplicate_prohibitions`ピボットテーブル）**: 同じユーザーが同時に参加してほしくない案件同士のペアリング。`CampaignController::syncDuplicateProhibitions()`で双方向に同期する（A→Bを設定するとB→Aも自動で付く）
  - **判定基準は「実施完了（以降）しているか」のみ**（2026-10-13変更）。以前は相手案件にキャンセル以外で応募しているだけでブロックしていたが、開始未定の案件も含めて先に応募リストを集めたい運用があり、応募段階でブロックすると不都合だった。`Member\CampaignController::duplicateConflictTitles()`が`whereIn('status', ['completed','reported','approved','point_granted'])`で判定し、応募ページの表示（`show()`）と応募送信時（`apply()`）の両方で使う
  - **片方が実施完了になった時点で、もう片方の進行中の応募（打診中・予約中・実施確認中など、cancelled/completed系以外）を自動キャンセルする**。`Application`モデルの`created`/`updated`イベント（`booted()`）でstatusが'completed'になった瞬間をフックし、`cancelConflictingDuplicateApplications()`が重複禁止の相手案件の未完了応募を`changeStatus('cancelled', ...)`する。`changeStatus()`経由（管理画面の手動ステータス変更）だけでなく、`ImportService::importApplications()`や`ManualAdditionController::store()`の直接`update()`/`create()`（`changeStatus()`を経由しない）もこのモデルイベントで一括して拾える設計にしている（コントローラ個別にフックすると漏れるため）

### コース指定設定（`course_settings_enabled` / `CampaignCourse` / `Application.course_id`）
1商品に複数の購入コース（単発○本、継続○回など）があり、コースによって初回/継続購入費や案内文が異なる案件向けの機能。

- `Campaign.course_settings_enabled`: 有効化フラグ。有にすると案件編集フォームに「コース指定設定」ブロックが出る
- `Campaign.course_normal_name` / `course_normal_percentage`: 「通常コース」（詳細情報の初回購入費・継続購入費等の既定値を使うケース）の呼称と発生比率。**コース未指定（`Application.course_id === null`）の表示・集計は全てこの名前を使う**（固定文字列「通常コース」をハードコードしない）
- `CampaignCourse`（`campaign_courses`テーブル）: `name`, `initial_purchase_fee`, `course_type`（ENUM '単発'/'継続前提'、2026-09-12に'継続'から改称・既存データも一括変換済み）, `continuation_count`（継続前提・単発+継続判定有ともに2〜6。フォーム上のラベルは継続前提側が「継続条件」で「2回前提」〜「6回前提」、単発側が「継続回数」で「2回」〜「6回」、保存値はどちらも数値。上限は2026-09-12時点では3回、2026-12-11に4回、2026-12-24に6回まで段階的に拡張してきた）, `continuation_fee_2`〜`continuation_fee_6`（継続前提・単発+継続判定有ともに`continuation_count`に応じてfee_2から必要な回数分だけ使用。例えば`continuation_count=4`ならfee_2〜fee_4のみ使用し、fee_5/fee_6は常にnull）, `continuation_judgment_enabled` / `continuation_rate`（2026-09-12追加、**単発コースのみ**で使う。詳細は下記）, `percentage`, `invite_message`, `sort_order`
  - **「継続前提」と「継続判定の有無」は無関係の別概念**（2026-09-12、一度混同して実装しやり直した）。継続前提＝継続が確定しているコースなので判定不要（回数と各回の購入費のみ設定）。継続判定の有無は**単発コース側**の設定で、単発（本来は1回限りの想定）でも実際には任意で継続が発生しうる場合に、通常コースと同じ`continuation_response`ベースで継続を確認・追跡したい時に「有」にする。「有」の場合のみ「目標継続率」「継続回数」「継続購入費2〜6（継続回数まで）」を追加設定できる（2026-09-12、継続条件有なのに継続購入費が無いと商品代が分からない、という指摘で追加）
  - `cost()`: 単発+継続判定無=`initial_purchase_fee`のみ、継続前提=`initial_purchase_fee + continuation_fee_2`（3回前提以上はさらに`+continuation_fee_3`、4回前提以上はさらに`+continuation_fee_4`、5回前提以上はさらに`+continuation_fee_5`、6回前提はさらに`+continuation_fee_6`、常に無条件で加算＝確定額）、**単発+継続判定有**=`initial_purchase_fee + (継続購入費2〜継続回数までの合計) × (continuation_rate / 100)`（継続が未確定なので目標継続率で期待値化する。外側の加重平均で`percentage`が掛かるのと合わせて「コース利用率×継続率」の複合確率になる。例: 初回1,000円・継続購入費2=500円・目標継続率50%・コース割合30%なら`cost()=1,000+500×0.5=1,250円`、これが加重平均で30%掛かると継続購入費部分には実質15%＝30%×50%が掛かる計算になる。JS側`_form.blade.php`の`calcMonitorCost()`も同じ式で同期させること）
  - **継続判定「有」の単発コースは応募管理の「目標」欄にこのコース内の目標継続率/実績（`continuation_response='possible'`基準、通常コースの継続率と同じ判定方法）を追加表示し、継続打診ボタンも使えるようになる**（`ApplicationController::campaignIndex()`の`course_stats`、`campaign_index.blade.php`。継続前提コースは元々コースが割り当たっている時点で継続打診ボタン非表示のまま、判定という概念がないため対象外）
  - `CampaignController::syncCourses()`は送信された`courses[].id`で既存レコードと突き合わせてupdate、id無し（新規行）はcreate、送信に含まれなくなったidだけdeleteする。**以前は毎回全削除→作り直し（delete-and-recreate）していたが、`Application.course_id`が`nullOnDelete`のため、コース内容を何も変えずに案件を保存しただけで全応募のコース紐付けがnullに巻き戻るバグがあった**（2026-07-28修正）。フォーム側は各コース行に隠しinputで`id`を送信する（`_form.blade.php`）
- **モニターコスト自動計算**（`Campaign::calculatedMonitorCost()`）: コース設定が有の場合、`通常コストの加重平均（×course_normal_percentage）+ Σ各コースのcost()×percentage + 協力金 + 紹介単価`。JS側（`_form.blade.php`の`calcMonitorCost()`）にも同じ式を実装しており、**両方を必ず同期させること**
- **粗利（`gross_profit`）はJSのリアルタイム計算に依存すると保存タイミング次第で古い値のまま保存されるバグがあった** → `CampaignController::store()/update()`で`syncCourses()`実行後にサーバー側で`calculatedMonitorCost()`を使って再計算し、クライアント送信値を上書きする（`recalculateGrossProfit()`）
- **コース専用プレースホルダーコード**（`invite_message`内で使用可）: `{{コース名N}}` `{{初回購入費N}}` `{{継続購入費N-2}}`〜`{{継続購入費N-6}}`（N=そのコースの並び順+2、コースごとに番号が変わるため他コースの値と混同しない）。`CampaignCourse::resolveTemplate()`で解決してから`Campaign::resolveTemplate()`に委譲。案件共通コード（`{{商品名}}`等、下記参照）に加え`{{コース名}}`（無番号）は案件共通メッセージ内で`course_normal_name`に解決される
- **打診時のコース選択**: `Application.course_id`（nullable, `campaign_courses`への外部キー、`nullOnDelete`）。打診モーダルは3箇所に存在し**すべてに同期が必要**: ①`admin/campaigns/{id}/applications`の案件別ページ、②`admin/applications`の全案件横断ページ（案件が混在するため打診ボタンに`courses`をJSON埋め込みしJSで動的に選択肢構築）、③`admin/applications/{id}`詳細ページの「ステータス変更」フォーム（※コース選択はここではなく別枠の「コースの編集」フォームのみに置く。重複させない）
  - `ApplicationController::updateStatus()`で`$request->has('course_id')`ならステータスに関わらず保存する（`line_contacted`遷移時限定にすると再打診や直接完了操作でコースが保存されないバグになる）
  - 打診確定後の案内文（`ProposalController::createMonitorGuideJob()`）は`$application->course_id`があれば`$course->invite_message`（空ならcampaign既定にフォールバック）を使用。モニター終了案内文（`monitor_end_message`）はコースに関わらず常に案件共通
  - コースが割り当てられた応募には**継続LINE送信ボタン（継続打診）を出さない**（`campaign_index.blade.php`のボタン条件に`&& !$app->course_id`）。コースの単発/継続は応募時点の`continuation_wish`とは別概念のため
  - **打診ページ（`/proposals/{token}`、`confirm.blade.php`）にコース名を表示**（2026-10-29追加）。`course_id`がある場合のみ【商品名】の直下に【コース】行を出す（`ProposalController::confirm()`で`course`リレーションをeager load）。それまでは商品名しか出ておらず、ユーザーがどのコースの案内か分からない状態だった
- **継続率指標はコース未指定（`course_id === null`）の応募のみで集計する**（`ApplicationController::index()`の「未達成目標継続率」アラート、`campaignIndex()`の継続率サマリー、いずれも`whereNull('course_id')`）。コースの「継続」タイプは商品として継続が確定しており確率的な継続確認の対象ではないため
- 応募管理一覧・案件別ページ・応募詳細に「コース」列/欄を表示。テーブルは`overflow-x-auto`で横スクロールするため列追加で窮屈にはならない

---

## 銀行口座・全銀データ

### データソース（`scripts/extract-zengin.cjs`）
- npmパッケージ `zengin-code` から生成。`resources/js/data/banks.json`（銀行マスタ、Viteバンドル）と `public/data/zengin/branches/{bankCode}.json`（支店データ、静的配置、1146銀行分）
- **静的スナップショットのため実世界の商号変更等は自動反映されない**。2026-08-03の住信SBIネット銀行→株式会社ドコモSMTBネット銀行への商号変更時、`banks.json`のコード`"0038"`エントリを手動更新して対応した（公式発表等で裏取りしてから編集、憶測で書き換えない）
- **銀行によっては支店データが実際より少ない**（`zengin-code`パッケージ側の制約）。例: ゆうちょ銀行（コード`9900`）は94件のみ収録。実際の支店（袋井など）が見つからない場合、こちらの実装バグではなくデータ側の限界の可能性を疑うこと
- **紛らわしい銀行名の取り違えに注意**: コード`2845`は「熊本県信組」であり「熊本銀行」ではない（熊本銀行の正しいコードは`0587`、zengin-code上の表示名は「熊本」）。名称の部分一致だけで銀行を特定しない。支店データが見つからない＝コード自体が別の金融機関を指している可能性を先に疑う（実例: BMN011514の`bank_branch_code`がNULLだった原因は支店データ不足ではなく`bank_code=2845`という誤ったコードだった。正しいコード`0587`の支店データには本人の登録支店名「下通」が実在した）

### 会員登録・引き継ぎフォームの銀行選択（`resources/js/bank-autocomplete.js`）
- 銀行名・支店名は候補一覧からのクリック選択でのみ、隠しフィールド`bank_code`/`bank_branch_code`に値がセットされる（`createSuggest`の`onSelect`コールバック内、`mousedown`イベント）
- **以前は`bank_code`/`bank_branch_code`がサーバー側バリデーションで`required`になっておらず**、表示用テキスト（`bank_name`/`bank_branch_name`）だけ入力して候補を一切選ばずに送信できてしまっていた（自由入力バイパス）。これにより67ユーザーの`bank_branch_code`がNULL/空のまま登録され、全銀CSVエクスポート時に`str_pad(..., '0', STR_PAD_LEFT)`で実在しない支店コード「000」に化けていた（`PointController::exportZengin()`）。`RegisterController`（`store`/`updateProfile`）・`TransferController`（`store`）の3箇所すべてに`bank_code`/`bank_branch_code`の`required`ルールを追加して修正（2026-08-04）
- **隠しフィールドの値が古いまま残るstaleバグ**もあわせて修正: 候補選択後にユーザーがテキストだけを手で編集しても、選択時にセットされた古い`bank_code`/`bank_branch_code`はクリアされずに残っていた（プログラムによる`.value`代入はネイティブ`input`イベントを発火しないため、選択自体には影響しない）。`bankNameEl`/`branchNameEl`に`input`リスナーを追加し、手動編集時は関連する隠しフィールドを都度クリアするように修正。この不整合が実際に本番データを壊した例: BMN011692は`bank_name`="SMBC信託銀行"（正しいコード`0300`）なのに`bank_code`="9900"（ゆうちょ銀行のコード）のまま保存されていた＝おそらく先にゆうちょを選択→テキストだけ書き換えた結果

### 全銀CSVエクスポート（`PointController::exportZengin()`）
- `bank_branch_code`がNULL/空の場合`str_pad`で機械的に`"000"`が入る。一見それらしいが**実在しない支店コード**であり、実際の振込は失敗し得る。CSVに「000」が多い＝データ不備のサインとして扱うこと

---

## LINE LIFF

### 招待ページ（`resources/views/invite.blade.php`）
- 「LINEで登録する」ボタンは `line://app/{LIFF_ID}?referral_code={code}` で直接LINEアプリを開く
- 招待コードをURLパラメータで渡すので紹介元の追跡が継続される
- モーダルは廃止（`line://browser?url=` は動かなかった）
- `liff.login()` に `botPrompt` は設定しない（友だち追加はメンバーページのモーダルで行う）

### LINE友だち未追加モーダル（`resources/views/layouts/member.blade.php`）
- ログイン済みユーザーに対し `liff.getFriendship()` で友だち追加状態を確認
- 未追加・ブロック中（どちらも `friendFlag: false`）の場合はモーダルを表示
- 誘導先は `config('services.line.official_account_id')`（環境変数 `LINE_OFFICIAL_ACCOUNT_ID`）で切り替え
  - 本番: `@367styyv` / STG: `@204zmull`
- **登録フォームページ（`member.register*`）と引継ぎページ（`member.transfer*`）は除外**
- **必須設定**: LINEデベロッパーコンソールのLIFFアプリで「Add friend option」をONにして公式アカウントを紐付けること（これがないと全員に表示される）
- LIFFチャンネルはエルメのLINEデベロッパーコンソール（チャンネルID: 2007390214）で管理

### LINE自動送信（`monitor_invite_message` / `monitor_end_message`）
- 使用できるコード: `{{商品名}}` `{{初回購入費}}` `{{モニター協力金}}` `{{解約について}}` `{{モニター案内文}}` `{{リンク}}` `{{案内日時}}` `{{コース名}}`（通常コースのコース名、コース設定が有の場合のみ意味を持つ）
- `{{案内日時}}`: `invited_at->format('n月j日 H:i')` + `〜invited_end_at->format('H:i')` の形式で置換（ProposalController::createMonitorGuideJob）
- コース別の案内文専用コード（`{{コース名N}}`等）は上記とは別体系。「コース指定設定」の項を参照

---

## ポータル（代理店ポータル）

### 共通フィルター（ユーザー管理・報告管理・報酬管理）
- 累計 / 月次 トグル（**デフォルトは月次**）
- 子代理店フィルター（親代理店のみ表示）
- コード別プルダウン（コードが複数ある場合）
- ユーザー一覧は `profile_completed_at` not null のみ表示（LIFF登録だけのユーザーを除外）
- **継続報告（purchase_type='continuation'）は表示・集計しない**（紹介報酬対象外）

### ページ構成
| ページ | 内容 |
|--------|------|
| ユーザー管理 | 登録者一覧・集計（登録/応募/報告数） |
| 報告管理 | 承認済み報告一覧（初回報告のみ） |
| 報酬管理 | 案件別報酬集計 |
| 子代理店管理 | 子代理店一覧・コード管理（親のみ） |

### 子代理店作成
- 代理店名・報酬設定・招待コード（任意/空欄=自動生成）
- コード追加・削除（登録者がいない場合のみ削除可）

---

## 管理画面

### ダッシュボード（`admin/dashboard`）
- 月次/累計の`$metrics`とは別に、常に「今日・昨日」基準の**日次KPI（本日の状況）**を表示（`DashboardController::calcDailyKpi()`）
  - 応募数（本日/昨日）: `applied_at`の日付で単純カウント
  - 実施完了数（本日/昨日）: `completed_at`の日付でカウント。ステータスは`completed`だけでなく`reported`/`approved`/`point_granted`も含める（実施完了後さらに進んでいても実施完了扱い、月次`$metrics`の実施数ロジックと同じ考え方）
  - 打診中・予約中・実施確認中: 日次比較ではなく**現在のパイプライン件数**のスナップショット（`status`別の単純カウント）
  - 打診中・予約中カードには「本日◯件　明日◯件」の内訳も併記（2026-10-16追加）。案内日時（`invited_at`）が本日/明日の件数で、`invited_at`未設定（日時未指定のPR打診等）はどちらにもカウントされない
  - 昨日件数をカードに直接併記しているため、増減バッジ（`diffBadge()`）は表示しない（他の月次指標カードのみバッジ付き）
- 打診アラート（`buildAlerts()`の重複ブッキング・翌日未達成）は**`campaign.status='published'`のみ対象**（`whereHas('campaign', ...)`）。終了済み案件でも`CampaignDailySlot`の目標件数が残っていると、実際には誰も応募しないため常に「未達成」として誤カウントされるバグがあったため、公開中の案件だけに絞るよう修正済み（`admin/daily-slots`一覧ページはデフォルトで`status=published`フィルタがかかっているため、ダッシュボード側が終了案件を含めていると件数が食い違って見える）
- グラフ「売上・協力金推移」（`getChartData()`）の協力金は、以前は`CampaignApprovalReflection.reflection_count × campaign.cooperation_fee`という**単価だけの概算**で、実際のモニター経費（`purchase_amount`）・継続報告の`continuation_cooperation_fee`・ボーナス・回収報告分が一切含まれておらず、メインKPIカードの「協力金」と桁違いに乖離するバグがあった → `MonitorReport`（`created_at`の年月で集計、承認済みのみ）＋`CollectionReport`を使い、メインKPIカードの`cooperationFee`と同じ計算式に統一

### 応募管理（案件別一覧）
- 並び順（2026-10-14変更、`ApplicationController::campaignIndex()` の `orderByRaw`、3段階）: **①打診中/予約中/実施確認中**（進行中で要対応、最上位）→ **②応募/選考中**（未打診、**抽選順＝`lottery_order`**で待機中）→ **③完了系**（実施完了/報告済/承認済/付与済/キャンセル、**案内日時`invited_at`の新しい順**、最下位）
  - **`Application.lottery_order`（2026-10-14追加）**: 応募件数が増え、先着順（応募日時順）だと「応募したのに全然案内が来ない」という体感が目立つようになったため、②のグループの案内順を先着順から抽選順に変更した。0〜1のランダム値を応募作成時に`Application`モデルの`creating`イベントで割り当て、**毎朝9:00に`applications:reshuffle-lottery`コマンドが`pending`の応募全部の値を振り直す**（`routes/console.php`でスケジュール登録。MySQLの`RAND()`で一括更新）。1日の間は値が固定されるためスタッフが見るたびに順番が変わる心配はない
    - **常時完全ランダム（応募時の1回だけ固定）だと早く応募した人が損をする設計ミスだったため、毎朝1回の振り直し方式に変更**（2026-10-14当日に発覚・修正）。応募時に1回だけ固定すると、新しい応募が来るたびに約50%の確率で既存の待機者より前に入り込み、プールが大きくなるほど古い応募ほど「後から来た人に追い越される」機会だけが積み重なって相対順位が悪化し続ける。毎朝1回だけ全体を振り直す方式なら、長く待っている人ほど過去に抽選に参加した回数（＝当選しなかった朝の回数）が積み重なるため、結果的に長く待つほど当選確率が上がっていく
    - 打診期限切れで`pending`に戻る際（`Application::expireProposalIfNeeded()`）も`lottery_order`を個別に振り直す。これは毎朝の一括振り直しとは別に即時で行う処理で、両方が共存しても問題ない
    - 既存の応募にも移行時に一括でランダム値を割り当て済み（**この一括付与で既存応募同士の相対順も変わっている**。「新規だけ抽選対象にして既存の順番は保つ」という仕様ではないことをユーザーに確認済み＝意図通り）
  - ①（打診中/予約中/実施確認中）を最上位にしたのは、既に打診・日程調整が進んでいて要対応な応募が、未打診の応募（抽選待ち）に埋もれて見づらいという運用上の指摘のため
- 実施完了サマリーバーに「応募数（総数/残件数）」を表示。残件数はステータスが「応募」（pending）のまま未処理の件数
- 詳細ページ（`admin/applications/{application}`）
  - 「応募情報」: ユーザー名 / 案件名 / 応募日時 / 案内日時 / ステータス / 継続ステータス（希望/不可/確認中/OK/NG、`admin/users/show.blade.php`と同じ継続バッジロジック）/ コース（コース設定が有の案件のみ）
  - 「モニター情報」サイドバー: 氏名/フリガナ/性別/生年月日のみ（エリア以下は削除済み）＋「ユーザー詳細」ボタン（`admin.users.show`）。継続希望/回答の編集は上部の「継続情報の編集」フォームで行う。コースの編集は別枠の「コースの編集」フォーム（ステータス変更フォームには置かない、重複させない）

### 代理店管理
- 一覧: 代理店名・子代理店数・コード数・登録数・応募数・報告数・詳細/削除
- 削除: 登録者がいない代理店のみ可（子代理店・コードも一括削除）

### 広告代理店共有管理（`admin/ad-agency-shares`、2026-08-31〜）
既存の「代理店」（`Agent`/招待コードでユーザーを集める仕組み）とは無関係の、**案件一覧を広告代理店に閲覧専用で見せるための別ログイン**。管理画面「設定・その他」から追加。

- 認証は管理画面（`web`ガード）ともLIFF会員（`liff`ガード）とも別の**独立ガード`ad_agency_share`**（`config/auth.php`、モデルは`App\Models\AdAgencyShareUser`、テーブル`ad_agency_share_users`）
- 管理画面側（`Admin\AdAgencyShareController`）: 共有用ログインURL（`route('ad_agency_share.login')`）の表示＋名前・メールアドレス・パスワードを直接入力してアカウント追加／削除。編集機能はなし（作り直し＝削除→再追加で運用）
- 共有ポータル側（`AdAgencyShare\AuthController` / `AdAgencyShare\CampaignController`、URLは`/agency-share`）: ログイン後は`admin/campaigns`（案件管理）と似た一覧のみ表示する専用ページ。以下の点で意図的に機能を絞っている
  - タブは公開中/募集停止/案内終了の3つのみ（下書きタブは無し。`status`パラメータもこの3値以外なら`published`に強制）
  - 列は案件名/ステータス/PR媒体/種別/応募総数/応募残数のみ（粗利・回収必須・操作ボタンは一切表示しない）
  - 案件名はリンクではない（クリックしても編集画面等には遷移しない）。編集・複製・削除・ステータス変更などの操作は一切なし、完全に閲覧専用
  - 検索・絞り込み（キーワード／種別／PR媒体）は`admin/campaigns`と同じ項目をそのまま流用
- `bootstrap/app.php`の`redirectGuestsTo`に`agency-share/*`未ログイン時のリダイレクト先分岐を追加（`admin/*`はadmin.login、`member/*`はmember.login、`agency-share/*`はad_agency_share.loginへ）
- 一覧に`last_login_at`（最終ログイン日時）を表示。`AdAgencyShare\AuthController::store()`でログイン成功時に更新。未ログインは「未ログイン」表示

### 監査ログ（`admin/audit-logs`、2026-08-31〜）
「だれが・いつ・何を更新したか」を管理画面全体で自動記録する仕組み。特定モデルにトレイトを付ける方式ではなく、`AppServiceProvider::boot()`でEloquentの`created`/`updated`/`deleted`イベントをワイルドカード（`eloquent.created: *`等）でグローバルに監視し、**そのリクエストが管理画面（`web`ガード）にログイン中の場合のみ**記録する。これによりcronコマンドや会員（`liff`ガード）側の自動更新は自然に対象外になり、将来追加されるモデルも個別対応なしで自動的に監査対象に入る。

- `AuditLog`モデル（`audit_logs`テーブル）: `admin_id`（nullOnDelete）/`admin_name`（削除後も読めるようスナップショット）/`action`（created/updated/deleted）/`model`（フルクラス名）/`model_id`/`label`（`title`/`name`/`email`/`bimoni_user_id`のいずれかがあれば自動取得、無ければnull）/`changes`（json）
  - created: 属性一式を記録 / updated: 実際に変更されたフィールドのみ`{from, to}`で記録 / deleted: 削除直前の属性一式を記録
  - `$model->getHidden()`（password/remember_token等）に加えて`bank_account_number`/`bank_account_name`も明示的に除外（機微情報が監査ログに残らないように）
  - `updated`イベントは実質的な変更（`getChanges()`が空でない）がある時しかEloquent自体が発火しないため`touch()`のみの更新等は記録されない
  - `AuditLog`自身の作成はこの仕組みの対象外（自己参照の無限ループ防止のため`AppServiceProvider::recordAudit()`内で明示的に除外）
- 一覧画面は管理者／対象種別／操作／期間で絞り込み可能。`updated`は変更前後の差分、`created`/`deleted`は記録された項目数を`<details>`で展開表示

### 紹介報酬管理
- 月次の報酬一覧・承認/支払い処理
- 詳細: 代理店のコード別登録者・承認済み報告を表示
- **初回報告のみ対象**（`purchase_type='initial'`）。継続・回収は紹介報酬なし
- 全否認案件（`CampaignApprovalReflection.is_all_denied=true`）の金額は期待報酬から除外
- **`is_all_denied`は`campaign_id`+`period_year`+`period_month`単位の月ごとの実績フラグ**。判定は必ず`CampaignApprovalReflection::allDeniedMap()`＋`reportIsAllDenied($map, $report)`（報告自身の`created_at`の年月と突き合わせる）経由で行うこと。過去は`campaign_id`だけで`is_all_denied=true`の行を検索していたため、**ある月だけ全否認だった案件の報告が無関係な他の月の紹介報酬・ダッシュボード集計にまで巻き込まれて誤って除外されるバグがあった**（2026-09-29発覚・修正。本番で実際に複数代理店・複数月で紹介報酬額のズレが発生していた）。影響していたのは`Admin\ReferralController`（index/show/exportCsv）・`Portal\RewardController`・`DashboardSummaryService`の5箇所
  - `Admin\ApprovalReflectionController::toggleAllDenied()`も以前は「全否認はキャンペーン単位のフラグだから月次/累計関係なく全期間を一括更新する」という設計で、1回トグルするとそのキャンペーンの過去～未来の全ての`period`行が一括で書き換わっていた。これが上記バグの主因（一度でも全否認判定した案件は以後ずっと全月が巻き込まれる）だったため、**指定した月のレコードだけを更新する**方式に変更（全否認が続く案件は月ごとに都度トグルする運用）

### 承認反映管理（`admin/approval-reflections`）
- `MonitorReport`ではなく`Application.completed_at`（実施完了日時）を基準にカレンダー月で集計する画面。**締め日（16日区切り等）は一切考慮しない**（`CollectionReport`の16日締めルールとは無関係、別の画面・別の集計軸）
- 一覧の表示条件は「その月の実施完了数が1件以上、または`CampaignApprovalReflection`にその期間のレコードがある」（`index.blade.php`の`@if($completedCount >= 1 || $ref)`）。実施0件の案件はデフォルトでは一覧に出てこない
- **「案件を追加」機能（2026-10-26追加）**: 「翌月末に確定売上を入れる」運用にすると、締め日の都合で当月実施0件の案件もその月の集計に含めたいケースが出てくるため追加。反映数0の空レコードを作るだけで、以後その月はずっと一覧に表示され続ける（`ApprovalReflectionController::addCampaign()`）。候補は、まだ一覧に出てない案件のうち「ステータスが案内終了に変わってから2ヶ月以内」のものに絞る（最長でも翌々月末締めの運用のため、それより古い案件を候補に出す必要がない）。月次モードのみ（累計モードは月ごとのレコードが自動で合算されるため追加操作自体が不要）
  - **「終了日」の判定は`Campaign.application_end_at`ではなく、監査ログ（`AuditLog`）からstatus→closedへの最新の変更日時を使う**。当初`application_end_at`（募集終了日の入力欄）で判定する実装にしたが、本番データでは122件中26件しか値が入っておらず最新でも4ヶ月以上前だったため、候補が一件も出ないバグになっていた（運用上「終了日」はこの入力欄ではなく、ステータスを「案内終了」に変更した実際のタイミングを指していた）。`AuditLog`は2026-08-31以降の管理画面操作のみ記録しているため、それ以前に閉じた案件は候補に出てこない（想定内、そこまで遡る運用ではないため）

### ユーザー管理
- 登録コード（`referred_by_code`）を表示
- 詳細ページ（`admin/users/{user}`）: 応募履歴・モニター報告履歴・回収報告履歴・ユーザー招待履歴を`<details>`アコーディオンで表示。**アコーディオンが増えてきたため2026-08-22よりデフォルトは全て閉じた状態に統一**（以前は応募履歴のみopenだったが廃止）
  - 応募履歴: 応募日時 / 案件名 / ステータス / 案内日時（`invited_at`） / 継続（`continuation_response`/`continuation_sent_at`/`continuation_wish`から判定するOK/NG/確認中/希望/不可バッジ、`campaign_index.blade.php`と同じロジック） / 詳細（`admin.applications.show`）
  - モニター報告履歴（旧名: モニター実施履歴）: 報告日時 / 案件名 / 報告ステータス / 支払いステータス / 支払い金額 / 支払日 / 詳細（`admin.reports.show`）
  - 回収報告履歴: 報告日時 / 案件名（`$cr->campaigns()`で複数案件をカンマ区切り表示） / 商品数 / 報告ステータス / 支払いステータス / 支払日 / 詳細（`admin.collection_reports.show`）
  - `CollectionReport`モデルの`paid_at`は元々`casts()`に含まれておらず文字列のままだった（`->format()`でエラー）→ `datetime`キャストを追加して修正
  - `User::collectionReports()`リレーションを新規追加
  - ユーザー招待履歴（2026-08-22追加）: `UserReferralReward.referrer_user_id`がこのユーザーのもの一覧。発生日時 / 招待した相手 / 招待報酬 / 支払いステータス / 支払日。実績サマリーにも「ユーザー招待数」（`$user->referrals()->count()`）「初回実施数」（`referralRewards->count()`）を追加

### 報告管理（`admin/reports`）
- 一覧列: 報告日時 / ユーザーID(`bimoni_user_id`) / 登録コード / LINE表示名 / 名前 / フリガナ / 案件名 / モニター協力金 / ステータス / 詳細
- 詳細: 画像クリックでライトボックス拡大、承認・差戻しアクションあり
- 詳細サイドバー「応募情報」: ユーザー名 / 案件名 / 応募日時（`application.applied_at`） / 実施日時（`application.completed_at`） / 報告日時（`report.created_at`） / 継続ステータス（希望/不可/確認中/OK/NG、`admin/users/show.blade.php`と同じ継続バッジロジック）
- 「応募詳細」「ユーザー詳細」ボタンを並べて表示（`admin.applications.show` / `admin.users.show`）
- **「その他」報告と応募の紐付け（2026-09-02追加）**: 「その他」報告（`purchase_type='other'`）は会員側フォームで応募（application_id）を指定せず自由記述で送信されるため、後から管理画面の「案件変更」「報告種別変更」で`initial`に修正しても応募には紐付かないまま。これにより通常フロー（`ReportController::store()`）が使う「同じ応募・同じ種別の非却下報告があれば再報告不可」という重複チェックが素通りし、**実際に本番で6件の二重支払いが発生した**（2026-09-02発覚、合計¥22,635）
  - 対策として「応募と紐付け」機能を追加。対象ユーザーの応募一覧（他の報告が既に紐付いている応募は選択肢から除外）から選んで紐付けると、`campaign_id`・`bonus_amount`（キャンペーン列。会員側の通常フローと同じく応募からコピー）を応募から引き継ぎ、その応募に既に初回/継続の非却下報告があれば紐付け自体を中止する（`ReportController::linkApplication()`）
  - 案件変更・報告種別変更の直後にも、同じユーザー・案件・報告種別の非却下報告が他に無いか確認し、あれば警告バナーを表示する（ハードブロックはしない。応募と紐付けた場合のみ確実にブロックされる）
  - **紐付け解除（`ReportController::unlinkApplication()`、2026-10-15追加）**: 一度紐付けると元の「その他」状態に戻す手段が無かったため追加。`linkApplication()`がセットする5項目（`application_id`/`campaign_id`/`referral_fee`/`bonus_amount`/`continuation_round`）をすべてnullに戻し、`purchase_type`も`'other'`にセットする1アクション。`admin/reports/{report}`の「応募と紐付け」カードに`application_id`がある時だけボタンを表示
- **差戻し時のLINE自動送信（`ReportController::reject()`）**: 却下理由（`reject_reason`）と一緒に即時プッシュ送信（ジョブキュー経由ではなく同期送信）。本文には案件名も入れる（2026-10-26追加、それまでは「差戻しとなりました」のみで何の報告か分からなかった）。`campaign_id`が無い「その他」報告は「その他報告」とフォールバック表示。回収報告（`CollectionReportController::reject()`）も同様で、こちらは`CollectionReport::campaigns()`（`campaign_ids`配列から複数案件を取得）の全タイトルを「、」区切りで入れる（1件も紐付いてなければ「回収サービス」とフォールバック）

### 回収管理（`admin/collection_reports`）
- 一覧列: 報告日時 / ユーザーID(`bimoni_user_id`) / 登録コード / LINE表示名 / 名前 / フリガナ / 商品数 / 到着予定日 / 追跡番号 / ステータス / 詳細
- 詳細サイドバー「ユーザー情報」: ユーザーID/LINE表示名/名前/フリガナのみ（エリアは削除済み）＋「ユーザー詳細」ボタン（`admin.users.show`）
- 詳細: 段ボール画像・発送伝票画像をライトボックスで拡大、承認・差戻しアクションあり

### 紹介報酬詳細
- 承認報告があるユーザーのみ表示（`$activeUsers`）
- 戻るボタンのルートは `['year' => $month->year, 'month' => $month->month]`（`'month' => 'Y-m'` 形式はNG→500エラー）
- 期待報酬0円の場合は「処理不要」バッジ表示
- 承認ユーザー一覧CSVダウンロード機能あり（`referrals.csv` ルート）
- **月選択クエリパラメータ（`?month=Y-m`）の繰り上がりバグを修正（2026-10-31）**: `Carbon::createFromFormat('Y-m', $request->month)`は日付部分を「今日の日」で補完するため、**月末31日に30日までの月（9月等）を指定すると翌月に繰り上がる**（例: 10/31に'2026-09'を渡すと`2026-10-01`になる）。代理店ポータルの報告管理（`Portal\ReportController`）で「9月だけ表示できない」障害として発覚したが、同じパターンが`Portal\UserController`・`Portal\RewardController`・`Admin\PointController`（`markReserved`/`markPaid`/`exportZengin`、**支払い処理に直結**）・`Admin\ReferralController`（`markDone`/`markPending`/`exportCsv`/`show`）の計10箇所に存在していた。`App\Support\DateParsing::monthStart(?string $raw)`（年月を正規表現で分離して`Carbon::createFromDate($y, $m, 1)`で1日固定にする）を新設し、該当箇所を全てこれに置き換えた。**月をまたいで日付を組み立てる新しいコードを書く時は、`createFromFormat('Y-m', ...)`ではなく必ずこのヘルパーを使うこと**

### 協力金管理（`admin/points`）
- 先月・当月ブロックで予約済み・支払済み処理
- ダッシュボードのリンクは `['year' => $prevMonth->year, 'month' => $prevMonth->month]` 形式で渡す（`'Y-m'` 形式はNG→500エラー）
- `markReserved` / `markPaid` の `whereBetween` は必ず `copy()` を使う（同一Carbonオブジェクトに連続で呼ぶと両方が月末になるバグあり）
- **`MonitorReport`は報告日時（`created_at`）で月を締めるが、`CollectionReport`（回収報告）は承認日時（`reviewed_at`）で月を締める**（2026-10-01修正）。回収報告は16日以降の報告を翌月扱いで処理する運用のため、報告日時基準だと実際の支払いタイミングとズレていた。影響箇所: `Admin\PointController`（予約済み/支払済み処理・全銀エクスポート）・`Admin\DashboardController::getChartData()`・`DashboardSummaryService::monthlyMetrics()`・`Member\MypageController`（マイページの支払い予定額）。インポート（`ImportService`の回収報告インポート）は`status=approved`で即時作成するため`reviewed_at`を報告日時と同じ値で設定する（設定し忘れると月次集計から漏れる）。既存データは報告日時でバックフィル済み

### LINE紐付け管理（`admin/line-links`）
- **未完了（インポートデータ）**: `imported_from='spreadsheet'` かつ `line_user_id` が null または `IMPORT_` 始まり。新しい順にソート
- **紐付け登録（新規登録データ）**: `transfer_registered_at` not null かつ未紐付け（スプレッドシートユーザーとして実LINE IDが紐いた自動マッチ済みは除外）
- **新規登録（通常登録データ）**: `imported_from='new'` かつ `profile_completed_at` not null かつ `transfer_registered_at` null かつ `new_register_confirmed_at` null
- **完了**: `imported_from='spreadsheet'` かつ実LINE ID保持
- 「紐付け」ボタン: `link()` → liffUserのデータをimportUserに移行しliffUserを削除。`DB::transaction()` 内で先にliffUserを delete してからimportUserを update（unique制約対策）
- 「新規として確定」: `new_register_confirmed_at = now()` をセット → 新規登録タブから消える

### インポート機能
- **ユーザーインポート**: erme_respondent_idが既存ユーザーと一致→上書き更新（スキップしない）。メールのみ一致→スキップ
- **応募リストインポート**（2026-07-11に仕様変更・全面書き換え）: 案件を1つ選ぶ方式は廃止。CSV自体に複数案件が混在していてもそのまま投入できる
  - `ImportService::skipToApplicationHeader()` でサマリー行（集計情報）を自動スキップし「回答者ID」を含む行をヘッダーとして使用
  - `normalizeEncoding()` を `parseCsv()` / `skipToApplicationHeader()` の先頭で実行し、Shift-JIS/UTF-8を自動判定して変換（貼り付け元によって文字コードが揺れるため）
  - `parseCsv()` で重複ヘッダーは `_2` `_3` でリネーム（最初の列を優先）
  - `normalizeApplicationRows()` で `ステータス共有` 列は明示的にスキップ（列名がそのままでも読み込み対象外）
  - 案件は**行ごとに「案件名」列から** `Campaign::where('title', $campaignName)->first()` で自動特定（`$campaignCache` でキャッシュ）。見つからない/空欄の行はエラーとして報告しスキップ
  - 一致判定キーは **案件名 × 応募日時 × 回答者ID**（`(user_id, campaign_id, applied_at)`）
  - 更新・作成・スキップのルール（もともとのCSV運用で実施完了の反映漏れが400件以上あった問題への対応）:
    - 一致する既存レコードがあり、CSV側のステータスが `completed`（実施完了）または `cancelled`（キャンセル）→ 更新
    - 一致する既存レコードがあり、CSV側のステータスがそれ以外 → スキップ（何もしない）
    - 一致する既存レコードがない → 新規作成（ステータス問わず）
    - **保護対象ステータス**（既存レコードが以下の場合は絶対に上書きしない。CSV側の内容に関わらず常にスキップ）: `reported`（報告済） / `approved`（承認済） / `point_granted`（付与済） / `scheduled`（予約中） / `line_contacted`（打診中）。予約中・打診中は別工程（打診・日程調整フロー）で管理されているためユーザー確認済みで保護対象に追加
  - ステータスマッピング: 実施完了→completed / 実施確認中→confirming / キャンセル→cancelled / 予約中→scheduled / 打診中→line_contacted / 空欄→pending
  - `invited_at`: 採用日+採用時間 または 案内日+案内時間 から設定
  - `available_times`: 「実施可能時間」列から設定（いつでもOK含む）。既存ユーザーも更新
  - `continuation_flag`（継続打診）: 完全一致の `TRUE` ではなく `str_contains($flagRaw, 'OK')` で判定（実データが「継続OK」等の文字列だったため）
  - `wants_continuation`（継続希望）: 「希望」or「不可」
  - ヘッダー名は実データに合わせて `応募日時` `名前` `実施可能時間` `継続希望` `継続打診` `案件名` に対応（旧ヘッダー名も後方互換で残している）
  - applications テーブルの `(user_id, campaign_id)` unique制約は削除済み（同一ユーザーが複数回応募可）
  - 案件別インポートデータ削除スクリプト: `php8.3 fix_delete_campaign_applications.php {campaign_id}`
- **報告インポート**: 列 = 回答者ID, 回答者名（任意）, 名前, フリガナ, 案件名, 初回か継続, モニター経費, キャンペーン
  - ステータスは常に `approved`
  - キャンペーン列の値を `bonus_amount` として保存（空欄は null）
  - 重複チェック: ユーザー×案件×報告日時の**完全一致**（日付のみでなく時間まで一致した場合のみスキップ）
  - `purchase_type`: `=== '継続'` の完全一致で `continuation`、それ以外は `initial`
  - `purchase_amount` = モニター経費（¥・カンマ除去）
  - ユーザーが見つからない場合は `line_user_id='IMPORT_xxx'` で新規作成
  - `cooperation_fee` 列はMonitorReportに存在しない（Campaignから取得するため保存しない）
  - 応募管理とは完全に切り離し（application_id は既存応募があれば紐付け、なければ null）
- **回収インポート**: 列 = 回答者ID, 回答者名, 名前, フリガナ, 商品数, 送料, 追跡番号
  - 重複チェック: ユーザー×報告日時（同日同ユーザーはスキップ）
  - 協力金は `CollectionReport::calcFee()` で自動計算（5個以上は 800円×商品数＋送料、4個以下は 800円×商品数のみ）
  - ステータスは `approved`

---

## 報酬計算ロジック（PortalService::calcReward）
- **親代理店**: `campaign.referral_fee` をそのまま受け取る
- **子代理店**: `child_reward_{fee}` を受け取る。この値は**子自身のAgentレコード**に保存されている（親のレコードではない）
  - 過去バグ: `$agent->parent?->childRewardFor($fee)` と親側を参照していたため子の設定が反映されず常に0になっていた → `$agent->childRewardFor($fee)` に修正済み
- 報酬管理画面（ポータル）の表示は「入り」と「出」で統一：**全体紹介報酬**（案件の紹介報酬合計）/ **子支払総額**（子代理店への支払い合計）。親の取り分（利益・差額）という表現はやめた
  - 「差額」は**親が子を見ている場合のみ**表示（子代理店が自分自身を閲覧している時は非表示。子に親の利益率を見せない）
- 報告管理画面（ポータル）は閲覧者自身の取り分（`calcReward()`の結果）を表示する。案件の`referral_fee`そのままを出さない
- 報酬管理に単価別（fee別）サマリーを追加。全否認（承認0件・却下のみ）の案件も一覧に出るよう、`approvedReports()` に加えて `rejectedReports()` から案件IDを集めて集計対象にしている（承認済みだけでフィルタすると却下のみの案件が集計から漏れて全否認が常に0件になるバグがあった）
- **「全否認数」の判定は必ず管理画面（`Admin\ReferralController`）と同じ基準（`CampaignApprovalReflection.is_all_denied`の管理者フラグのみ）を使う**。過去に代理店ポータル側だけ「この代理店経由では承認済みが1件もないのに却下だけあるユーザーがいる場合」も独自に「オーガニック全否認」として上乗せカウントしていたが、却下報告はそもそも報酬計算（`$expectedPay`等）に含まれておらず金額には無関係な一方、管理画面の全否認数と数字が食い違って紛らわしいとの指摘で廃止し、管理画面と同じ基準に統一した（2026-09-29）。案件一覧自体に承認0件・却下のみの案件を含める仕様（上記）とは別の話なので、一覧表示のためのcampaign_id収集ロジックはそのまま残している
- **`MonitorReport.referral_fee`（2026-09-30追加）**: 報告作成時点（または`Admin\ReportController::updateCampaign()`/`linkApplication()`で案件が紐付け直された時点）の`campaign.referral_fee`のスナップショット。紹介報酬の計算は全て`$report->referral_fee ?? $report->campaign?->referral_fee ?? 0`の形で**このスナップショットを優先**して参照すること。以前は`campaign.referral_fee`を都度直接参照していたため、**案件の紹介単価を変更すると既に確定・支払い済みの過去の報告の金額まで遡って変わってしまうバグがあった**（全否認フラグが月を跨いで波及していたのと同種の設計ミス）。既存の全報告は移行時点の現在単価で一括バックフィル済み。影響箇所: `Admin\ReferralController`（index/show/exportCsv）・`Admin\UserReferralController::buildStats()`・`Portal\RewardController`・`PortalService::calcReward()`・`admin/referrals/show.blade.php`。新規に報告を作成/紐付けする箇所を追加する時は必ずこのスナップショットも一緒にセットすること（`Member\ReportController::store()`・`ImportService`の報告インポートも同様に対応済み）

---

## 会員マイページ（`member/mypage`）

### 「応募中」タブの募集終了案件アコーディオン
- 「応募中」ステータス（pending/selected/line_contacted/scheduled/confirming）の応募のうち、案件が既に募集終了（`campaign.status === 'closed'`）のものは、タブ内で削除せず下部に折りたたんで表示する（`MypageController::index()` の `$applyingActive` / `$applyingEnded`）
- タブのバッジ件数は分割前の全件数（`$groups['応募中']`）のまま変えない
- 折りたたみは `<details>/<summary>`（ネイティブHTML、JS不要）。「応募中」タブのみ対象で、実施完了・キャンセル等の他タブは影響なし

---

## 打診（proposal）フロー

### ステータス遷移
`line_contacted` → 承諾: `scheduled` / 拒否+別日程: `scheduled` / 拒否+キャンセル: `cancelled`
`scheduled` → 実施: `confirming` → `completed` → 報告: `reported` → 承認: `approved` → `point_granted`

### 自動キャンセル（2026-10-14改修：即キャンセルではなく再抽選方式に変更）
- `Application::expireProposalIfNeeded()`が共通処理。`proposals:auto-cancel`コマンド（5分ごと）と`ProposalController::confirm()`（ユーザーが打診リンクを開いた時の保険的チェック、cronがまだ回ってないタイミング用）の**両方からこのメソッドを呼ぶ**。期限切れ判定・分岐ロジックをここ1箇所にまとめているのは、過去に同じロジックが複数箇所に重複実装されて片方だけ直し忘れる事故が起きたパターン（打診モーダルの件等）を踏まえた設計
- **通常打診**（`invited_end_at`があればその終了時間、無ければ`invited_at`で判定）:
  - 期限切れ1回目（`Application.unanswered_proposal_count === 0`）→ `pending`（応募）に戻す。`invited_at`/`invited_end_at`/`proposal_answered_at`/`proposal_answer`をクリアし、`lottery_order`を新しいランダム値に振り直して抽選待ちの列に戻す（再応募不要）。`unanswered_proposal_count`を+1
  - 期限切れ2回連続（`unanswered_proposal_count >= 1`）→ `cancelled`（再応募必要）
  - いずれの場合も残っている打診・案内・リマインドのLINEジョブはキャンセルする
  - `unanswered_proposal_count`は管理画面から手動で`pending`に戻す操作（スタッフの意図的なやり直し判断）の際に0にリセットする（`ApplicationController::updateStatus()`）。打診に回答（承諾等）すればステータスが`scheduled`に進みこのループから外れるため、回答時のリセット処理は不要
- **PR打診**（`invited_at`なし）: 変更なし。`invited_end_at <= now()`で未回答 → 即`cancelled`（再抽選なし。期限がそもそも実施可能期限そのものなので遅延させる意味がない）
- `proposal_answer` は ENUM('yes', 'no', 'expired')
- 打診送信時のLINE文言（`ApplicationController::updateStatus()`）:
  - 通常打診は「※実施案内日時終了までに回答がない場合、再度抽選となり、当選後に改めてご案内いたします。」「※2回連続で回答がない場合は、自動キャンセルとなり、再度応募していただく必要があります。」の2段階で案内
  - PR打診は「※期限までに回答がない場合、自動キャンセルとなります。」のみ（再抽選の概念なし）
  - 再打診（スタッフ都合で日程が合わなくなった時に手動送信するメッセージ、`reschedule()`相当）はこの注意書き無しのまま変更していない（抽選とは無関係の別フロー）

### 打診ページ（`/proposals/{token}`）
- 期限切れ・無効なリンクは全て「このリンクは無効になりました」ページ（410）
- **`line_contacted` 以外のステータスはすべて expired ページ**（回答済みのリンクを再度開いても変更・キャンセル不可）
- 「いいえ」→別日程選択にも制限なし（管理画面側での打診送信時のみロックチェック）
- `declineNo` にもステータスチェックあり（`line_contacted` 以外は expired ページ）
- **PR打診（`isPrIfCampaign()`）は「いいえ」→別日程選択を出さない**（2026-10-17修正）。PRモニターは期限内（24時間以内）の実施が前提で、別日程候補生成（`generateTimeSlots()`）は必ず「明日以降」のスロットしか作らないため、PR打診では候補が実施期限を超えてしまい選べてしまうバグがあった（実例: 案内日の翌日13:00締切の案件で、13:00以降や翌々日以降のスロットまで選べてしまっていた）。PR打診にそもそも「別日程」という概念自体が成立しないため、スロット候補を出す方式ではなく機能自体を無効化して対応：`confirm.blade.php`のボタン文言を「いいえ、実施できません」に変更、`declineNo()`はPR打診なら`$slots=[]`を渡し、`no_options.blade.php`はPR打診の場合スロット一覧を出さずキャンセルボタンのみ表示、`selectSlot()`にもPR打診なら弾くサーバー側ガードを追加（直接POSTされた場合の保険）。PR打診のLINE案内文からも「別日程をご希望の場合もURLから日程調整が可能です。」の一文を削除済み（通常打診側の同種の文言はそのまま）
- **PR打診の「翌日9:00〜締切」選択肢（2026-10-29追加）**: PR打診（パターン1、`invited_at`なし）は締切が翌日以降の場合、深夜帯（0:00〜9:00）は実施できる時間ではないため、1通目のLINE案内文・打診ページ上部の【PR実施期限】表示は共に「今から24:00まで」と**本日分に絞って**案内する（`ApplicationController::updateStatus()`のPR分岐、`confirm.blade.php`、どちらも`invited_end_at->isSameDay(now())`で判定）。翌日分は別案内せず、打診ページの「はい」ボタンの下に条件付きで「{締切日}9:00〜締切時刻なら実施できます」という**3つ目の選択肢ボタン**を出し、ユーザー自身がその場で選べるようにする（`ProposalController::prNextDaySlotAvailable()`）
  - 表示条件: 締切が翌日以降 **かつ** その締切日に`CampaignDailySlot`の目標打診数が設定されていれば予約済み件数が未達、未設定ならPRの通常ルール通り無制限扱いで表示（通常打診の日別件数管理はPRは元々対象外だが、この選択肢だけは設定があれば尊重する）
  - 選択すると`ProposalController::acceptPrTomorrow()`が、通常打診の別日程選択（`selectSlot()`）と同じ扱いで即座に`invited_at`=締切日9:00・`invited_end_at`=元の締切時刻・`status`=`scheduled`に確定し、モニター案内ジョブも生成する（表示条件と同じ判定をサーバー側でも再チェックし、表示後に埋まった場合は`confirm`にエラー付きで戻す）
  - `invited_at`が入ることで、以降はこの応募は通常打診と同じ「日付＋時間帯」表示（`invitedLabel()`）になる。ただし`campaign_type`はPRのままなので、重複ブッキング対象外・48h制限対象外などの`isPrIfCampaign()`系の扱いは変わらない
  - 「いいえ」はこの選択肢とは独立で、押すと今まで通りキャンセル確認のみ（別日程選択画面には行かない）
- **PR打診のスタッフ側パターン選択（2026-10-29追加）**: 打診送信モーダルのPRタブに「今から24時まで」「9:00〜設定時刻」のラジオボタンを追加（`campaign_index.blade.php`・`applications/index.blade.php`の両方、打診モーダル重複箇所の定番パターン）。前者は従来通り`invited_at`を空で送信（ユーザーが確認した時点でセット）、後者は`invited_at`=選択した日付9:00を明示的に送信する（`hiddenInvitedAt`を`buildPrDeadline()`内でパターンに応じて切り替えるだけで、`ApplicationController::updateStatus()`側の`invited_at`有無による分岐は既存ロジックがそのまま使える）
  - パターン2（`invited_at`あり）を直接送った場合のLINE文言は`updateStatus()`に専用の`elseif($isPrIf && $application->invited_at)`分岐を追加して対応：表示は`invitedLabel()`で通常打診と同じ日付+時間帯形式になるが、文言（別日程調整への言及なし）と自動キャンセル挙動はPR仕様のまま維持
  - **`Application::expireProposalIfNeeded()`もこのタイミングで修正**：元々PRの即キャンセル分岐は`!$this->invited_at`も条件に含んでいたため、パターン2（`invited_at`あり）のPR打診が期限切れになると誤って通常打診の再抽選ロジック（`pending`に戻す）に流れてしまうバグがあった。`isPrIfCampaign()`のみで判定するよう修正し、PR打診は`invited_at`の有無に関わらず常に即キャンセルになるようにした
  - ユーザー側の「{締切日}9:00〜締切時刻なら実施できます」ボタン（`prNextDaySlotAvailable()`）とは独立した別経路（スタッフが最初からパターン2で送るか、ユーザーがパターン1から途中でボタンを押すか）だが、どちらも最終的に同じ状態（`invited_at`=9:00、通常打診と同じ表示）に収束する

---

## お友達招待プログラム（2026-08-22〜、2026-08-24に本番リリース）

会員が自分のIDを使って別の会員を招待し、招待された人の初回モニター報告が承認されると招待した人に1回だけポイント還元される機能。既存の「代理店紹介」（`Agent`/`AgentReferralCode`/`referred_by_code`）とは完全に別経路。

### 表記ルール
**代理店＝「紹介」、ユーザー＝「招待」**で統一。管理画面の「紹介報酬（代理店）」「招待報酬（ユーザー）」の呼び分けもこのルールに従う。DBカラム名・モデル名（`referred_by_user_id`／`UserReferralReward`／`referrals()`）は内部実装なので「紹介」のまま（表記統一の対象外）。

### DB設計
- `User.referred_by_user_id`: 誰に招待されたか（nullable、`nullOnDelete`）。代理店の`referred_by_code`とは別カラムで、登録時にどちらか一方だけが入る
- `UserReferralReward`（`user_referral_rewards`）: `referrer_user_id`（招待した人）/ `referred_user_id`（招待された人、UNIQUE制約で1人1回きりを保証）/ `monitor_report_id`（きっかけになった報告） / `amount`（1,000固定） / `payment_status`（pending/reserved/paid、`MonitorReport`と同じ運用）

### 招待コードの判定（`AuthController::liffCallback()`）
招待リンクの`referral_code`パラメータを、まず`AgentReferralCode`（代理店）に一致するか確認し、一致しなければ`User.bimoni_user_id`として逆引きする。どちらにも一致しなければ何も設定しない。**招待リンク自体は代理店と共通の`/invite/{code}`ページ**（`InviteController`）を使う。コードが代理店コードでなければエージェント名バッジは出ないだけで、ページとしては問題なく機能する。

### 報酬付与（`UserReferralService::grantForApprovedReport()`）
- `ReportController::approve()`に加え、`updateCampaign()`/`updatePurchaseType()`（案件変更・報告種別変更、承認後でも実行可能）でも発火する
- `purchase_type === 'initial'` かつ `status === 'approved'` の報告のみ対象（`continuation`/`other`は対象外）。**「その他」報告として承認された後に案件変更・報告種別変更で`initial`に修正されるケースがある**ため、承認時だけでなく修正時にも再チェックが必要だった（2026-09-02修正。修正前はapprove()時点のpurchase_typeしか見ておらず、後からinitialに直しても報酬が発生しないまま漏れる穴があった。本番実データでは幸い実害0件だった）
- 「招待された人の初回報告」でグローバルに1回きり（`UserReferralReward.referred_user_id`のUNIQUE制約が二重付与を防ぐ。案件をまたいでも2回目以降は発生しない）
- CSVインポート経由の報告（`ImportService`、`status=approved`で直接作成）は`approve()`を経由しないため対象外（過去データの遡及付与を防ぐ意図的な仕様）
- 報酬額は`UserReferralService::REWARD_AMOUNT`定数（1,000固定）。当初ON/OFF設定・金額変更UIを作ったが「いらん」ということで削除済み（2026-08-22）

### 支払いパイプラインへの統合
実際に銀行振込されるよう、`PointController`（一覧・`markReserved`/`markPaid`・`exportZengin`）と`DashboardSummaryService::monthlyMetrics()`のポイント還元KPIすべてに`UserReferralReward`を合算済み。`Point`/`point_balance`モデルは別物（どの画面からも参照されていない死んだ仕組み）で、こちらには乗せていない。

### 口座情報必須チェック（`RequiresBankInfo`トレイト）
モニター報告と同様、口座情報が未登録だと`member.profile.edit`へリダイレクトされる。招待だけして自分は一度も報告を出さない会員が口座未登録に気づけない穴があったため、招待プログラムページ（`ReferralProgramController::index()`）にも同じチェックを追加。`app/Http/Controllers/Member/Concerns/RequiresBankInfo.php`に共通化し、`ReportController`と`ReferralProgramController`の両方で使用。

### ダッシュボード集計（`UserReferralController::buildStats()`）
「招待者数」「会員数（ユーザー招待）」「初回利用数（500円/1,000円）」「削減額」をダッシュボードに表示。削減額の算出式:
```
削減額 = (招待された人の2回目以降のinitial報告 × その案件自身のreferral_fee) − (初回利用数が500円単価案件だった件数 × 500)
```
報酬は常に1,000P固定なので、案件の代理店紹介単価が500円のところで初回に1,000P払うとその分は赤字（500円の過払い）になる。これを削減額から差し引く。

---

## AI OFFICE連携（2026-08-05〜）

姉妹プロジェクト`c:\laragon\www\ai-office`（office.mkgrp.biz）のBIMONI部ダッシュボードから、BIMONIの集計データを参照できるようにする読み取り専用の内部APIを追加した。**既存のadmin/member/portalルート・画面の挙動は一切変更していない**。

- `app/Services/DashboardSummaryService.php`: `Admin\DashboardController`が元々privateメソッドとして持っていた`calcDailyKpi()`/`buildAlerts()`/`calcMetrics()`（`monthlyMetrics()`に改名）＋`index()`冒頭の承認待ち集計（`pendingApprovals()`）を、**ロジックを一切変えずに**このServiceへ抽出。`DashboardController`はこのServiceを呼ぶだけになり、管理画面ダッシュボードの表示内容・計算結果は移行前と完全に同一
  - `campaignCounts()`（公開・終了案件数）だけは既存のどこにも無かった集計のため、AI OFFICE向けに新規追加した唯一のロジック（`Campaign.status`は`draft/published/closed`の3値で、「停止」という状態は存在しない）
- `GET /api/ai-office/bimoni/dashboard`: 上記Serviceの結果をJSONで返す内部API。管理画面のセッション認証とは別に、`App\Http\Middleware\VerifyAiOfficeToken`でBearerトークン認証（`.env`の`AI_OFFICE_API_TOKEN`と一致するトークンが必要、無ければ401）。Sanctum等は導入せず、単一の信頼できるサーバー間呼び出し用に共有シークレット方式にした
- **STGと本番でトークンは別の値**（STG用・本番用をそれぞれ`openssl`的なランダム生成で作成し、両サーバーの`.env`に個別追加。BIMONIの「STGと本番のLINEチャンネルは混ぜない」という既存方針と同じ考え方）。AI OFFICE側の`.env`にも対応するトークンを保存して使う
- AI OFFICE側は将来SharePoy等へ横展開する際、`DashboardProviderInterface`の実装を部署ごとに追加する想定（BIMONIはHTTP経由、他部署はAI OFFICE内で完結する可能性もある）

### 新着案件のBIMONI下書き登録（`POST /api/ai-office/bimoni/campaigns/draft`）

`App\Http\Controllers\Api\AiOfficeCampaignDraftController`。AI OFFICE側で人が確認した新着案件情報を`status=draft`固定の`Campaign`として作成する唯一の書き込みエンドポイント（`ai-office.token`ミドルウェアで認証）。**`Admin\CampaignController`（約380行・未テスト）は意図的に一切呼ばない・変更しない**——独自の最小バリデーションで`Campaign::create()`するのみ。`gross_profit`/`cooperation_fee_formula`/`continuation_cooperation_fee_formula`はBIMONI側で計算される値のため受け付けない（`Admin\CampaignController`のprivateな`recalculateGrossProfit()`/`applyCooperationFormula()`は流用できないため。draft登録後、管理画面の編集画面を一度保存すれば自動で正しく再計算される）。コース指定設定（`course_settings_enabled`等・`courses`）・`category_id`も受け付けない。

- 常に`cancellation_draft=true`で作成する（2026-08-09、BIMONI側に新設された解約方法管理の下書き機能に対応。AI OFFICEは解約連絡先の正確性を保証できないため、BIMONIスタッフが解約方法管理画面で改めて確認・公開する運用）
- `thumbnail`/`monitor_video`/`monitor_video_thumbnail`は実ファイルアップロードとして受け取る（2026-08-09〜。それまでは文字列パスのみ受付）。バリデーション・保存先ディスク/パスは`Admin\CampaignController::store()`と完全に同じ（`public`ディスクの`campaigns`/`campaigns/videos`/`campaigns/video_thumbnails`）

### 全体テンプレート用の読み取り専用API（2026-08-08〜）

AI OFFICE側の「全体テンプレート」機能（正常に運用されている既存BIMONI案件をあらかじめAI OFFICEへ全項目複製しておき、新着案件はそのテンプレートを使う方式）のために、`App\Http\Controllers\Api\AiOfficeCampaignReadController`を追加した。**`Admin\CampaignController`は無改修**、既存の書き込みエンドポイントと同じ`ai-office.token`ミドルウェアを使う読み取り専用の新規コントローラ。

- `GET /api/ai-office/bimoni/campaigns`: 案件一覧（id/title/status/campaign_type/updated_at）。AI OFFICE側の複製元選択ピッカー用
- `GET /api/ai-office/bimoni/campaigns/{campaign}`: 単一案件の全項目。コース指定設定（`course_settings_enabled`/`course_normal_name`/`course_normal_percentage`/`courses`）と、書き込みエンドポイントと同じ理由で`gross_profit`/`*_formula`系は返さない
- AI OFFICEとの通信はこの複製元取得時と、下書き完成後のdraft登録時（上記）の2箇所のみに限定する設計（新着案件が来るたびにBIMONIへ問い合わせる方式にはしない）

---

## 注意事項・過去のミス

- LIFF WebView（iOS WKWebView）はCSRFセッションが引き継がれないため、`member/auth/liff-callback` と `member/register` をCSRF除外している（`bootstrap/app.php` の `validateCsrfTokens(except: [...])` で設定）
- **PHPはURLクエリパラメータ名のドットをアンダースコアに変換する**（例: `?liff.state=xxx` → `$request->get('liff_state')`）。`$request->get('liff.state')` は常にnullを返すので注意
- 引き継ぎ登録リンクは `https://liff.line.me/{LIFF_ID}?from=transfer`。サーバー側で `liff_state` を `parse_str` でデコードして `$from` を取得し、PHP変数としてBladeに渡す（JSのURL読み取りに依存しない）
- LINEチャンネルアクセストークンはbase64文字列で大文字・小文字が区別される。.envに貼るときはコピーミスに注意（`O`と`o`など）。貼った後に401エラーが出たらまず文字を目視確認
- フリガナ入力はIME変換中に `oninput` が発火するバグがある → `compositionstart`/`compositionend` で変換中フラグを管理し、変換確定後に `hiraToKata()` を呼ぶ（`layouts/member.blade.php` でグローバル処理済み）
- `alert()` を Promise の `.then()/.catch()` 内で呼ぶとブラウザにブロックされる → `document.execCommand('copy')` で同期コピー後に `alert()` を呼ぶ
- コピーボタンは必ず同期処理 + `alert('コピーしました')` のセットで実装
- **ログイン済みユーザーが自分のログイン画面を開くと無限リダイレクトループ（`ERR_TOO_MANY_REDIRECTS`）になるバグがあった**（2026-08-31発見）。アプリに`dashboard`/`home`という名前のルートが存在しないため、`guest:xxx`ミドルウェアの既定リダイレクト先（`RedirectIfAuthenticated`）が常に`/`になり、`/`は`admin.login`へリダイレクトする作りだったのが原因。新しいガード（`web`/`liff`/`ad_agency_share`等）やログイン画面を追加する時は、`bootstrap/app.php`の`redirectUsersTo()`にそのガードの遷移先を必ず追加すること（`redirectGuestsTo()`と対になる設定、片方だけ設定すると再発する）
- SSHの秘密鍵は `C:\Users\user\.ssh\xserver.key`
- STGのDBをtinker経由で操作するときは、PowerShellからの直接実行は特殊文字で失敗する。PHPファイルをSCPで転送して `php8.3 /home/mkgrp/bimoni/xxx.php` で実行するのが確実（`/tmp/` はパスが解決できない）
- STGのcrontab編集は `crontab -e`（viが開く）ではなく PHP経由で: `php8.3 -r "file_put_contents('/tmp/nc.txt', '...' . PHP_EOL); passthru('crontab /tmp/nc.txt');"`
- 再応募（cancelled→update）時に古いLineMessageJobが残存する問題 → update前に `status='canceled'` に更新すること
- **LINE送信失敗の原因が追えない問題を修正（2026-10-30）**: `LineMessagingService::sendPush()`は以前、成功/失敗のbool・固定文字列しか記録しておらず、LINE Messaging APIが実際に返したエラー内容（追加メッセージのquota超過・トークン不正等）が一切分からなかった（スタンダードプランで月30,000通の無料枠を使い切り追加メッセージ課金に入っているのに自動送信が失敗する、という本番障害で発覚）。`sendPush()`失敗時にレスポンスのstatus+`message`（無ければbody全文）を`$this->lastError`（public プロパティ）にセットし、`LineNotification.error_message`（新規カラム）にも保存するよう修正。`line:send-messages`コマンド（`SendLineMessages`）も`LineMessageJob.error_message`に固定文字列「送信失敗」ではなく`$lineService->lastError`を保存するよう変更
  - **ハマりポイント①**: マイグレーションで`error_message`カラムを追加したが`LineNotification.$fillable`に追加し忘れており、値が黙って保存されずnullのままになっていた（`php -l`では検知できないタイプのバグ）
  - **ハマりポイント②（本命）**: `admin/notifications/line`（`LineNotificationController`、LINE通知の送信履歴・個別送信・失敗分の再送信/対応済みを扱う管理画面）の`resend()`が、`LineMessagingService`を経由せず**独自にHTTPリクエストを直書き**していたため、上記の修正が一切効いていなかった（打診モーダルの件と同種の「同じ機能が複数箇所に重複実装されている」パターン）。`resend()`だけ`sendPush()`を直接呼ぶと再送信のたびにログ行が増えてしまう（この画面は既存1行を更新する設計のため）ので、HTTPリクエスト自体は直書きのまま維持しつつ、エラー内容の記録ロジックだけ`sendPush()`と同じ形式に揃えた。管理画面側（`admin/notifications/line.blade.php`）にも`error_message`を失敗バッジの下に表示するようにした
- ライトボックスは純JS実装（`openLightbox(src)` / `closeLightbox()`）、クリックまたはEscで閉じる。回収詳細・報告詳細で使用
- CSVインポートはBOM付きUTF-8（`"\xEF\xBB\xBF"`プレフィックス）でExcel対応
- ¥・カンマ除去は `preg_replace('/[^\d]/', '', $value)` を使う
- Carbon の `whereBetween` で同一オブジェクトに `startOfMonth()` → `endOfMonth()` と連続して呼ぶと両方が月末になるバグ → 必ず `copy()` を使う
- MonitorReport を全削除すると Application の status が `reported` のまま残る。再報告は可能だがマイページ表示がおかしくなるので application の status も `completed` に戻す必要がある
- MySQLの `SUM(条件式)`（例: `SUM(continuation_response = "possible")`）は、集計対象の全行で条件式がNULL評価される場合（比較対象カラム自体がNULLなど）に**SUM結果もNULLを返す**。PHP側で`int`型引数に渡すとTypeErrorで500になる（本番で実際に発生）→ `COALESCE(SUM(...), 0)` で必ず0にフォールバックする
- 全案件横断ページと案件別ページのように**同じ機能（打診モーダル等）が複数のBladeファイルに重複実装されている箇所がある**。片方だけ直して満足せず、`grep`で同名の関数・同じルートへのフォーム送信がないか横断確認すること（コース選択欄の実装漏れで一箇所だけ機能しない事故が起きた）
- 動的な値をJSに埋め込むとき、Bladeの`{{ }}`は生の`{{`/`}}`文字を含む文字列（プレースホルダーコード等）と衝突してコンパイルエラーになる。`@json()`（`<script>`タグ内でJS変数に代入する形）か、複数箇所で使うなら`String.fromCharCode(123)`等で中括弧をJS側组み立てにする
