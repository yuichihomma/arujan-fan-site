# カレンダーアーカイブ編集（セクション構成・関連ルール）

対象機能: 「カレンダーアーカイブ編集」画面。実装の中心は `app/Http/Controllers/Admin/AdminArchiveController.php`（`CalendarController.php` ではない点に注意。`CalendarController` は公開側の閲覧専用）。

## 1. データモデル

- `Onedayarchive`（`app/Models/Onedayarchive.php`）: 1日単位のアーカイブ本体。`event_date`, `no_stream`, `title`, `official_title`, `official_video_url`, `official_edited_title`, `official_edited_video_url`, `thumbnail_url`, `description` を持つ。`sections()` で `ArchiveSection` に1対多。
- `ArchiveSection`（`app/Models/ArchiveSection.php:8-16`）: 1日の中の区分（0次会〜4次会・特別回）。`onedayarchive_id`, `section_type`, `game_genre`, `section_title` が fillable。**`video_url` カラムはマイグレーション（`2026_04_18_035952_add_video_url_to_archive_sections_table.php`）で追加されているが `$fillable` に含まれず、`AdminArchiveController` からも書き込まれていない未使用カラム**。実際の動画URLはメンバーごとの中間テーブルに持つ（下記）。
- `archive_section_member` ピボット: `video_url`, `needs_review`, `review_reason`（`2026_07_23_222758`）, `no_stream`（`2026_08_14_094327`）。`no_stream` は「参加したが配信なしと確認済み」を表し、単に `video_url` 未入力の状態と区別するためのフラグ。

## 2. セクション種別と時間帯

`section_type` の正式な値は `AdminArchiveController::SECTION_CONFIGS`（`AdminArchiveController.php:16-22`）で定義:

| section_type | 表示名 |
|---|---|
| pre | 0次会 |
| primary | 1次会 |
| secondary | 2次会 |
| third | 3次会 |
| fourth | 4次会 |
| special | 特別回（別コントローラで管理、[03-special-episodes.md](03-special-episodes.md)） |

時間帯の境界は `app/Services/Archive/SectionTimeWindows.php`（イベント日0:00からの分オフセット）:

| section_type | 範囲 |
|---|---|
| pre | 960〜1230分（16:00〜20:30） |
| primary | 1260〜1410分（21:00〜23:30） |
| secondary | 1410〜1530分（23:30〜翌1:30） |
| third | 1530〜1650分（翌1:30〜翌3:30） |
| fourth | 1650〜1920分（翌3:30〜翌8:00） |

`MIN_OVERLAP_MINUTES = 10` で境界付近の誤判定をガード。`special` はこの時間窓ロジックの対象外（クラスのdocblockに明記）。

## 3. 急遽不参加（ArchiveSectionAbsentMember）

`app/Models/ArchiveSectionAbsentMember`。`event_date` + `section_type` + `member_id` の組でユニーク（`2026_08_14_160033_create_archive_section_absent_members_table.php:14-19`）。

存在理由（モデルのdocblockより）: 参加者抽出を再実行すると、他メンバーの動画概要欄に名前が残っている限り、一度手動で外したメンバーが何度でも復活してしまう。これを恒久的に抑止するための除外リスト。

- `AdminArchiveController::markAbsent()`（`AdminArchiveController.php:576`）: `section_type`（5種のみ）と `member_id` を検証し、`firstOrCreate` で登録。すでにその枠に保存済みなら pivot からも `detach`。組が分かれている2次会では、押した組（`section_key`）からだけ外す（10章）。急遽不参加の記録そのものは、組ではなく `section_type` ごと。
- `ParticipantComputationService.php:104-114`: 抽出候補を作る際、対象日・セクションの絶対不参加リストに載っているメンバーIDを除外する。→ [01-archive-extraction.md](01-archive-extraction.md#4-急遽不参加による除外)

## 4. ゲームジャンル

- `Game`（`app/Models/Game.php`）: `name` のみの単純なマスタ。`GameSeeder` で投入。
- `GameGenreInferenceService`（`app/Services/GameGenreInferenceService.php`）: 動画のタイトル・概要欄（定型文除去後）・タグを対象に、`Game.name` と18タイトル分のエイリアス（`125-144`、例: Among Us/VALORANT/Apex/Minecraft 等の日本語表記ゆれ）にスコアを付けてマッチング。
  - タイトル一致 +100 / タグ一致 +70 / 概要欄一致 +25（ただし **Among Usの概要欄一致だけ +5** — 定型文による誤検出を避けるための特別扱い、`65行目`）。
  - キーワードは長い順に評価（`uasort`, `100行目`）し、「マリオカート」等の短い部分一致による衝突を防ぐ。
  - 最高スコアのジャンルを採用（同点時は配列順に依存、明確な優先順位はない）。
- `AdminArchiveController::autofillGames()`（`AdminArchiveController.php:399`）は、**`game_genre` が空、または文字列 `'Among Us'` のときだけ**推定結果で上書きする（手動設定済みの他ジャンルは保護される）。同じ日のほかの組と同じゲームになるときは上書きしない（10章）。

### ゲーム欄（検索して選ぶ・その場で登録、2026-12-06〜、設計書11.6）

- 日別編集画面の0次会〜4次会のゲーム欄と、特別回の管理画面のゲーム欄（新規登録・登録済み）は、共通の部品 `resources/views/admin/archives/partials/game-picker.blade.php` を使う（`edit.blade.php:172`、`special.blade.php:62, 156`）。送るのは入力欄の文字そのもの。
- 文字を打つと登録済みのゲームを部分一致で絞り込む（`game-picker.blade.php:98`）。比べるときは全角半角・大文字小文字・空白を無視する。一覧に無ければ「『○○』を新しいゲームとして登録」を出し、押すと `POST /admin/games`（`GameController.php`）でその場で登録して選ぶ（`game-picker.blade.php:74`）。ゲームの登録はフォームの保存を待たない。
- 欄から離れたとき、表記ゆれだけが違う登録済みの名前があればそちらに直す（`game-picker.blade.php:133`）。
- ゲームの登録（`GameController.php:19`）: 表記ゆれだけが違う登録済みのゲーム（`Game::findSameName()`、`Game.php:23`）があれば新しく作らず、そちらを返す（`created: false`）。比べる形は `Game::normalizeName()`（`Game.php:15`。`mb_convert_kana` の `asKV`＋小文字＋空白除去）。
- 保存のとき、ゲーム欄は「空（未設定）」「登録済みのゲームの名前と完全一致」「今の値から変えていない」のどれかでなければエラー（`Game::isSelectableName()`、`Game.php:34`。呼び出しは `AdminArchiveController.php:239`、`AdminSpecialArchiveController.php:100, 183`）。「変えていない」を通すのは、旧DBにゲームに無い名前（GeoGuesser・アルジャン大運動会・アルジャン大運動会練習、2026-12-06時点）が入った区切りをそのまま保存できるようにするため。そういう欄は画面で「⚠ ゲームに未登録の名前です」と出る。
- 「ゲーム内容と参加メンバーを抽出する」でゲーム名が入るのは、欄が空のときだけ（`edit.blade.php:1030`）。入れたあと欄の確認を走らせるので、未登録の名前なら赤く出て、登録するまで保存できない。

## 5. 公式編集動画

`Onedayarchive` の `official_edited_title` / `official_edited_video_url` に1日1件だけ保持（各セクションのメンバー別 `video_url` とは別物）。`official_edited_video_url` は `app/Rules/OfficialYoutubeChannelUrl.php` でバリデーションされる（`AdminArchiveController.php:173`）が、無編集版の `official_video_url` にはこのバリデーションはかかっていない。

公式チャンネルの動画を候補にして選ぶ仕組み（日別編集画面の「公式の候補」ボタン、過去分の一覧）は [07-archive-candidates.md](07-archive-candidates.md) の「公式編集動画の候補」。

## 6. 本登録時の「メインメンバー2人以上」ルール（2026-12-06に外した）

`AdminArchiveController::update()` には、新規にセクションを登録するとき「1次会はメインメンバー2人以上、0次会・2次会以降はハッチャンがいるか2人以上」を要求するチェックがあったが、**2026-12-06に外した**（設計書 `docs/rebuild/design.md` 11.2）。今は日別編集画面から何人・誰でも保存できる。

- `Member::hasEnoughMainMembers()`（`app/Models/Member.php`）は残っていて、特別回の登録（[03-special-episodes.md](03-special-episodes.md)）と `routes/console.php` のコマンドで使われている。
- `Member::hasEnoughMembersOrHacchan()` は、この変更で**どこからも呼ばれなくなった**（コードは残っている）。

## 7. 開いたあとに変わった日の保存を止める（2026-12-26〜、設計書11.20）

日別編集画面は、その日の内容を丸ごと置き換えて保存する。開いたあとに登録が変わっていたら、保存を止める。

- `app/Services/Archive/DayEditFingerprint.php`: その日の内容の「しるし」（sha1）を作る。公式動画・サムネイル・説明・配信なしと、0次会〜4次会のゲーム欄・参加者・URL・印（配信なし・期限切れ・メンバー限定）が対象。2次会の組が分かれている日は、全部の組が対象（10章）。「仮完了」「完了」と要確認の印は含まない。
- `AdminArchiveController::edit()`（`AdminArchiveController.php:246`）が `loadedFingerprint` を画面に渡し、`edit.blade.php:81` の隠し項目 `loaded_fingerprint` に入る。
- `AdminArchiveController::update()`（`AdminArchiveController.php:288`）は、送られたしるしが今の内容と違えば何も保存せず、編集画面へ戻して「保存していません」と出す。しるしが無い保存は、登録が空の日のときだけ通る。
- `markAbsent()`（`:525`）と `removeMember()`（`:553`）はその場でDBを変えるので、変更の前後のしるしを返す。画面の `followFingerprint()`（`edit.blade.php:356`）は、手元のしるしが変更前と同じときだけ新しいものに置き換える。

## 8. 配信の開始・終了時刻と、枠の時間帯の表示（2026-12-27〜、設計書11.22）

見るためだけの表示。DBには保存せず、枠の移動や警告もしない。日別編集画面だけで、特別回の画面とアーカイブ取得の確認画面には無い。

- 枠の名前の下の時間帯: `SectionTimeWindows::windowLabel()`（`SectionTimeWindows.php:30`）を `edit.blade.php:151` で出す。
- 動画URL欄の下の時刻: 画面が開いたあとに `refreshVideoTimes()`（`edit.blade.php:369`）が、`http` で始まるURLをまとめて `POST /admin/archives/{date}/video-times`（`AdminArchiveController::videoTimes()`、`AdminArchiveController.php:560`）へ送り、返ってきた文をそのまま出す。URLを打ち直したときは0.8秒待ってから送る。一度出したURLと問い合わせ中のURLは送り直さない。URLが空の人には出さない。
- 文は `app/Services/Archive/VideoTimeLookup.php` が作る。時刻は `SectionTimeWindows::clockLabel()`（`:46`）で、当日は「22:44」、次の日は「翌5:01」、前の日は「前日23:50」、それ以外は「4/22 23:01」。
  - 終わった配信「配信 22:44〜翌5:01（6時間17分）」、配信中「配信 21:00〜（配信中）」、予約「配信前（予定 21:00）」、生配信ではない動画「生配信ではない動画（投稿 4/21 18:00）」、取れないとき「時刻を取得できませんでした」。
  - 終わっているのに終了時刻が無いYouTubeの配信は、開始時刻に動画の長さを足す。
- YouTubeは `videos.list` を直接呼ぶ（50本まで1ユニット）。ツイキャスは `TwitcastingArchiveFetcher::fetchVideoTimes()`（`:147`）、Twitchは `TwitchArchiveFetcher::fetchVideoTimes()`（`:183`。終わりが10分以内なら配信中とみなす）。OPENRECなどほかのサービスは調べない。
- 終わった配信と投稿された動画は30日間キャッシュする。配信中・予約・見つからないものはキャッシュしない。
- 失敗のログには、APIキー入りのURLが混ざらないよう、例外の種類とHTTPの状態だけを残す。
- テスト: `tests/Feature/Archive/DayEditVideoTimesTest.php`

## 9. その他のコントローラ

- 管理のカレンダー（`AdminArchiveController::index()`、`resources/views/admin/archives/index.blade.php`）の特別回の出し方は [03-special-episodes.md](03-special-episodes.md) の7章。
- 管理のカレンダーの「配信なしにする」ボタン（`index.blade.php:264`）は、日の行が無い日と、行があっても区切りが無く、`no_stream` でも仮完了・完了でもない日に出す（公式の動画だけが毎日の取り込みで入った日のため。設計書11.9）。
- 「取り消す」（`AdminArchiveController::markNoStream()`、`AdminArchiveController.php:113`）は、参加者がいる区切りが無ければ日の行ごと消して「未登録」に戻す。ただし `official_video_url` か `official_edited_video_url` がある日は行を残し、`no_stream` だけ外す。
- `CalendarController.php`: 公開側カレンダー閲覧のみ（読み取り専用）。`no_stream=false` の `Onedayarchive` を月表示、Among Usセクションを含む日をハイライト。
- `HomeController.php`: トップページ用に最新動画をYouTube Data APIから取得（`YOUTUBE_API_KEY`/`YOUTUBE_CHANNEL_ID` 環境変数使用）。DBアクセスなし。
- `MemberController.php`: メンバー一覧を main/sub/guest に分類して表示。Among Us参加記録から初回・最終参加日を算出（一般セクション参加ではなく `AmongusRecord` 経由のみ）。
- `YoutubeController.php`: **`routes/web.php` に一切登録されておらず未使用（デッドコード）**。`HomeController` とほぼ同一処理をチャンネルIDのハードコードで行っている。

## 10. 同じ日の2次会を組ごとに分ける（2026-12-29〜、設計書11.24）

同じ日に `section_type = 'secondary'` の `archive_sections` を2つ以上置ける。分けられる種類は `ArchiveSection::GROUPABLE_TYPES`（`ArchiveSection.php:13`、今は2次会だけ）。表の列は増やしていない。

- 並び順: 区切りのID順（登録した順）。先頭が1組目。`Onedayarchive::groupsOf()`（`Onedayarchive.php:34`）で組の一覧、`isSplit()`（`Onedayarchive.php:40`）で2組以上かを見る。
- 画面の行: `sectionRows()`（`AdminArchiveController.php:256`）が作る。送信のキーは、1組目が `secondary`、2組目からが `secondary-<区切りのID>`、これから足す組が `secondary-new`。「2次会にもう1組足す」（`edit.blade.php:141`）で新しい行を開き、「この組をやめる」（`edit.blade.php:158`）で閉じる。1回の保存で足せるのは1組。
- 2組目からの保存: `resolveExtraGroups()`（`AdminArchiveController.php:647`）で先に確かめ、次のどれかなら何も保存しない。
  - ゲームが空・未登録の名前、同じ日のほかの組（画面から送られてこなかった組も含む）と同じゲーム（表記ゆれは同じとみなす）。
  - 新しい組なのに参加者がいない。
  - 区切りがその日の2組目以降として見つからない。
  - 参加者を全員外そうとした組に、Among Usの成績（`amongus_records` など）が付いている。
- 2組目からは、参加者を全員外して保存すると区切りごと消える。1組目は空でも残る。画面から送られてこなかった組は変えない。
- 同じ人が両方の組に入ってよい。
- 「削除」（`removeMember()`、`AdminArchiveController.php:605`）と「急遽不参加」は `section_key` で押した組だけを変える（`sectionForKey()`、`AdminArchiveController.php:626`）。区切りが見つからなければ404。`secondary-new` は、まだ保存していないので何も外さない。
- 送信前にも同じ確認を画面で行う（`groupProblem()`、`edit.blade.php:899`）。
- 管理のカレンダーは、ゲームを組の数だけ並べる（`index.blade.php:222`）。アーカイブ取得とその確認画面は、分かれている日だけ「2次会（ゲーム名）」と出す（`ArchiveImportController.php:263`）。
- 分かれている2次会には自動で入れない: 確かな候補の自動入力（`CandidateAutofill.php:45`）、「ゲーム内容と参加メンバーを抽出する」（`ParticipantComputationService.php:235`）、`youtube:sync-hashtag-archives`（`console.php:523`）、`archives:import-design-sheet`（`console.php:747`）。
- 旧サイトの公開カレンダー（`resources/views/calendar/index.blade.php`）は組を並べない。
