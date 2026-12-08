# 07. 候補ポップアップ（archive_candidates）

設計書: [docs/rebuild/design.md](../rebuild/design.md) 11章。2026-12-06 実装。

## 候補の置き場

- テーブル `archive_candidates`（`database/migrations/2026_12_06_000000_create_archive_candidates_table.php`）。確定データ（`archive_section_member`）とは別。
- `video_id` は一意。`section_type` は `pre`〜`fourth`・`special`、時間帯外は `null`。
- `status` は `pending`（未判定）/ `approved`（承認）/ `rejected`（却下）/ `held`（保留）。表示名は `app/Models/ArchiveCandidate.php` の `STATUS_LABELS`。

## 取り込み（`archives:import-candidates`）

- コマンド: `routes/console.php:624`。本体: `app/Services/Archive/CandidateImportService.php`。YouTube APIは呼ばない。
- 読むのは判定案CSV（`prototype/youtube-collector/candidates-review.csv` など）。必須の列は `REQUIRED_COLUMNS`。
- 推定配信枠（0次会〜4次会・特別回）を `section_type` に変える。それ以外（時間帯外）は `null`（`CandidateImportService.php:83`）。
- メンバー名がメンバーに無い候補は取り込まずに飛ばし、名前ごとの件数を表示する（`CandidateImportService.php:62`）。
- 推定参加者のうちメンバーに無い名前は参加者から外し、`unknown_participants` に残す（`CandidateImportService.php:77`）。
- 同じ `video_id` は中身を上書きするが、`status` と `decided_at` は `fill` の対象に入っていないので、人の判定は消えない（`CandidateImportService.php:97-99`）。
- `--dry-run` は保存せず件数だけ出す。

## 毎日の自動取り込み（`scripts/daily-candidates.sh`）

- launchd（`scripts/launchd/local.arujan.daily-candidates.plist`、`~/Library/LaunchAgents/` に置いて登録）で毎日12:00に動く。Macが寝ていたら、起きたときに1回動く。
- 同時に2つ動かない（`prototype/youtube-collector/daily/.lock`）。Docker の `arujan-mysql`・`arujan-php` が動いていなければ何もせずに失敗をログに残す。
- 1. Goの `fetch` を `channels.json`（上限800ユニット）と `channels-sub.json`（上限200ユニット）で回す（`scripts/daily-candidates.sh:46`）。`-since 2022-12-01 -detail-keyword アルジャン`。`search.list` は使わない。
- 2. Goの `candidates` で、今日から7日前（`DAYS`、`:17`）以降の候補だけ書き出す（`:57`）。
- 3. 旧DBから登録済み動画ID・区切りごとの参加者・メンバー名を書き出し（`:61` 以降）、`prototype/youtube-collector/propose.py` で判定案を付ける（`:103`）。旧DBにURLがある動画は候補にしない。
- 4. `archives:import-candidates` で取り込む（`:108`）。候補が0件なら取り込まない。
- 作業ファイルは `prototype/youtube-collector/daily/`（git管理外）。ログは `storage/logs/daily-candidates.log`（APIキーは出さない）。

## ポップアップ（共通の部品）

- 日別編集画面と特別回の管理画面で同じものを使う: `resources/views/admin/archives/partials/candidate-dialog.blade.php`（`window.createCandidateDialog`）。
- 候補のデータは `app/Services/Archive/CandidatePresenter.php:17` の `forDate()` で作る。その日の候補を開始時刻順に、却下したものも含めて返す。推定参加者・外した参加者は、メンバーに無いIDと本人を除く。
- 「フォームに入れる」（`candidate-dialog.blade.php:153`）: 本人を動画URL付きで、推定参加者（×で外したもの以外）をURLなしで、画面ごとの `put()` に渡す。
- 「却下」「保留」「未判定に戻す」は押した時点で保存する（`candidate-dialog.blade.php:46`。保存先は `AdminArchiveController.php:483`）。`approved` はここでは受け付けない（422）。URLの日付と候補の日付が違えば404。
- 却下した候補は一覧から外し、一番下の畳んだ「却下した候補（○件）」に置く。そこで「未判定に戻す」を押すと一覧に戻る（`candidate-dialog.blade.php:188` の `render()`。却下・戻すを押すとその場で描き直す: `candidate-dialog.blade.php:67`）。2026-12-06から（設計書11.2）。

## 日別編集画面（`/admin/archives/{date}/edit`）

- 候補を `pre`〜`fourth` はその区切りへ、`special` と時間帯外は `other` にまとめる（`AdminArchiveController.php:511`）。
- 区分の列に「候補 ○件（未判定 ○）」ボタン（`edit.blade.php:138`）、`other` は画面上部の「枠外の候補」ボタン（`edit.blade.php:18`）。件数に**却下した候補は数えず**、その枠の候補が全部却下ならボタンを出さない（`edit.blade.php:13, 132`）。判定を変えるとボタンの件数もその場で直す（`edit.blade.php:987` の `refreshButton()`）。
- ポップアップでは「入れる枠」を選べる。「フォームに入れる」は選んだ枠の参加者欄に既存の `addMembers` で足すので、入力済みのURLは上書きしない（`edit.blade.php:728` で公開）。同時に `approved_candidates[]` の隠し項目を足す（`edit.blade.php:77`）。
- **承認になるのは「保存する」を押したときだけ**。`update()` で、送られてきた `approved_candidates` のうち同じ日付の候補を `approved` にする（`AdminArchiveController.php:240, 275`）。保存しなければ承認にならない。
- 保存時の人数ルール（1次会はメインメンバー2人以上など）は2026-12-06に外した（[02-archive-calendar.md](02-archive-calendar.md) 6章）。候補から入れた参加者は、誰でも何人でも保存できる。

## 特別回の管理画面（`/admin/archives/special`）

2026-12-06から（設計書11.5）。
- 「新しい特別回を登録」: 日付を選ぶと、その日の候補を `GET /admin/archives/special/candidates?date=`（`routes/web.php:57`、`AdminSpecialArchiveController.php:57`）で取りに行き、却下以外が1件以上あれば「この日の候補 ○件（未判定 ○）」ボタンを出す（`special.blade.php:53, 769`）。日付を変えると、入れた候補の承認の印は消す。
- 登録済みの特別回の「参加者を追加」: その日の候補が却下以外で1件以上あればボタンを出す（`special.blade.php:288`。件数は `AdminSpecialArchiveController.php:44`）。押したときに候補を取りに行く（`special.blade.php:713`）。
- ポップアップには**その日の全部の枠**の候補を、推定枠ごとに見出しを分けて出す（`candidate-dialog.blade.php:169`）。特別回の日も、候補は開始時刻から「1次会」などと推定されているため。「入れる枠」の選択は出さない。
- 「フォームに入れる」は「参加メンバー」に足す（`special.blade.php:528` の `addCandidateMembers()`）。既に選んでいる人はURLが空のときだけ候補のURLを入れる。登録済みの特別回の参加者は入れない。
- 「特別回を登録」「追加する」で保存できたときだけ、送られてきた `approved_candidates` のうち同じ日付の候補を `approved` にする（`AdminSpecialArchiveController.php:150`）。登録ルール（新しく立てるときはメインメンバー2人以上など）で保存できなければ承認にならない。

## カレンダー（`/admin/archives`）

- その月の `pending` の候補を日付ごとに数え（`AdminArchiveController.php:61`）、1件以上ある日に「候補 ○」のバッジを出す（`index.blade.php:164-167`）。
