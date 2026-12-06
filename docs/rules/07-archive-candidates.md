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

## 日別編集画面（`/admin/archives/{date}/edit`）

- 候補はその日の分を開始時刻順に読み、`pre`〜`fourth` はその区切りへ、`special` と時間帯外は `other` にまとめる（`AdminArchiveController.php:510-522`）。
- 区分の列に「候補 ○件（未判定 ○）」ボタン（`edit.blade.php:136`）、`other` は画面上部の「枠外の候補」ボタン（`edit.blade.php:16`）。
- ポップアップの「フォームに入れる」（`edit.blade.php:1095`）: 選んだ枠の参加者欄に、本人を動画URL付きで、推定参加者（×で外したもの以外）をURLなしで足す。既存の `addMembers` を使うので、入力済みのURLは上書きしない（`edit.blade.php:733` で公開）。同時に `approved_candidates[]` の隠し項目を足す（`edit.blade.php:76`）。
- **承認になるのは「保存する」を押したときだけ**。`update()` で、送られてきた `approved_candidates` のうち同じ日付の候補を `approved` にする（`AdminArchiveController.php:239-240, 271-272`）。保存しなければ承認にならない。
- 「却下」「保留」「未判定に戻す」は押した時点で保存する（`AdminArchiveController.php:482`）。`approved` はここでは受け付けない（422）。URLの日付と候補の日付が違えば404（`AdminArchiveController.php:484`）。
- 保存時の人数ルール（1次会はメインメンバー2人以上など）は2026-12-06に外した（[02-archive-calendar.md](02-archive-calendar.md) 6章）。候補から入れた参加者は、誰でも何人でも保存できる。

## カレンダー（`/admin/archives`）

- その月の `pending` の候補を日付ごとに数え（`AdminArchiveController.php:61`）、1件以上ある日に「候補 ○」のバッジを出す（`index.blade.php:164-167`）。
