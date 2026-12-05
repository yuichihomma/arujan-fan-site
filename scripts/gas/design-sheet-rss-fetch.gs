/**
 * YouTube Data APIのクォータ（search.list = 実質100回/日）を一切消費せずに、
 * 各メンバーチャンネルの新着動画（RSSフィード、直近15件まで）を「設計書」スプレッドシートの
 * 候補タブ（STAGING_SHEET_NAME）に書き出すスクリプト。
 *
 * 本番のメンバーごとのタブ（DesignSheetImportService::fetchArujanRowsが読む方）は
 * 一切書き換えない。配信枠・最終的な「アルジャン判定」・どの日のイベントかの確定は
 * 人が候補タブを見て本番タブへ転記する際に行う前提（このスクリプトは下書きを作るだけ）。
 *
 * RSSフィード（https://www.youtube.com/feeds/videos.xml?channel_id=...）は
 * APIキー・クォータ不要だが、各チャンネル直近15件までしか取れない点に注意。
 * 配信直後〜数日以内に拾う運用（トリガーを数時間おきに回す）を想定している。
 * 古い日付のbackfillにはそもそも使えない（アプリ側のplaylistItems.list経由の
 * 取得ロジックに任せる）。
 *
 * セットアップ:
 * 1. 対象スプレッドシートの「拡張機能 > Apps Script」でこの内容を貼り付ける。
 * 2. 下のCHANNELS定数に、メンバー名とYouTubeチャンネルID（UCから始まる24文字）を設定する
 *    （本番アプリのMember.youtube_channel_id / arujan_youtube_channel_idと同じ値）。
 * 3. fetchAllChannelsを一度手動実行して、「RSS取得候補」タブが作られ、
 *    意図した行が入ることを確認する。
 * 4. 問題なければ、トリガー（時間主導型・例: 3〜6時間おき）でfetchAllChannelsを登録する。
 */

var STAGING_SHEET_NAME = 'RSS取得候補';

// メンバー名 => YouTubeチャンネルIDの配列（アルジャン専用サブチャンネルがあれば併記）。
// 要設定: 下記はダミー値なので、実際のチャンネルIDに置き換えること。
var CHANNELS = {
  '公式': ['UCXXXXXXXXXXXXXXXXXXXXXX'],
  'ポン酢野郎': ['UCXXXXXXXXXXXXXXXXXXXXXX'],
  '瀬戸あさひ': ['UCXXXXXXXXXXXXXXXXXXXXXX'],
  'なつぴょん': ['UCXXXXXXXXXXXXXXXXXXXXXX'],
  'バブルケーキ': ['UCXXXXXXXXXXXXXXXXXXXXXX'],
  'はてな': ['UCXXXXXXXXXXXXXXXXXXXXXX'],
  'みさとらん': ['UCXXXXXXXXXXXXXXXXXXXXXX'],
};

var ATOM_NS = XmlService.getNamespace('http://www.w3.org/2005/Atom');
var YT_NS = XmlService.getNamespace('yt', 'http://www.youtube.com/xml/schemas/2015');
var MEDIA_NS = XmlService.getNamespace('media', 'http://search.yahoo.com/mrss/');

function fetchAllChannels() {
  var sheet = getOrCreateStagingSheet_();
  var existingUrls = getExistingUrls_(sheet);
  var rows = [];

  Object.keys(CHANNELS).forEach(function (memberName) {
    CHANNELS[memberName].forEach(function (channelId) {
      if (!channelId || channelId.indexOf('UC') !== 0) {
        return;
      }

      try {
        fetchChannelEntries_(channelId).forEach(function (entry) {
          if (existingUrls.has(entry.url)) {
            return;
          }

          var isArujanTagged = entry.title.indexOf('アルジャン') !== -1
            || entry.description.indexOf('アルジャン') !== -1;

          if (!isArujanTagged) {
            return;
          }

          rows.push([
            new Date(),
            memberName,
            entry.title,
            entry.url,
            entry.publishedJst,
            guessEventDate_(entry.publishedDate),
            'アルジャン',
            false,
          ]);
          existingUrls.add(entry.url);
        });
      } catch (error) {
        Logger.log('channel fetch failed: ' + channelId + ' / ' + error);
      }
    });
  });

  if (rows.length > 0) {
    sheet.getRange(sheet.getLastRow() + 1, 1, rows.length, rows[0].length).setValues(rows);
  }

  Logger.log('added ' + rows.length + ' rows');
}

function getOrCreateStagingSheet_() {
  var ss = SpreadsheetApp.getActiveSpreadsheet();
  var sheet = ss.getSheetByName(STAGING_SHEET_NAME);

  if (!sheet) {
    sheet = ss.insertSheet(STAGING_SHEET_NAME);
    sheet.appendRow([
      '取得日時',
      'メンバー名',
      'タイトル',
      'URL',
      '公開日時(JST)',
      '推定配信日(目安)',
      '判定候補',
      '取り込み済み',
    ]);
  }

  return sheet;
}

// D列（URL）を見て、既にRSS取得済み（前回実行分）の動画を重複追加しないようにする。
function getExistingUrls_(sheet) {
  var lastRow = sheet.getLastRow();
  var urls = new Set();

  if (lastRow < 2) {
    return urls;
  }

  sheet.getRange(2, 4, lastRow - 1, 1).getValues().forEach(function (row) {
    if (row[0]) {
      urls.add(row[0]);
    }
  });

  return urls;
}

function fetchChannelEntries_(channelId) {
  var url = 'https://www.youtube.com/feeds/videos.xml?channel_id=' + encodeURIComponent(channelId);
  var response = UrlFetchApp.fetch(url, { muteHttpExceptions: true });

  if (response.getResponseCode() !== 200) {
    throw new Error('RSS fetch failed with status ' + response.getResponseCode());
  }

  var root = XmlService.parse(response.getContentText()).getRootElement();

  return root.getChildren('entry', ATOM_NS).map(function (entry) {
    var videoIdElement = entry.getChild('videoId', YT_NS);
    var videoId = videoIdElement ? videoIdElement.getText() : '';
    var title = entry.getChild('title', ATOM_NS).getText();
    var published = entry.getChild('published', ATOM_NS).getText();
    var group = entry.getChild('group', MEDIA_NS);
    var descriptionElement = group ? group.getChild('description', MEDIA_NS) : null;
    var description = descriptionElement ? descriptionElement.getText() : '';
    var publishedDate = new Date(published);

    return {
      videoId: videoId,
      title: title,
      description: description,
      url: 'https://www.youtube.com/watch?v=' + videoId,
      publishedDate: publishedDate,
      publishedJst: Utilities.formatDate(publishedDate, 'Asia/Tokyo', 'yyyy/MM/dd HH:mm'),
    };
  }).filter(function (entry) {
    return entry.videoId !== '';
  });
}

/**
 * 公開(配信開始)時刻から「どの日のイベントか」を目安として推定する。
 * 本家アプリのSectionTimeWindowsの4次会が翌8:00までのため、0:00〜7:59に公開された動画は
 * 前日のイベント扱いとし、8:00以降は当日扱いとする（昼に始まる0次会・特別回を前日にしないため）。
 * あくまで目安であり、本番タブへ転記する際に人が最終確認すること
 * （日付の境界をまたいで配信するケースなど、機械的な推定では判断を誤ることがある）。
 */
function guessEventDate_(publishedDate) {
  var hour = Number(Utilities.formatDate(publishedDate, 'Asia/Tokyo', 'H'));
  var jstDateString = Utilities.formatDate(publishedDate, 'Asia/Tokyo', 'yyyy/MM/dd');
  var eventDate = new Date(jstDateString);

  if (hour < 8) {
    eventDate.setDate(eventDate.getDate() - 1);
  }

  return Utilities.formatDate(eventDate, 'Asia/Tokyo', 'yyyy/M/d');
}
