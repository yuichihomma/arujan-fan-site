# 特別回の管理

対象機能: 「特別回の管理」画面。実装: `app/Http/Controllers/Admin/AdminSpecialArchiveController.php`。ルート: `admin.archives.special.*`（`routes/web.php:54-61`）。

## 1. 「特別回」の実体

独立したモデルではなく、`ArchiveSection.section_type = 'special'` という値で表現される（日付をまたぐ「まとめ」は7章）（旧名 `external`。`2026_06_20_000001_rename_external_archive_sections_to_special.php` でリネーム）。通常の0次会〜4次会と同じ `ArchiveSection` テーブルを使う。

## 2. 一覧（`index()`, `15-34`）

`section_type = 'special'` かつ `special_series_id` が空（1日だけの特別回。まとめの区切りは出さない、`24行目`）かつ `whereHas('members')`（参加者が1人以上登録済み）の `ArchiveSection` を `onedayarchive`・`members` 付きでイベント日降順に一覧表示。

## 3. 新規登録・追加登録（`store()`, `78-180`）

同じ `store()` が、上部の「新規登録」フォームと、各特別回の「参加者を追加」フォーム（既存の `game_genre`・`tournament_name` を hidden で送り直す）の両方から使われる。

バリデーション:
- `event_date`: required, date
- `game_genre` / `tournament_name`: nullable, string, max:255
- `members.*.selected` / `members.*.video_url`（video_urlはmax:2048）
- `members.*.no_stream` / `members.*.url_expired` / `members.*.members_only`（設計書11.13。下の「参加者の印」）

登録ルール:
1. 対象日に参加者ありの1日だけの特別回セクション（`special_series_id` が空）が既にあるかを先に調べる（`88-93`）。あれば「追加登録」扱い。
2. **追加登録でない場合に限り、対象日にすでに通常アーカイブ（`Onedayarchive::hasNonSpecialContent()` が true）が存在すれば登録を拒否**（`63行目`）。通常アーカイブしか無い日に特別回を新しく立てることはできない。追加登録は、同じ日に通常アーカイブがあっても拒否しない。
3. **選択メンバーが1人以上必要**（ただし、登録済みの特別回に候補だけを入れて保存するとき（`approved_candidates` がある追加登録）は0人でもよい。`AdminSpecialArchiveController.php:127`）（`72-76`）。さらに追加登録でない場合に限り、`Member::hasEnoughMainMembers($selectedIds)` を満たす必要がある。満たさない場合「アルジャンのメインメンバーが2人以上いないと登録できません」で拒否（`81-85`）。
4. 対象日の `Onedayarchive` が無ければ空の公式フィールドで新規作成し、`ArchiveSection` を `section_title = '特別回'`・`special_series_id = null` で `firstOrCreate`（`140-143`。同じ日のまとめの区切りには入れない）。`game_genre` と `tournament_name` は送信値で上書きする（未入力なら空文字）。
5. メンバーのpivotデータは `sync` ではなく **`syncWithoutDetaching`** を使う（既存参加者を消さないため）。中身は `memberPivot()` で作る（下の「参加者の印」）。
6. 候補ポップアップで「フォームに入れた」候補（`approved_candidates`）は、保存できたときに承認にする。そのうえで、候補の本人がこの特別回にURLなしで入っていれば、候補のURLを入れる（`ArchiveCandidate::fillEmptyUrlIn()`、`app/Models/ArchiveCandidate.php:64`。設計書11.5）。入力済みのURLと、印（下の「参加者の印」）がある人は変えない。「参加者を追加」のフォームは登録済みの人を足さないため、これが無いと本人のURLが捨てられる。

## 4. 更新（`update()`, `182-216`）

対象セクションの `section_type` が `'special'` でなければ404（`184`）。`game_genre`・`tournament_name` と、各メンバーの `video_url` と印（`updateExistingPivot`、中身は `memberPivot()`）を更新できる。

### 参加者の印（設計書11.13）

- 日別編集画面と同じ「配信なし」「URL有効期限切れ」「メンバー限定のためURLなし」（`archive_section_member` の `no_stream`・`url_expired`・`members_only`）を、特別回の参加者にも付けられる。登録済みの特別回の参加者行（`resources/views/admin/archives/special.blade.php`）と、新規登録・参加者を追加のフォーム（JSの `setupMemberSelector()`）の両方にチェックがある。文言は `index()` の `$specialMarkLabels`（`AdminSpecialArchiveController.php:57`）。
- 画面: 3つは1つだけ選べる。チェックするとURL欄は空になり、灰色で入力できなくなる（`special.blade.php` の `.special-mark` の change 処理）。
- 保存: `memberPivot()`（`AdminSpecialArchiveController.php:222`）。印は「配信なし」→「URL有効期限切れ」→「メンバー限定」の順に1つだけ立て、立てたら `video_url` は null。保存すると `needs_review` は外す。
- 「URL未入力のメンバーが○人います」（`special.blade.php:128`）と「未入力メンバーの動画をチャンネルから探す」の対象から、印のある人を外す。

## 5. 未入力メンバーのURL探索（`fillMissingUrls()`, `324-356`）

参加者として選択済みで `video_url` が空で、印（上の「参加者の印」）の無いメンバーについて、`ParticipantComputationService::findMemberVideoForDate()` で本人の配信をその日（当日0:00〜翌9:00）の範囲から探す。タイトルか概要欄に**「アルジャン」を含む本人の配信がちょうど1件だけ**見つかれば、そのURLを `needs_review = false` で保存する（`findSingleMemberVideoForDay()`, `app/Services/Archive/ParticipantComputationService.php:566`。`fetchCandidates()` を `$requireArujanTag = true` で呼ぶ）。タグなしの配信は数えない。数える前に、同じ動画（配信サービス＋動画ID、`videoKey()`, `ParticipantComputationService.php:603`）の重なりを除く（2026-12-19から、設計書11.16。`findMemberVideoInWindow()`, `:458` も同じ）。Webリクエスト内で同期実行される（ジョブ化されていない）。人数が多いと1分を超えて画面だけ504になるが、サーバでは最後まで動いて保存される（設計書 未決 #14）。

同じ `findSingleMemberVideoForDay()` は、特別回の「この動画から参加者を抽出する」でも使われる。ゲームジャンルが未入力、またはジャンル一致で確定できなかった候補に対する最後の裏付け手段で、条件は上と同じ（タグ付き配信がちょうど1件）。タグを必須にしているのは、概要欄に名前が載っているだけの人の、同じ日の無関係なソロ配信を裏付けと誤認しないため。

## 6. 通常アーカイブとの関係

`app/Models/Onedayarchive.php`
- `hasNonSpecialContent()`（`31-37`）: 特別回以外の `section_type` で、かつ参加者が1人以上いるセクションが存在するか。空セクション（参加者0人）はカウントしない。

以前は `hasSpecialSection()` で「特別回のある日は通常アーカイブ編集画面で編集・保存できない」ようにしていたが、削除された。現在は通常アーカイブ編集画面（`AdminArchiveController::edit()`, `app/Http/Controllers/Admin/AdminArchiveController.php:141-144`）が特別回のある日付でも開けて、特別回編集画面へのボタンを表示する。そのため、**1日に通常アーカイブと特別回が共存しうる**。

## 候補ポップアップ

特別回の管理画面でも、取り込み済みの候補（`archive_candidates`）から参加メンバーを入れられる（2026-12-06〜、設計書11.5）。詳細は [07-archive-candidates.md](07-archive-candidates.md#特別回の管理画面adminarchivesspecial)。

## 7. 日付をまたぐ特別回（まとめ）（設計書11.11、2026-12-08〜）

実装: `app/Http/Controllers/Admin/AdminSpecialSeriesController.php`、`app/Services/Archive/SpecialSeriesService.php`。画面: `/admin/archives/special-series`（ルート `admin.archives.special-series.*`）。

- 実体: `special_series`（名前・ゲーム）と、特別回の区切りの `archive_sections.special_series_id`。区切りは実際の配信日ごとに、企画名の無いものが1つと、企画（下の「企画ごとの区切り」）ごとに1つ（`SpecialSeriesService::sectionFor()`, `307`）。同じ日に、通常の区切り・1日だけの特別回・まとめの区切りが並びうる。
- 登録（`addEntries()`, `SpecialSeriesService.php:41`）: 「メンバー＋動画URL＋印＋日付」の行ごとに登録する。**メインメンバー2人以上・通常アーカイブがある日は不可、のルールはかけない**。メンバーが空の行は無視（コントローラー）。日付が空ならYouTubeの動画の配信開始日時から決める（`resolveDates()`, `225`。`fetchVideosByUrls()` = `videos.list`。`search.list` は使わない）。**9:00より前に始まった配信は前の日**（`streamDate()`, `252`）。日付が決まらない行が1つでもあれば、何も保存せずに行ごとのエラーを返す。pivotは `syncWithoutDetaching`（同じ人・同じ区切りなら上書き）。印（`mark`: 配信なし・URL切れ・メン限。2026-12-27〜）を選ぶとURLは空、印なしで登録すると印は外れる。
- まとめの区切りの大会名・ゲームは、まとめの名前・ゲームと同じ。まとめを変えると全部の区切りに反映する（`updateSeries()`, `197`）。ただし企画名のある区切りには、大会名だけ反映してゲームは変えない。ゲームは `Game::isSelectableName` を通す。
- 参加者を外す（`removeMember()`, `211`）: 区切りが空になったら区切りを消し、その日に区切りが無く、公式配信・公式編集動画のURLも無ければ開催日も消す（`deleteSectionIfEmpty()`, `332`）。
- まとめに移す（特別回の管理画面の各特別回、`attachSection()` → `moveSectionToSeries()`, `148`）: 既存か新しいまとめを選ぶ。元の区切りをそのまとめの区切りにし（元の日にそのまとめの区切りがすでにあればそちらへ寄せる）、参加者ごとに動画の配信日を調べて別の日の区切りへ移す。pivotの印（URL・要確認・配信なし・URL切れ・メン限）はそのまま移す。配信日が分からない参加者は元の日に残る。
- 日別編集画面は、その日の特別回（参加者がいるもの）を全部、名前と人数つきで並べる。「特別回の編集画面を開く」は、まとめの区切りなら、まとめの画面のその区切りへ飛ぶ（`resources/views/admin/archives/edit.blade.php:228`）。

### 企画ごとの区切り（設計書11.23、2026-12-27〜）

24時間リレーのように、同じ日に企画と出演者が何度も替わるときに使う。

- 企画名は `archive_sections.section_title` に入れる（列は増やしていない）。空と「特別回」は企画名なし（`ArchiveSection::programName()`, `app/Models/ArchiveSection.php:40`）。企画名があるのは、まとめの区切り（`special_series_id` あり）だけ。
- 同じまとめ・同じ日でも、企画名が違えば別の区切りになる。同じ人が別の企画にそれぞれの動画で入れる。企画名はDBではなくPHPで比べる（DBの比較は「ハ」と「バ」などを同じとみなすことがあるため。`findSection()`, `266`）。
- 企画名を入れて登録すると、全員が同じ日に入る（`programDate()`, `91`）。日付は、入れた日付 → 登録済みの企画の日 → 一番早い動画の配信日、の順に決める。日付が2つ以上ある・日付が分からない・同じ人が2行ある、のどれかなら何も保存しない。
- ゲームは企画ごとに持つ。登録のときのゲームは、企画を新しく作るときだけ使い、登録済みの企画のゲームは変えない。企画名が無いのにゲームだけ入れるとエラー（`validateProgram()`, `AdminSpecialSeriesController.php:181`）。
- 企画名とゲームは、まとめの画面の下の一覧で直せる（`updateSection()` → `updateProgram()`, `123`。ルート `admin.archives.special-series.sections.update`）。同じ日に同じ名前は作れない。企画名を空にすると企画名なしに戻り、ゲームはまとめと同じになる。
- 並び順は登録した順（区切りのID順）。管理画面も公開用のデータも同じ。
- 管理のカレンダーは、特別回を大会名で出す（ゲーム欄が空でも出す）。企画があるまとめは「大会名（○企画）」と1つにまとめる（`resources/views/admin/archives/index.blade.php:194`）。
- 旧サイトの公開ページ（`resources/views/calendar/`）には、大会名も企画名も出ない。
