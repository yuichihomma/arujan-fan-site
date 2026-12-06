package main

import (
	"context"
	"errors"
	"fmt"
	"io"
	"strings"
	"time"
)

// Collector は1チャンネルずつ「全動画リスト」を取って保存する。
//
// 方針: 1回だけ全部取って保存し、二度と同じページを取りに行かない。
//   - 初回（過去分）: アップロード再生リストを、Sinceより古い動画が続くところ（Sinceが空なら
//     最後のページ）までめくる。1ページごとに保存し、予算切れで止まったら次回その続きから再開する。
//   - 2回目以降: 先頭ページから、保存済みの動画に行き当たるまでだけめくる（通常1ユニット）。
//   - 詳細（配信の実際の開始時刻など）は、まだ取っていない動画だけ50本ずつまとめて取る。
//     DetailKeywordがあれば、タイトルか概要欄にそれを含む動画だけに絞る。
type Collector struct {
	Client  *Client
	DataDir string
	Log     io.Writer
	Now     func() time.Time
	// Since より前に公開された動画しか無くなったら、過去分の遡りを止める（ゼロ値なら止めない）。
	Since time.Time
	// DetailKeyword を含む動画だけ詳細を取る（空なら全動画）。絞り込みに使うタイトル・概要欄は
	// 一覧の時点で手に入るので、詳細が要るのは候補になる動画だけ。
	DetailKeyword string
}

// 2回目以降の取得で「ここから先は取得済み」と判断するのに必要な、既知の動画の数。
// 予約投稿・プレミア公開で並び順が前後することがあるため、1本だけでは打ち切らない。
// 過去分の遡りを Since で止めるときも、同じ理由で古い動画がこの本数続くまで止めない。
const knownStopThreshold = 5

func uploadsPlaylistID(channelID string) (string, error) {
	if !strings.HasPrefix(channelID, "UC") || len(channelID) != 24 {
		return "", fmt.Errorf("チャンネルIDの形式が不正です: %q（UCから始まる24文字）", channelID)
	}
	return "UU" + channelID[2:], nil
}

func (c *Collector) logf(format string, args ...any) {
	if c.Log != nil {
		fmt.Fprintf(c.Log, format+"\n", args...)
	}
}

// CollectChannel は1チャンネルを取得・保存する。予算切れ等で途中終了しても、それまでの分は保存済み。
func (c *Collector) CollectChannel(ctx context.Context, memberName, channelID string) error {
	playlistID, err := uploadsPlaylistID(channelID)
	if err != nil {
		return err
	}
	a, err := loadArchive(c.DataDir, channelID)
	if err != nil {
		return err
	}
	a.MemberName = memberName

	known := make(map[string]bool, len(a.Videos))
	for _, v := range a.Videos {
		known[v.ID] = true
	}

	if !a.Complete {
		err = c.backfill(ctx, a, playlistID, known)
		// 過去分を取り終えた直後は、取得中に増えた新着を拾うため続けて差分取得する。
		if err == nil {
			err = c.incremental(ctx, a, playlistID, known)
		}
	} else {
		err = c.incremental(ctx, a, playlistID, known)
	}
	if err == nil {
		err = c.fetchDetails(ctx, a)
	}

	a.LastRunAt = c.Now().Format(time.RFC3339)
	if saveErr := a.save(c.DataDir); saveErr != nil {
		return saveErr
	}
	return err
}

func videoFromItem(title, description, snippetPublishedAt, videoID, videoPublishedAt string) Video {
	published := videoPublishedAt
	if published == "" {
		published = snippetPublishedAt
	}
	return Video{ID: videoID, Title: title, Description: description, PublishedAt: published}
}

func (c *Collector) backfill(ctx context.Context, a *Archive, playlistID string, known map[string]bool) error {
	restarted := false
	consecutiveOld := 0
	for {
		resp, err := c.Client.ListPlaylistPage(ctx, playlistID, a.NextPageToken)
		if errors.Is(err, ErrInvalidPageToken) && a.NextPageToken != "" && !restarted {
			// 再開位置が使えなくなった場合は先頭からやり直す（取得済みの動画は重複登録しない）。
			c.logf("  %s: 再開位置が無効なため先頭から取り直します", a.MemberName)
			a.NextPageToken = ""
			restarted = true
			continue
		}
		if err != nil {
			return err
		}

		added := 0
		reachedSince := false
		for _, item := range resp.Items {
			id := item.ContentDetails.VideoID
			if id == "" {
				continue
			}
			v := videoFromItem(item.Snippet.Title, item.Snippet.Description,
				item.Snippet.PublishedAt, id, item.ContentDetails.VideoPublishedAt)
			if c.isBeforeSince(v) {
				consecutiveOld++
				if consecutiveOld >= knownStopThreshold {
					reachedSince = true
				}
			} else {
				consecutiveOld = 0
			}
			if known[id] {
				continue
			}
			known[id] = true
			a.Videos = append(a.Videos, v)
			added++
		}
		a.NextPageToken = resp.NextPageToken
		if reachedSince {
			// 対象期間より前まで遡り終えた。これより古いページは取りに行かない。
			a.Complete = true
			a.NextPageToken = ""
			a.BackfilledSince = c.Since.Format("2006-01-02")
		} else if resp.NextPageToken == "" {
			a.Complete = true
		}
		if err := a.save(c.DataDir); err != nil {
			return err
		}
		c.logf("  %s: 過去分 +%d本（累計%d本）", a.MemberName, added, len(a.Videos))
		if a.Complete {
			return nil
		}
	}
}

// isBeforeSince は、Since が設定されていて、動画の公開日時がそれより前かどうか。
// 日時が読めない動画（非公開など）は判断材料にしない。
func (c *Collector) isBeforeSince(v Video) bool {
	if c.Since.IsZero() {
		return false
	}
	t, err := time.Parse(time.RFC3339, v.PublishedAt)
	if err != nil {
		return false
	}
	return t.Before(c.Since)
}

// needsDetails は、この動画の詳細を取る必要があるかどうか。
func (c *Collector) needsDetails(v Video) bool {
	if v.DetailsFetched {
		return false
	}
	if c.isBeforeSince(v) {
		return false
	}
	if c.DetailKeyword == "" {
		return true
	}
	return strings.Contains(v.Title, c.DetailKeyword) || strings.Contains(v.Description, c.DetailKeyword)
}

func (c *Collector) incremental(ctx context.Context, a *Archive, playlistID string, known map[string]bool) error {
	var fresh []Video
	token := ""
	for {
		resp, err := c.Client.ListPlaylistPage(ctx, playlistID, token)
		if err != nil {
			// 途中で止まった差分は捨てる。半端に保存すると、次回「先頭が既知」と判断して
			// その奥の未取得分を取りこぼすため。次回また先頭から取り直す。
			return err
		}
		knownOnPage := 0
		for _, item := range resp.Items {
			id := item.ContentDetails.VideoID
			if id == "" {
				continue
			}
			if known[id] {
				knownOnPage++
				continue
			}
			known[id] = true
			fresh = append(fresh, videoFromItem(item.Snippet.Title, item.Snippet.Description,
				item.Snippet.PublishedAt, id, item.ContentDetails.VideoPublishedAt))
		}
		threshold := knownStopThreshold
		if len(resp.Items) < threshold {
			threshold = len(resp.Items)
		}
		if knownOnPage >= threshold || resp.NextPageToken == "" {
			break
		}
		token = resp.NextPageToken
	}
	if len(fresh) > 0 {
		a.Videos = append(fresh, a.Videos...)
		c.logf("  %s: 新着 +%d本", a.MemberName, len(fresh))
	}
	return nil
}

func (c *Collector) fetchDetails(ctx context.Context, a *Archive) error {
	index := make(map[string]int, len(a.Videos))
	var pending []string
	for i, v := range a.Videos {
		index[v.ID] = i
		if c.needsDetails(v) {
			pending = append(pending, v.ID)
		}
	}

	for start := 0; start < len(pending); start += 50 {
		end := start + 50
		if end > len(pending) {
			end = len(pending)
		}
		batch := pending[start:end]
		resp, err := c.Client.ListVideos(ctx, batch)
		if err != nil {
			return err
		}

		returned := make(map[string]bool, len(resp.Items))
		for _, item := range resp.Items {
			i, ok := index[item.ID]
			if !ok {
				continue
			}
			returned[item.ID] = true
			v := &a.Videos[i]
			v.Duration = item.ContentDetails.Duration
			v.LiveBroadcastContent = item.Snippet.LiveBroadcastContent
			if d := item.LiveStreamingDetails; d != nil {
				v.ActualStart = d.ActualStartTime
				v.ActualEnd = d.ActualEndTime
				v.ScheduledStart = d.ScheduledStartTime
			}
			// 配信予定・配信中のものは開始・終了時刻が未確定なので、次回また取り直す。
			v.DetailsFetched = v.LiveBroadcastContent != "upcoming" && v.LiveBroadcastContent != "live"
		}
		for _, id := range batch {
			if !returned[id] {
				v := &a.Videos[index[id]]
				v.Unavailable = true
				v.DetailsFetched = true
			}
		}
		if err := a.save(c.DataDir); err != nil {
			return err
		}
	}
	if len(pending) > 0 {
		c.logf("  %s: 詳細 %d本", a.MemberName, len(pending))
	}
	return nil
}

// IsStopError は「今日はここまで、次回続きから」で終えてよいエラーかどうか。
func IsStopError(err error) bool {
	return errors.Is(err, ErrBudget) || errors.Is(err, ErrQuota) ||
		errors.Is(err, context.Canceled)
}
