# 配信アーカイブ取得・参加者抽出条件

対象機能: 「カレンダーアーカイブ編集」→「ゲーム内容と参加メンバーを抽出する」ボタン。

エントリポイント: `app/Http/Controllers/Admin/AdminArchiveController.php` の `computeParticipants` 系アクション → `app/Services/Archive/ParticipantComputationService.php::computeForDate()`。

## 1. 対象動画の絞り込み条件

`app/Services/Archive/YoutubeArchiveFetcher.php`

- アカウント登録済みメンバー全員のチャンネルから、対象日 0:00 〜 翌9:00 に公開された動画を候補にする（`ParticipantComputationService.php:38`）。
- `$requireArujanTag = true` の場合のみ、`isArujanTaggedVideo()`（`YoutubeArchiveFetcher.php:93-97`）でフィルタする。

  ```php
  private function isArujanTaggedVideo(array $video): bool
  {
      return str_contains($video['title'] ?? '', 'アルジャン')
          || str_contains(DescriptionBoilerplateStripper::strip($video['description'] ?? ''), 'アルジャン');
  }
  ```

  **判定条件はタイトルまたは概要欄に「アルジャン」という文字列が含まれるかどうかのみ。**
  コード内コメント（`YoutubeArchiveFetcher.php:73-76`）には「メンバー個人チャンネルにはソロ配信・他コラボ等も混在するため、アルジャンタグ付きのみを対象にする」と書かれているが、**実装は文字列一致だけで、参加人数やコラボかどうかの判定は一切行っていない**。概要欄の自己紹介・所属タグなど、セッション内容と無関係な箇所に「アルジャン」という語が含まれるだけで通過する。

### ★不具合（2026-07-15）

オシオンさんのソロ配信が、概要欄等の「アルジャン」という語を含む定型文により `isArujanTaggedVideo()` を通過し、後述のロジックでそのまま0次会の参加者として登録された。**このソロ/コラボ判定の欠落が直接原因。**

## 2. セクションへの振り分け

`app/Services/Archive/ParticipantComputationService.php:48-84`

- 動画の `published_at` を `SectionTimeWindows::windowContaining()` に渡し、該当する1セクション（0次会〜4次会）のみに計上する（延長配信で複数セクションにまたがっても、開始時刻の属する1セクションだけを見る。理由: コメント`55-58`「同じ顔ぶれでのアルジャン継続とは限らない」）。
- `primaryType === 'pre'`（0次会）と判定された場合、前日基準でも `windowContaining` した結果が `pre` 以外になるなら、前日配信の延長とみなしてスキップする（`68-74`）。日またぎの0次会誤爆対策。
- **通過した動画は無条件でそのセクションの参加者として登録される**（`79-80`: `$sectionVideos[$primaryType][] = $row;` / `$sectionMemberIds[$primaryType][(int) $row['member_id']] = true;`）。参加人数の閾値チェックはこの経路には存在しない。
- タイトル・概要欄（定型文除去後）から `ParticipantNameExtractor::extract()`（`77行目`）で他メンバー名を検出し、検出できた分も同じセクションの参加者に追加する（`82-84`）。
- 名前の一致の見方（`app/Services/Archive/ParticipantNameExtractor.php:26-49` `containsName()`）: 前後が文字・数字でないときだけ一致とする。登録名の中の「〜」「～」「~」「ー」は、本文にどれが書かれていても一致とみなす（例: 「おらんじ〜な」は「おらんじーな」とも一致）。本文の側は置き換えない。毎日の取り込みの `prototype/youtube-collector/propose.py` `names_in()` も、この4文字の扱いは同じ。

## 3. 「2人以上一致」の閾値はここでは使われていない

`app/Services/Archive/ArchiveImportOrchestrator.php:24`

```php
const MIN_ROSTER_NAME_MATCHES = 2;
```

この閾値は `fetchUntaggedFallback()`（同ファイル `206-217`）でのみ使用される。これは「他メンバーの動画からすでに参加者として抽出済みのメンバーについて、`requireArujanTag=false` でタグ判定なしに動画を探す」別経路であり、**「ゲーム内容と参加メンバーを抽出する」ボタン（`ParticipantComputationService::computeForDate`）の経路では使われていない**。つまりソロ/コラボを区別できる唯一の閾値ロジックが、今回問題が起きた経路には適用されていなかった。

## 4. 急遽不参加による除外

`app/Services/Archive/ParticipantComputationService.php:104-114`

対象日・セクションについて `app/Models/ArchiveSectionAbsentMember` に登録されているメンバーIDは、抽出候補から除外される。詳細は [02-archive-calendar.md](02-archive-calendar.md#急遽不参加-archivesectionabsentmember) を参照。

## 4-1. 組が分かれている2次会は抽出しない（2026-12-29〜、設計書11.24）

同じ日に2次会の区切りが2つ以上あるときは、2次会の結果を空（ゲーム `null`・参加者なし）で返す（`ParticipantComputationService.php:235`）。どの組の人かを決めきれないため。登録済みの参加者は、全部の組を合わせて見る（`ParticipantComputationService.php:199`）。

## 5. 定型文除去

`app/Services/Archive/DescriptionBoilerplateStripper.php`

概要欄からバナーブロック・リンク見出し・ハッシュタグ行・イベント告知段落（`📅日程|出演者|チケット|OPEN|START|■` 等にマッチ）を除去してから名前抽出・アルジャンタグ判定に使う。ただし**「アルジャン」という語を含む一般的な自己紹介文・所属タグを除去するルールは無い**ため、そこに単語が残っていれば1節の判定をすり抜ける。

## 6. 「配信アーカイブ取得」画面（ArchiveImportController::fetch）でのクォータ節約

対象機能: 「配信アーカイブ取得」→「①登録済みのセクションから取得」。

`app/Http/Controllers/Admin/ArchiveImportController.php:79-98`

- `section_id` 指定の場合、そのセクションの参加者のうち **`video_url` が既にpivotへ保存済みのメンバーは検索対象から除外する**（`79-92`）。設計書インポート（`archives:import-design-sheet`）等で既にURLが確定しているメインメンバーを、YouTube `search.list`（100ユニット/回、実質1日100回が上限）で無駄に再検索しないための節約。
- 対象メンバーが0人（全員URL確定済み）になった場合は `ArchiveImportOrchestrator::fetchAndStageForMembers()` 自体を呼ばず、APIを一切叩かずに終了する（`117-136`）。
- 除外した人数は `skipped_with_url` として確認画面（`resources/views/admin/archive-import/review.blade.php`）に表示される。
- **`date` + `member_ids` 指定（②日付と参加者を直接指定して取得）の経路にはこの除外は無い**。この経路はまだカレンダー未登録の日付が対象で、セクションのpivotが存在しないため、既存URLの有無を判定する手段がない。
- 2026-10-17以前は、この画面はセクション内の全メンバーを無条件で検索しており、URL確定済みメンバーもクォータを消費していた（不具合として修正）。

## 7. 非同期化（ジョブキュー）

以下のエンドポイントは、メンバー数×対応プラットフォーム数ぶんの外部API呼び出し（ページング・リトライ込み）が発生し、Webリクエスト内で同期実行すると504 Gateway Timeoutを起こすため、ジョブキューに投げてポーリングする方式になっている。

- `AdminArchiveController::computeParticipants` → `App\Jobs\ComputeArchiveParticipantsJob`（最初に対応。`admin.archives.compute-participants.status` をポーリング）
- `AdminArchiveController::extractParticipantsFromVideo` → `App\Jobs\ExtractParticipantsFromVideoJob`（`admin.archives.extract-participants-from-video.status` をポーリング）
- `ArchiveImportController::fetch` → `App\Jobs\FetchArchiveImportCandidatesJob`（通常のフォームPOST→リダイレクトだったため、`resources/views/admin/archive-import/index.blade.php` 側でJSによるsubmit横取り+ポーリングに変更。結果はセッションフラッシュではなくCacheに置き、完了後に `admin.archive-import.review?fetch_token=<token>` へ遷移して読む。`ArchiveImportController::review` 参照）

同様に同期ループでAPIを呼んでいる他のエンドポイント（`AdminSpecialArchiveController::fillMissingUrls` 等）は、本稿執筆時点ではまだ未対応。

## 8. TwitchのVOD保持期間（60日）によるAPI呼び出しスキップ

`app/Services/Archive/TwitchArchiveFetcher.php:26,44-46`（`VOD_RETENTION_DAYS = 60`）

TwitchはVODを配信から約60日でサーバーから自動削除する仕様がある（[[twitch_vod_60day_expiration]]参照）。`fetchCandidates()`は「最新から遡って`$from`に到達するまでページングする」実装のため、`$to`が60日より前の日付だと、全動画の`created_at`が`$to`より新しいまま候補が尽きるまで無駄にページングし続けていた（2023年等の古い日付を指定すると数分かかっていた原因）。`$to`が60日より古い場合はAPI呼び出し自体を行わず即座に空を返すようにして回避している。

ツイキャス（`TwitcastingArchiveFetcher`）には同様の既知の自動削除期限が無いため、この短絡は入れていない。

## 9. YouTube候補取得はsearch.listを使わない（2026-10-24〜）

`app/Services/Archive/YoutubeArchiveFetcher.php:68-72`、`app/Services/Archive/ParticipantComputationService.php:873-886`

- 「抽出」ボタン（`YoutubeArchiveFetcher::fetchForChannel`）と「公式編集動画」欄の自動入力（`ParticipantComputationService::findOfficialVideoForDate`）は、どちらも `YoutubeMemberArchiveSyncService::fetchChannelUploadVideos()`（`playlistItems.list`、1ユニット/回・10,000ユニット/日枠）を使う。
- 従来は `search.list`（100ユニット/回・実質1日100回上限）ベースの `searchChannelVideosByDate()` を使っていたが、この上限がすぐ枯渇するため廃止した（同メソッドは削除済み）。
- `search.list` が今も残っているのは `YoutubeMemberArchiveSyncService::searchChannelCandidates()`（チャンネルID未登録のメンバーを名前で検索する、管理画面での手動登録用途のみ）だけ。日付範囲で動画候補を探す経路は全てplaylistItems.list/videos.list（1ユニット系）に統一されている。
- 補足: `scripts/gas/design-sheet-rss-fetch.gs` に、YouTube Data APIを一切使わずチャンネルのRSSフィードから新着動画を拾い、設計書スプレッドシートの別タブ（「RSS取得候補」）へ下書きとして書き出すApps Scriptを用意している。本番の設計書タブへの転記・配信枠と判定の最終確認は人が行う前提（本番タブは書き換えない）。

### 9-1. playlistItems.list化による副作用: 古い日付ほど遅くなる

`search.list`は「対象日がどれだけ過去でも呼び出し回数が一定」という性質があったが、`playlistItems.list`ベースの`fetchPlaylistVideos()`（`YoutubeMemberArchiveSyncService.php`）は「最新の投稿から対象日まで1ページずつ遡る」実装のため、**対象日が古いほど・チャンネルの投稿頻度が高いほどページ数（＝API呼び出し回数・所要時間）が増える**。2023年2月のような3年近く前の日付を投稿頻度の高いメンバー十数人分インポートすると、1回のジョブで300秒以上かかることがある（`FetchArchiveImportCandidatesJob`のタイムアウトは900秒）。

これを緩和するため、`$playlistWalkCache`（遡り結果：取得済みアイテム・次ページトークン・遡り終わったか）は、従来の「サービスインスタンスの生存期間中（＝ジョブ1回の実行中）だけ使い回す」に加えて、Laravelの永続キャッシュ（`youtube_playlist_walk:{playlistId}`キー、24時間、`fetchYoutubeApi()`本体のレスポンスキャッシュと同じ期間）にも保存するようにした（`loadPersistedPlaylistWalkState()` / `savePersistedPlaylistWalkState()`）。同じチャンネルを別の古い日付で再度インポートする場合、2回目以降はキャッシュ済みの範囲まで遡り直さずに済む。新着動画の見落としリスクは、元々`fetchYoutubeApi()`自体が全レスポンスを24時間キャッシュしているため、この変更で新たに増えるものではない。

途中まで遡った結果を使い回している間に新しい動画が上がると、ページの境目がずれて同じ動画をもう一度読むことがある。そのため、遡り結果に足すときはすでにある動画IDを足さず（`fetchPlaylistVideos()`, `YoutubeMemberArchiveSyncService.php:971`）、永続キャッシュから読むときも動画IDで重複を除く（`loadPersistedPlaylistWalkState()`, `:1015`）。2回入ると「1件だけ見つかったら採用」の確認で2件と数えられて弾かれていた（2026-12-19、設計書11.16）。

それでも初回の遡りは遅いままなので、並列化（メンバー・プラットフォームごとの遡りは互いに独立）は本稿執筆時点では未対応。

## 10. 確認画面の保存・削除は、行の番号とURLの両方で行を指す（2026-12-08〜）

対象機能: 確認画面（`/admin/archive-import/review`）の「保存」「削除」「選択した行を一括保存」。

- スプシの候補は保存・削除のたびに行が消えて下の行が繰り上がるので、行の番号だけで指すと、古い画面から別の行を保存・削除してしまう（設計書11.8）。
- 画面は行の番号（`sheet_row`）とその行のURL（`url`）を送る。一括保存は `rows[i][sheet_row]`・`rows[i][url]`。
- `ArchiveImportOrchestrator::locateRow()`（`app/Services/Archive/ArchiveImportOrchestrator.php:252`）: 番号の行のURLが同じならその行、違えば同じURLの行を今のスプシから探す。見つからなければ `null`。
- `commitRow()`（`:272`）・`discardRow()`（`:332`）は、行が見つからなければ何もせず `false` を返し、コントローラーは「この候補はもう保存か削除されています。画面を読み直しました。」を出して確認画面に戻る（500にしない）。
- `commitRows()`（`:296`）は、先に全部の行を今のスプシの番号に直してから、大きい番号から保存・削除する。見つからなかった件数は「○件はもう保存か削除されていました」として出す。
- 画面では、保存・削除・一括保存のどれかを1回押すと、読み直されるまでボタンを押せなくする（`resources/views/admin/archive-import/review.blade.php:188`）。戻るボタンで古い画面が出たときは読み直す（`:195`）。

## 11. 確認画面から取得画面に戻る（設計書11.15、2026-12-12〜）

- 取得画面（`resources/views/admin/archive-import/index.blade.php`）は、「取得してスプシに保存」を押したときの条件（セクションとゲーム、または日付・参加者・ゲーム）をブラウザの `sessionStorage`（`archiveImportLastFetch`）に覚える（`rememberFetch()`）。`?restore=1` で開いたときだけ入れ直す（`restoreFetch()`）。メニューから開いたときは空のまま。
- 確認画面（`review.blade.php`）の「取得画面へ戻る」は `?restore=1` 付き。`fetch_token` の結果に日付があれば「○月○日の編集画面へ」も出す。取得0件のときは、結果の枠の中にも同じボタンを出す。
- 取得0件で `message` が `ok` のときは「新しい動画は見つかりませんでした」、取得エラーがあれば「動画を取得できませんでした（下のエラーを確認してください）」と出す。
