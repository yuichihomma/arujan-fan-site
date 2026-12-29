# 08. 公開サイト用JSONの書き出し（site:export）

設計書: [docs/rebuild/design.md](../rebuild/design.md) 13章。2026-12-06 実装。

## コマンド
- `php artisan site:export [--path=…]`（`routes/console.php:1971`）。本体: `app/Services/Site/SiteExportService.php`。
- 書き出し先は省略時 `site/data/`。YouTube APIは呼ばない。DBは読むだけ。
- `archives/` は毎回消してから作り直す（`SiteExportService.php:45`）。DBから消えた月のファイルが残らない。
- 時刻を入れず、並び順を固定しているので、DBが同じなら同じ中身になる（git の差分を小さくするため）。

## 書き出すファイル
- `members.json`: 全メンバー（ID順）。ID・名前・アイコン・リンク（YouTube・YouTube（アルジャン用）・X・Twitch・その他）。空のURLは出さない（`SiteExportService.php:65`）。
- `archives/YYYY-MM.json`: 月ごとの開催日（日付の古い順）（`SiteExportService.php:84`）。
  - 開催日: 日付・配信なし・公式配信・公式編集動画・区切り。
  - 区切り: 0次会・1次会・2次会・3次会・4次会・特別回の順。種類・表示名・ゲーム名・大会名・タイトル・参加者。
  - 日付をまたぐ特別回のまとめ（設計書11.11）の区切りには `series`（まとめID・名前・参加者のいる全部の日付の古い順）を付ける。それ以外は `null`（`SiteExportService.php:129`, `157`）。公開サイトの開催日のページは、まとめの他の日へのリンクを出す（`site/cmd/build/templates/day.html`）。同じまとめの企画（設計書11.23）が同じ日にいくつもあるときは、最初の1つにだけ出す（`Day.ShowSeriesDates()`, `site/cmd/build/data.go:65`）。企画名は `title` に入る。同じ種類の区切りの順番は、登録した順（区切りのID順）。2次会の組が分かれている日（設計書11.24）は、2次会の区切りが組の数だけ並ぶ。
  - 参加者: メンバーID順（`SiteExportService.php:96`）。本人の動画URL・配信なし・メンバー限定・URL切れの印。

## 出さないもの・まとめ方
- 開催日の `status`、参加の `needs_review`・`review_reason`、候補（`archive_candidates`）、欠席、コメント、メンバーの紹介文は読まない。
- 参加者もゲーム名も大会名も無い区切りは出さない（`SiteExportService.php:108`）。ゲーム名が空でも参加者がいれば出し、ゲーム名は `null` にする。
- 区切りのタイトルは、表示名（「1次会」など）と同じなら `null`（`SiteExportService.php:134`）。
- 公式配信・公式編集動画は、タイトルもURLも無ければ `null`。タイトルが「なし」でURLが無いときも `null`（`SiteExportService.php:151`）。
- 空白だけの値は `null` にそろえる。
