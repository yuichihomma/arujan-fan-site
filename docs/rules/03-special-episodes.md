# 特別回の管理

対象機能: 「特別回の管理」画面。実装: `app/Http/Controllers/Admin/AdminSpecialArchiveController.php`。ルート: `admin.archives.special.*`（`routes/web.php:54-61`）。

## 1. 「特別回」の実体

独立したモデルではなく、`ArchiveSection.section_type = 'special'` という値で表現される（旧名 `external`。`2026_06_20_000001_rename_external_archive_sections_to_special.php` でリネーム）。通常の0次会〜4次会と同じ `ArchiveSection` テーブルを使う。

## 2. 一覧（`index()`, `15-34`）

`section_type = 'special'` かつ `whereHas('members')`（参加者が1人以上登録済み）の `ArchiveSection` を `onedayarchive`・`members` 付きでイベント日降順に一覧表示。

## 3. 新規登録・追加登録（`store()`, `39-124`）

同じ `store()` が、上部の「新規登録」フォームと、各特別回の「参加者を追加」フォーム（既存の `game_genre`・`tournament_name` を hidden で送り直す）の両方から使われる。

バリデーション:
- `event_date`: required, date
- `game_genre` / `tournament_name`: nullable, string, max:255
- `members.*.selected` / `members.*.video_url`（video_urlはmax:2048）

登録ルール:
1. 対象日に参加者ありの特別回セクションが既にあるかを先に調べる（`54-58`）。あれば「追加登録」扱い。
2. **追加登録でない場合に限り、対象日にすでに通常アーカイブ（`Onedayarchive::hasNonSpecialContent()` が true）が存在すれば登録を拒否**（`63行目`）。通常アーカイブしか無い日に特別回を新しく立てることはできない。追加登録は、同じ日に通常アーカイブがあっても拒否しない。
3. **選択メンバーが1人以上必要**（`72-76`）。さらに追加登録でない場合に限り、`Member::hasEnoughMainMembers($selectedIds)` を満たす必要がある。満たさない場合「アルジャンのメインメンバーが2人以上いないと登録できません」で拒否（`81-85`）。
4. 対象日の `Onedayarchive` が無ければ空の公式フィールドで新規作成し、`ArchiveSection` を `section_title = '特別回'` で `firstOrCreate`。`game_genre` と `tournament_name` は送信値で上書きする（未入力なら空文字）。
5. メンバーのpivotデータは `sync` ではなく **`syncWithoutDetaching`** を使う（`119行目`: 既存参加者を消さないため）。

## 4. 更新（`update()`, `126-160`）

対象セクションの `section_type` が `'special'` でなければ404（`128-130`）。`game_genre`・`tournament_name` と各メンバーの `video_url`（`updateExistingPivot`）のみ更新可能。

## 5. 未入力メンバーのURL探索（`fillMissingUrls()`, `241-273`）

参加者として選択済みで `video_url` が空のメンバーについて、`ParticipantComputationService::findMemberVideoForDate()` で本人の配信をその日（当日0:00〜翌9:00）の範囲から探す。タイトルか概要欄に**「アルジャン」を含む本人の配信がちょうど1件だけ**見つかれば、そのURLを `needs_review = false` で保存する（`findSingleMemberVideoForDay()`, `app/Services/Archive/ParticipantComputationService.php:558`。`fetchCandidates()` を `$requireArujanTag = true` で呼ぶ）。タグなしの配信は数えない。Webリクエスト内で同期実行される（ジョブ化されていない）。

同じ `findSingleMemberVideoForDay()` は、特別回の「この動画から参加者を抽出する」でも使われる。ゲームジャンルが未入力、またはジャンル一致で確定できなかった候補に対する最後の裏付け手段で、条件は上と同じ（タグ付き配信がちょうど1件）。タグを必須にしているのは、概要欄に名前が載っているだけの人の、同じ日の無関係なソロ配信を裏付けと誤認しないため。

## 6. 通常アーカイブとの関係

`app/Models/Onedayarchive.php`
- `hasNonSpecialContent()`（`31-37`）: 特別回以外の `section_type` で、かつ参加者が1人以上いるセクションが存在するか。空セクション（参加者0人）はカウントしない。

以前は `hasSpecialSection()` で「特別回のある日は通常アーカイブ編集画面で編集・保存できない」ようにしていたが、削除された。現在は通常アーカイブ編集画面（`AdminArchiveController::edit()`, `app/Http/Controllers/Admin/AdminArchiveController.php:139-142`）が特別回のある日付でも開けて、特別回編集画面へのボタンを表示する。そのため、**1日に通常アーカイブと特別回が共存しうる**。

## 候補ポップアップ

特別回の管理画面でも、取り込み済みの候補（`archive_candidates`）から参加メンバーを入れられる（2026-12-06〜、設計書11.5）。詳細は [07-archive-candidates.md](07-archive-candidates.md#特別回の管理画面adminarchivesspecial)。
