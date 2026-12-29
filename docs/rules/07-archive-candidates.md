# 07. 候補ポップアップ（archive_candidates）

設計書: [docs/rebuild/design.md](../rebuild/design.md) 11章。2026-12-06 実装。

## 候補の置き場

- テーブル `archive_candidates`（`database/migrations/2026_12_06_000000_create_archive_candidates_table.php`）。確定データ（`archive_section_member`）とは別。
- `video_id` は一意。`section_type` は `pre`〜`fourth`・`special`、時間帯外は `null`。
- `status` は `pending`（未判定）/ `approved`（承認）/ `rejected`（却下）/ `held`（保留）。表示名は `app/Models/ArchiveCandidate.php` の `STATUS_LABELS`。

## 取り込み（`archives:import-candidates`）

- コマンド: `routes/console.php:631`。本体: `app/Services/Archive/CandidateImportService.php`。YouTube APIは呼ばない。
- 読むのは判定案CSV（`prototype/youtube-collector/candidates-review.csv` など）。必須の列は `REQUIRED_COLUMNS`。
- 推定配信枠（0次会〜4次会・特別回）を `section_type` に変える。それ以外（時間帯外）は `null`（`CandidateImportService.php:83`）。
- メンバー名がメンバーに無い候補は取り込まずに飛ばし、名前ごとの件数を表示する（`CandidateImportService.php:62`）。
- 推定参加者のうちメンバーに無い名前は参加者から外し、`unknown_participants` に残す（`CandidateImportService.php:77`）。
- 同じ `video_id` は中身を上書きするが、`status` と `decided_at` は `fill` の対象に入っていないので、人の判定は消えない（`CandidateImportService.php:97-99`）。
- `--dry-run` は保存せず件数だけ出す。

## 毎日の自動取り込み（`scripts/daily-candidates.sh`）

- launchd（`scripts/launchd/local.arujan.daily-candidates.plist`、`~/Library/LaunchAgents/` に置いて登録）で毎日12:00に動く。Macが寝ていたら、起きたときに1回動く。
- 同時に2つ動かない（`prototype/youtube-collector/daily/.lock`）。Docker の `arujan-mysql`・`arujan-php` が動いていなければ何もせずに失敗をログに残す。
- 1. Goの `fetch` を `channels.json`（上限800ユニット）と `channels-sub.json`（上限150ユニット）で回す（`scripts/daily-candidates.sh:50`）。`-since 2022-12-01 -detail-keyword アルジャン`。`search.list` は使わない。
- 1'. 公式チャンネル（`.env` の `YOUTUBE_CHANNEL_ID`）は `channels-official.json` を作って、別のフォルダ `data-official/` に `fetch` する（上限50ユニット、`:60`）。メンバーの候補に混ざらないよう別にし、全動画が対象なので `-detail-keyword` は付けない。
- 2. Goの `candidates` で、今日から `DAYS` 日前（既定7日、環境変数で変えられる。`:20`）以降の候補だけ書き出す（`:72`）。過去分を一度だけ取り直すときは `DAYS=800 scripts/daily-candidates.sh`。
- 2'. ツイキャス（設計書11.10、`:76` 以降）: `archives:export-twitcasting-candidates` で、ツイキャスのURL（`members.other_url`）を持つメンバーの録画を `daily/twitcasting/` に書き出す。「アルジャン」を含む録画を候補CSVに足し、全部の録画を判定案の材料（保存フォルダ）として `propose.py` に渡す。失敗（トークン切れなど）したときはツイキャスだけ飛ばして続ける。
- 3. 旧DBから登録済み動画ID（ツイキャスは `tc:<録画ID>`）・区切りごとの参加者・メンバー名を書き出し（`:101` 以降）、`prototype/youtube-collector/propose.py` で判定案を付ける（`:148`）。旧DBにURLがある動画は候補にしない。
  - タイトルに「ストグラ」がある配信・動画は候補にしない（設計書11.12、`propose.py:192` `excluded_title()`）。ただし、タイトルに「アルジャン」と対戦の語（`VS`・`vs`・`ＶＳ`・`ｖｓ`・`対抗`・`対決`）の両方があれば残す。読み込んだ直後（`:196`）と、他の人の参加者欄から足すとき（`:266`）の両方でかける。重なり判定の材料からも外れる。
- 4. `archives:import-candidates` で取り込む（`:153`）。候補が0件なら取り込まない。
- 5. `archives:import-official-candidates --from=<DAYS日前>` で公式編集動画の候補を取り込み、空いている公式の欄に入れる（`:161`。下の「公式編集動画の候補」）。
- 作業ファイルは `prototype/youtube-collector/daily/`（git管理外）。ログは `storage/logs/daily-candidates.log`（APIキーは出さない）。

## ツイキャスの候補（設計書11.10）

- 書き出し: `archives:export-twitcasting-candidates <dir> [--from=YYYY-MM-DD]`（`routes/console.php:657`、本体 `app/Services/Archive/TwitcastingCandidateExportService.php`）。中身は旧の `TwitcastingArchiveFetcher::fetchCandidates()`（`requireArujanTag: false`）。
  - `<dir>/raw/tc-<メンバーID>.json`: Goの保存ファイルと同じ形。動画IDは `tc:<録画ID>`。タイトルも `description` に含める（タイトルに参加者の名前を並べる人がいるため）。
  - `<dir>/candidates.csv`: タイトルか（定型文を除いた）サブタイトル・最後のコメントに「アルジャン」がある録画だけ。Goの候補CSVの列＋「サムネイル」。開始が朝8時前なら前日のイベント。
  - トークンが無効なら「ツイキャスのトークンが無効です」と出して終了コード2。
- `propose.py` の推定参加者の名前の読み方（設計書11.14）: `participants_in()`（`propose.py:181`）。
  - 概要欄に「参加者」を含む短い行（25文字以下。例:「【参加者】」「参加者一覧（敬称略）」）があれば、その下の名前の並び（すぐ下の空行は飛ばし、次の空行か区切り線まで）だけを読む（`participant_block()`、`:136`）。見出しが無ければ概要欄全体を読む。タイトルはいつも読む。
  - 行頭が「主催」「運営」の行は読まない（`STAFF_LINE`）。
  - 比べる前に全角・半角をそろえ（NFKC）、行末の「。」を外す（`norm()`、`:123`）。字の違う書き方は `ALIASES`（`:114`。今は ひょう太朗→ひょう太郎 だけ）でメンバー表の名前に直す。
  - 2文字以下の名前は、行か、「/」「、」などで区切った1つがその名前だけのときに限る（`names_in()`、`:156`）。
  - 「参加者」の見出しが無い概要欄は、同じ日に自分の名前を挙げている人（2人以上いるとき）の概要欄・タイトルと見比べ、誰の所にも無い名前を外す（`unmatched_names()`、`propose.py:219`）。見比べた相手本人・自分のタイトルにある名前・同じ時間に配信していて参加者欄の無い人は残す。外した人は「外した参加者」列に入り、ポップアップに取り消し線つきで出る。
- `propose.py`: 保存フォルダをカンマ区切りで複数受け取る。動画IDは `video_id_of()`（ツイキャスは `tc:`）。他の人の参加者欄から足す候補のURLは、保存ファイルの `url` があればそれを使う。「サムネイル」列はツイキャスの候補だけ値がある。
- 取り込み: `CandidateImportService::videoIdFromUrl()`（`app/Services/Archive/CandidateImportService.php:127`）でツイキャスのURLを `tc:<録画ID>` にする。「サムネイル」列を `archive_candidates.thumbnail_url` に入れる（無い列は空）。
- ポップアップ: `CandidatePresenter` が `platform`（`twitcasting`/`youtube`）と `thumbnail_url` を渡す。ツイキャスの候補は保存したサムネイルを出し、「ここで再生」の代わりに「ツイキャスで開く」リンクを出す（`resources/views/admin/archives/partials/candidate-dialog.blade.php:84`）。

## ポップアップ（共通の部品）

- 日別編集画面と特別回の管理画面で同じものを使う: `resources/views/admin/archives/partials/candidate-dialog.blade.php`（`window.createCandidateDialog`）。
- 候補のデータは `app/Services/Archive/CandidatePresenter.php:17` の `forDate()` で作る。その日の候補を開始時刻順に、却下したものも含めて返す。推定参加者・外した参加者は、メンバーに無いIDと本人を除く。
- 「フォームに入れる」（`candidate-dialog.blade.php:169`）: 本人を動画URL付きで、推定参加者（×で外したもの以外）をURLなしで、画面ごとの `put()` に渡す。
- 「却下」「保留」「未判定に戻す」は押した時点で保存する（`candidate-dialog.blade.php:48`。保存先は `AdminArchiveController.php:718`）。`approved` はここでは受け付けない（422）。URLの日付と候補の日付が違えば404。
- 却下した候補は一覧から外し、一番下の畳んだ「却下した候補（○件）」に置く。そこで「未判定に戻す」を押すと一覧に戻る（`candidate-dialog.blade.php:205` の `render()`。却下・戻すを押すとその場で描き直す: `candidate-dialog.blade.php:69`）。2026-12-06から（設計書11.2）。

## 日別編集画面（`/admin/archives/{date}/edit`）

- 候補を `pre`〜`fourth` はその区切りへ、`special` と時間帯外は `other` にまとめる（`AdminArchiveController.php:822`）。
- 区分の列に「候補 ○件（未判定 ○）」ボタン（`edit.blade.php:153`）、`other` は画面上部の「枠外の候補」ボタン（`edit.blade.php:17`）。件数に**却下した候補は数えず**、その枠の候補が全部却下ならボタンを出さない（`edit.blade.php:13, 154`）。判定を変えるとボタンの件数もその場で直す（`edit.blade.php:1015` の `refreshButton()`）。
- ポップアップでは「入れる枠」を選べる。「フォームに入れる」は選んだ枠の参加者欄に既存の `addMembers` で足すので、入力済みのURLは上書きしない（`edit.blade.php:755` で公開）。同時に `approved_candidates[]` の隠し項目を足す（`edit.blade.php:77`）。
- 2次会の組が2つ以上ある日（「もう1組足す」で開いた新しい組も数える）は、「入れる枠」に「2次会（ゲーム名）」を組ごとに出し（`sectionTargets()`、`edit.blade.php:1202`）、最初は「組を選んでください」にしておく。選ばずに「フォームに入れる」を押しても入らない（`mustChooseTarget()`、`candidate-dialog.blade.php:150`）。設計書11.24。
- 「入れる枠」では特別回も選べる（2026-12-13から、設計書11.2）。選択肢は `AdminArchiveController::specialTargetsForJs()` が作る: その日に登録済みの1日だけの特別回（参加者がいるもの。`section-ID`）、その日に登録済みの企画（設計書11.23。「まとめの名前／企画名」。`section-ID`）、すべてのまとめ（`series-ID`。企画名の無い区切りに入る）。新しい特別回・まとめはここからは作れない。
  - 「フォームに入れる」で「特別回に入れる分」の欄に並べ、`special_entries[入れる先][メンバーID]=URL` で送る（`edit.blade.php` の `putSpecial()`・`renderSpecialEntries()`）。登録済みの人は、URLが空（印も無い）で候補の本人のときだけ並べる。本人を外すと、ほかの枠に入れていなければ承認の印も消す。
  - 保存時は `resolveSpecialEntries()` で入れる先（1日だけの特別回と企画は同じ日付のものだけ）とメンバーを確かめ、おかしければ何も保存しない。まとめのその日の区切りが無ければ作る。足すのは `SpecialSeriesService::addKeepingExisting()` で、入力済みのURLと印は変えない。YouTube APIは呼ばない。
- **承認になるのは「保存する」を押したときだけ**。`update()` で、送られてきた `approved_candidates` のうち同じ日付の候補を `approved` にする（`AdminArchiveController.php:290, 347`）。保存しなければ承認にならない。
- **開いた時点でフォームに入れておく候補**（2026-12-19から、設計書11.17。区切りが無い枠とゲーム欄は2026-12-25から、設計書11.18）。選ぶのは `app/Services/Archive/CandidateAutofill.php:37` の `forDate()`（`AdminArchiveController.php:212` で呼ぶ）。DBは変えない。
  - 条件: 未判定・判定案が「アルジャン」・タイトルに「アルジャン」（`CandidateAutofill.php:63`）、推定枠が `pre`〜`fourth`、本人がその区切りに未登録（`CandidateAutofill.php:69`）。同じ区切り・同じ本人の却下以外の候補が2件以上なら入れない（`CandidateAutofill.php:59`）。
  - その枠の区切りがDBに無いときは、条件に合う人が2人以上のときだけ入れる（`CandidateAutofill.php:82`）。「配信なし」の日と、参加者がいる特別回（まとめも含む）がある日は、区切りが無い枠には入れない（`allowsNewSections()`、`CandidateAutofill.php:121`）。区切りがある枠は1人でも入れる。
  - ゲーム: 入れた候補のタイトルから推定し（`gamesFor()`、`CandidateAutofill.php:95`）、ゲーム欄が空の枠にだけ入れる（`edit.blade.php:1168`）。1件ごとの推定は `GameGenreInferenceService::singleGameInTitle()`（`app/Services/GameGenreInferenceService.php:52`）で、タイトルに当たるゲームがちょうど1つのときだけ（長い名前の一部として当たっただけのものは数えない）。入れた候補の半分以上が同じゲームで、同数のゲームがほかに無く、`games` に登録済みのときだけ使う。YouTube APIは呼ばない。
  - 推定で入れたゲーム欄は黄色にして「タイトルから推定（未保存）」と出す。人が欄を変えたら印を消す。印が付いたままその枠の自動の行を全部外したら、欄も空に戻す（`edit.blade.php:1193`）。保存でエラーになって戻ったときは推定を入れない（`AdminArchiveController.php:214`）。
  - 画面では、ポップアップの「フォームに入れる」と同じく `addMembers` で本人とURLだけを参加者欄に足し、`approved_candidates[]` も足す（`edit.blade.php:1154`）。推定参加者は入れない。
  - 自動の行は黄色で「自動で入れた候補（未保存）」と出し、「削除」の代わりに「外す」を出す（`edit.blade.php:406`）。「外す」は画面から消して承認の印も消すだけで、サーバには送らない（`edit.blade.php:510, 1189`）。上部に件数のお知らせを出す（`edit.blade.php:40`）。
  - 2次会の組が2つ以上ある日は、2次会には入れない（`CandidateAutofill.php:45`、設計書11.24）。
  - 承認・登録になるのは、ほかの候補と同じく「保存する」を押したとき。
- 保存時の人数ルール（1次会はメインメンバー2人以上など）は2026-12-06に外した（[02-archive-calendar.md](02-archive-calendar.md) 6章）。候補から入れた参加者は、誰でも何人でも保存できる。

## 特別回の管理画面（`/admin/archives/special`）

2026-12-06から（設計書11.5）。
- 「新しい特別回を登録」: 日付を選ぶと、その日の候補を `GET /admin/archives/special/candidates?date=`（`routes/web.php:57`、`AdminSpecialArchiveController.php:69`）で取りに行き、却下以外が1件以上あれば「この日の候補 ○件（未判定 ○）」ボタンを出す（`special.blade.php:58, 828`）。日付を変えると、入れた候補の承認の印は消す。
- 登録済みの特別回の「参加者を追加」: その日の候補が却下以外で1件以上あればボタンを出す（`special.blade.php:319`。件数は `AdminSpecialArchiveController.php:46`）。押したときに候補を取りに行く（`special.blade.php:813`）。
- ポップアップには**その日の全部の枠**の候補を、推定枠ごとに見出しを分けて出す（`candidate-dialog.blade.php:186`）。特別回の日も、候補は開始時刻から「1次会」などと推定されているため。「入れる枠」の選択は出さない。
- 「フォームに入れる」は「参加メンバー」に足す（`special.blade.php:545` の `addCandidateMembers()`）。既に選んでいる人はURLが空のときだけ候補のURLを入れる。登録済みの特別回の参加者は入れない。
- 登録済みの特別回で候補の本人がすでに参加者に入っているときは、上の一覧のURL欄が空（印も無い）ならその場で候補のURLを入れる（`special.blade.php` の `fillRegisteredUrl()`）。入力済みのURL・印がある人は変えず、ポップアップに「登録済みのため変更なし」と出す。2026-12-13から（設計書11.5）。
- 「この特別回を保存」（`AdminSpecialArchiveController::update()`）でも、送られてきた `approved_candidates` のうち同じ日付で、**保存した本人のURLが候補のURLと同じもの**だけを `approved` にする。候補の推定参加者に未登録の人がいるとき・本人のURLを変えなかったときは、画面から送らない（承認は「追加する」）。
- 「追加する」（`store()`）で承認にするとき、本人のURLが空（印も無い）なら候補のURLを入れる（`ArchiveCandidate::fillEmptyUrlIn()`、`app/Models/ArchiveCandidate.php:64`）。承認する候補が複数あるときは全件を見る（入力済みの人がいても途中で止めない）。
- 「特別回を登録」「追加する」で保存できたときだけ、送られてきた `approved_candidates` のうち同じ日付の候補を `approved` にする（`AdminSpecialArchiveController.php:172`）。登録ルール（新しく立てるときはメインメンバー2人以上など）で保存できなければ承認にならない。

## カレンダー（`/admin/archives`）

- その月の `pending` の候補を日付ごとに数え（`AdminArchiveController.php:72`）、1件以上ある日に「候補 ○」のバッジを出す（`index.blade.php:164-167`）。

## 公式編集動画の候補（`official_video_candidates`、設計書11.9）

- 置き場: `official_video_candidates`（`database/migrations/2026_12_08_000000_create_official_video_candidates_table.php`、モデル `app/Models/OfficialVideoCandidate.php`）。メンバーの候補（`archive_candidates`）とは別。
- 取り込み: `archives:import-official-candidates <保存ファイル> [--from=YYYY-MM-DD] [--dry-run]`（`routes/console.php:683`、本体 `app/Services/Archive/OfficialCandidateImportService.php`）。YouTube APIは呼ばない。
  - 候補にしない: 詳細が無い・非公開/削除済み・ショート（3分以下か、タイトル/概要欄に `#shorts`、タイトルに `youtube shorts`。旧の `isShortsVideo()` と同じ。`OfficialCandidateImportService::isShort()`）。
  - 候補の日付は、投稿日時を日本時間にした日（`candidate_date`）。
  - `actual_start` がある動画は `is_live`（生配信・プレミア公開の両方）。除かずに印を付ける。どちらかは、下の自動入力のときに時刻で見分ける。
  - 同じ動画は中身を上書きするが、`status`・`decided_at` は `fillable` に入れていないので人の判定は消えない。
  - 取り込みの最後に `OfficialCandidateImportService::approveAlreadyFilled()`（`OfficialCandidateImportService.php:164`）を呼ぶ。公式編集動画の欄にすでに同じ動画IDが入っている日の**未判定**の候補を承認にする。欄に別の動画が入っている日・却下済みの候補はそのまま。
  - そのあと、今回取り込んだ**未判定**の候補を、空いている公式の欄に入れて承認にする（2026-12-28から。`fillEmptyFields()`、`OfficialCandidateImportService.php:91`）。
    - 入れ先（`targetFor()`、`:136`）: 編集動画とプレミア公開（投稿日時が `actual_start` の前後120秒以内）は、投稿日の `official_edited_title`・`official_edited_video_url`。生配信（投稿日時が `actual_end` 以後）は、`actual_start` を日本時間にした日の `official_title`・`official_video_url`。
    - 未判定のまま残すもの: 入れ先の日の公式の動画が2本以上（却下は数えない。種類は問わない。`--from` より前の動画も数える）、欄が空でない（URLがあるか、タイトルが空・「なし」以外）、入れ先の日が今日以降、`actual_end` が無い、投稿日時が開始とも終了とも合わない、`scheduled_start` だけがある。
    - その日の行が無ければ、まとめて承認と同じ初期値で作る。区切りは作らない。`no_stream` は変えない。
    - 承認済みの候補は対象外なので、人が欄を空に戻した日に入れ直すことは無い。
  - 取り込み全体を1つのトランザクションで行う。`--dry-run` は同じ処理をしてから全部取り消すので、出る件数は本番と同じ。
  - 出力の最後に、自動で入れた日・欄・タイトルを1行ずつ出す（毎日の取り込みでは `storage/logs/daily-candidates.log` に残る）。
- 日別編集画面: 「公式編集動画」の見出しの横に「公式の候補 ○件（未判定 ○）」ボタン（却下を除いて0件なら出さない）。ポップアップ（`resources/views/admin/archives/partials/official-candidate-dialog.blade.php`）でサムネイル・投稿日時・長さ・印（生配信・プレミア／今入っている／保存待ち）を出す。
  - 「これにする」でタイトル・URLの欄と `approved_official_candidate` に入れる。
  - 保存したとき、その日の未判定の候補のうち、欄のURLに動画IDが入っているものを承認にする（`AdminArchiveController.php:392` → `approveAlreadyFilled($date)`）。ポップアップで選んだかどうかは見ない（手でURLを貼っても承認になる）。別のURLに書き換えて保存したら承認しない。
  - 「却下」「未判定に戻す」は `POST /admin/archives/official-candidates/{candidate}/status`（`OfficialCandidateController::updateStatus()`）。承認はここからは付けられない。
- 過去分の一覧: `GET /admin/archives/official-candidates`（メニュー「公式編集動画の候補」、`OfficialCandidateController::index()`）。公式編集動画の欄が空で、未判定の候補がある日を新しい順に出す。
  - その日の候補（却下を除く）が、生配信・プレミアでない1本だけの日にだけチェック欄を出す。それ以外は日付から日別編集画面で選ぶ。
  - 「選んだ日に入れる」（`OfficialCandidateController::bulkApprove()`）は、サーバーで条件をもう一度確かめてから、空の欄にタイトルとURLを入れて承認にする。その日の行が無ければ、日別編集画面で新しい日を開いたときと同じ初期値で作る。条件に合わなかった件数を出す。
  - 公式チャンネル以外のURLを弾く `OfficialYoutubeChannelUrl`（YouTube APIを呼ぶ）は、まとめて承認では通さない（候補は公式チャンネルから集めたものだけのため）。
