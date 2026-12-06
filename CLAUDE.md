# arujan-fan-site 向けの注意事項

## 使用言語

使用者は日本語を使うため、コード以外の説明（返答・進捗報告・質問・レビュー結果など）はすべて日本語で書くこと。コード・コマンド・識別子・エラーメッセージの原文はそのままでよい。

## 設計が先、実装は後

以前は設計書なしで実装を始め、9ヶ月かけても完成しなかった。同じ失敗を繰り返さないため、次を守ること。

- 設計書は [docs/rebuild/design.md](docs/rebuild/design.md)。2026-12-06に方針が変わり、**管理（入力・編集）は旧Laravelの管理画面と旧DBを直しながら使う**（設計書0章）。公開サイトは新しく作り、AWSに静的サイトとして出す（設計書12章）。
- 旧Laravelを直すときも、新しく作るときも、**先に設計書へ書いて使用者の合意（【決定】）を取ってから**コードを書く。【案】のままのものは実装しない。
- 実装・修正・試作を提案する前に、それが設計書のどこに当たるかを確認し、返答の中で示すこと。設計書に無いものは、先に設計書へ追記する提案をする。
- 「ついでに直す」「ついでに作る」をしない。気づいたことは設計書の「気づいたこと」か未決事項に書き、使用者に判断を委ねる。
- 技術的なリスクを確かめるための試作（スパイク）は例外として認める。ただし、確かめたいことと結果を先に設計書の「検証済み事項」に書き、確かめ終わったら止めること。

## YouTube Data APIのクォータ

`search.list` は1回100ユニット消費する（デフォルト割り当て10,000ユニット/日のため、実質**1日100回**が上限）。`videos.list`・`playlistItems.list`・`channels.list` は1回1ユニットなので、これらで代替できないか常に検討すること。

メンバー・日付ごとに動画を探す機能を書く・直す際は、**既に `video_url` が確定しているメンバー/セクションをAPI呼び出し対象から除外する**こと。設計書インポート（`archives:import-design-sheet`）やカレンダー編集画面の手動保存で既にURLが分かっている場合、`search.list` で再検索する必要はない。

- 実装例: `App\Services\Archive\ParticipantComputationService::fetchMainMemberSavedCandidates()`（メインメンバーの確定済みURLは`videos.list`だけで済ませ、`search.list`を使わない）
- 実装例: `App\Http\Controllers\Admin\ArchiveImportController::fetch()`（セクション参加者のうちURL確定済みの人を検索対象から除外）

詳細・file:line付きの実装仕様は [docs/rules/01-archive-extraction.md](docs/rules/01-archive-extraction.md) を参照。

## docs/rules/ について

`docs/rules/` は「コードに実際に書かれているルール」をfile:line付きで記録したドキュメント（理想像・希望仕様は書かない）。この領域の機能を変更したら、該当ファイルも合わせて更新すること。詳細は [docs/rules/README.md](docs/rules/README.md)。
