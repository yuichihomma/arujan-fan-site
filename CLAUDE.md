# arujan-fan-site 向けの注意事項

## 使用言語

使用者は日本語を使うため、コード以外の説明（返答・進捗報告・質問・レビュー結果など）はすべて日本語で書くこと。コード・コマンド・識別子・エラーメッセージの原文はそのままでよい。

## YouTube Data APIのクォータ

`search.list` は1回100ユニット消費する（デフォルト割り当て10,000ユニット/日のため、実質**1日100回**が上限）。`videos.list`・`playlistItems.list`・`channels.list` は1回1ユニットなので、これらで代替できないか常に検討すること。

メンバー・日付ごとに動画を探す機能を書く・直す際は、**既に `video_url` が確定しているメンバー/セクションをAPI呼び出し対象から除外する**こと。設計書インポート（`archives:import-design-sheet`）やカレンダー編集画面の手動保存で既にURLが分かっている場合、`search.list` で再検索する必要はない。

- 実装例: `App\Services\Archive\ParticipantComputationService::fetchMainMemberSavedCandidates()`（メインメンバーの確定済みURLは`videos.list`だけで済ませ、`search.list`を使わない）
- 実装例: `App\Http\Controllers\Admin\ArchiveImportController::fetch()`（セクション参加者のうちURL確定済みの人を検索対象から除外）

詳細・file:line付きの実装仕様は [docs/rules/01-archive-extraction.md](docs/rules/01-archive-extraction.md) を参照。

## docs/rules/ について

`docs/rules/` は「コードに実際に書かれているルール」をfile:line付きで記録したドキュメント（理想像・希望仕様は書かない）。この領域の機能を変更したら、該当ファイルも合わせて更新すること。詳細は [docs/rules/README.md](docs/rules/README.md)。
