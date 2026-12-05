package main

import (
	"context"
	"encoding/json"
	"errors"
	"fmt"
	"io"
	"net/http"
	"net/url"
	"time"
)

// 1回のAPI呼び出しで消費するユニット。playlistItems.list / videos.list はどちらも1。
// search.list（100ユニット）はこのツールでは一切使わない。
const unitsPerCall = 1

var (
	// ErrBudget は -budget で決めた今回の上限に達したことを表す（次回、続きから再開できる）。
	ErrBudget = errors.New("今回の予算（-budget）に達しました")
	// ErrQuota はYouTube側の1日の割り当てを使い切ったことを表す。
	ErrQuota = errors.New("YouTube APIの1日の割り当てを使い切りました")
	// ErrInvalidPageToken は保存していた再開位置が無効になったことを表す。
	ErrInvalidPageToken = errors.New("再開位置（pageToken）が無効になりました")
)

// Client はYouTube Data API v3の最小限のクライアント。
type Client struct {
	BaseURL string
	APIKey  string
	HTTP    *http.Client
	Budget  int // 0なら無制限
	Used    int
	Sleep   func(time.Duration)
}

func NewClient(apiKey string, budget int) *Client {
	return &Client{
		BaseURL: "https://www.googleapis.com/youtube/v3",
		APIKey:  apiKey,
		HTTP:    &http.Client{Timeout: 30 * time.Second},
		Budget:  budget,
		Sleep:   time.Sleep,
	}
}

func (c *Client) get(ctx context.Context, endpoint string, params url.Values, out any) error {
	params.Set("key", c.APIKey)
	u := c.BaseURL + "/" + endpoint + "?" + params.Encode()

	var lastErr error
	for attempt := 0; attempt < 3; attempt++ {
		if c.Budget > 0 && c.Used+unitsPerCall > c.Budget {
			return ErrBudget
		}
		if attempt > 0 {
			c.Sleep(time.Duration(attempt*2) * time.Second)
		}

		req, err := http.NewRequestWithContext(ctx, http.MethodGet, u, nil)
		if err != nil {
			return err
		}
		resp, err := c.HTTP.Do(req)
		if err != nil {
			// *url.Error はAPIキー入りのURLを含むので、中身のエラーだけ返す。
			var ue *url.Error
			if errors.As(err, &ue) {
				err = ue.Err
			}
			if ctx.Err() != nil {
				return ctx.Err()
			}
			lastErr = fmt.Errorf("%s: 通信エラー: %w", endpoint, err)
			continue
		}
		body, err := io.ReadAll(resp.Body)
		resp.Body.Close()
		// 不正なリクエストでも最低1ユニットは消費される。
		c.Used += unitsPerCall
		if err != nil {
			lastErr = fmt.Errorf("%s: 応答の読み込みに失敗: %w", endpoint, err)
			continue
		}
		if resp.StatusCode >= 500 {
			lastErr = fmt.Errorf("%s: サーバーエラー %d", endpoint, resp.StatusCode)
			continue
		}
		if resp.StatusCode != http.StatusOK {
			return classifyError(endpoint, resp.StatusCode, body)
		}
		return json.Unmarshal(body, out)
	}
	return lastErr
}

func classifyError(endpoint string, status int, body []byte) error {
	var e struct {
		Error struct {
			Message string `json:"message"`
			Errors  []struct {
				Reason string `json:"reason"`
			} `json:"errors"`
		} `json:"error"`
	}
	_ = json.Unmarshal(body, &e)
	for _, item := range e.Error.Errors {
		switch item.Reason {
		case "quotaExceeded", "dailyLimitExceeded", "rateLimitExceeded":
			return ErrQuota
		case "invalidPageToken":
			return ErrInvalidPageToken
		}
	}
	return fmt.Errorf("%s: HTTP %d: %s", endpoint, status, e.Error.Message)
}

type playlistItemsResponse struct {
	NextPageToken string `json:"nextPageToken"`
	Items         []struct {
		Snippet struct {
			Title       string `json:"title"`
			Description string `json:"description"`
			PublishedAt string `json:"publishedAt"`
		} `json:"snippet"`
		ContentDetails struct {
			VideoID          string `json:"videoId"`
			VideoPublishedAt string `json:"videoPublishedAt"`
		} `json:"contentDetails"`
	} `json:"items"`
}

// ListPlaylistPage はアップロード再生リストを新しい順に50件ずつ取得する（1ユニット）。
func (c *Client) ListPlaylistPage(ctx context.Context, playlistID, pageToken string) (*playlistItemsResponse, error) {
	params := url.Values{
		"part":       {"snippet,contentDetails"},
		"playlistId": {playlistID},
		"maxResults": {"50"},
	}
	if pageToken != "" {
		params.Set("pageToken", pageToken)
	}
	var resp playlistItemsResponse
	if err := c.get(ctx, "playlistItems", params, &resp); err != nil {
		return nil, err
	}
	return &resp, nil
}

type videosResponse struct {
	Items []struct {
		ID      string `json:"id"`
		Snippet struct {
			LiveBroadcastContent string `json:"liveBroadcastContent"`
		} `json:"snippet"`
		ContentDetails struct {
			Duration string `json:"duration"`
		} `json:"contentDetails"`
		LiveStreamingDetails *struct {
			ActualStartTime    string `json:"actualStartTime"`
			ActualEndTime      string `json:"actualEndTime"`
			ScheduledStartTime string `json:"scheduledStartTime"`
		} `json:"liveStreamingDetails"`
	} `json:"items"`
}

// ListVideos は最大50本の詳細（配信の実際の開始時刻・長さなど）をまとめて取得する（1ユニット）。
func (c *Client) ListVideos(ctx context.Context, ids []string) (*videosResponse, error) {
	joined := ""
	for i, id := range ids {
		if i > 0 {
			joined += ","
		}
		joined += id
	}
	params := url.Values{
		"part":       {"snippet,contentDetails,liveStreamingDetails"},
		"id":         {joined},
		"maxResults": {"50"},
	}
	var resp videosResponse
	if err := c.get(ctx, "videos", params, &resp); err != nil {
		return nil, err
	}
	return &resp, nil
}
