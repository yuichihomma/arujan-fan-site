package main

import (
	"encoding/json"
	"errors"
	"os"
	"path/filepath"
)

// Video は1本の動画の生データ。一度保存したら、APIを呼ばずに何度でも絞り込み直せる。
type Video struct {
	ID                   string `json:"id"`
	Title                string `json:"title"`
	Description          string `json:"description"`
	PublishedAt          string `json:"published_at"`
	ActualStart          string `json:"actual_start,omitempty"`
	ActualEnd            string `json:"actual_end,omitempty"`
	ScheduledStart       string `json:"scheduled_start,omitempty"`
	Duration             string `json:"duration,omitempty"`
	LiveBroadcastContent string `json:"live_broadcast_content,omitempty"`
	DetailsFetched       bool   `json:"details_fetched"`
	Unavailable          bool   `json:"unavailable,omitempty"` // 非公開・削除済みなど
}

// Archive は1チャンネル分の保存ファイル（data/raw/<チャンネルID>.json）。
type Archive struct {
	ChannelID  string `json:"channel_id"`
	MemberName string `json:"member_name"`
	// Complete がtrueなら、過去分を取り終えている（最後のページまで、または BackfilledSince まで）。
	Complete bool `json:"complete"`
	// BackfilledSince が空でなければ、過去分はこの日付までで遡りを止めている。
	// これより古い動画が必要になったら、このファイルを消して取り直す。
	BackfilledSince string `json:"backfilled_since,omitempty"`
	// NextPageToken は過去分取得の再開位置。途中で止まっても次回ここから続ける。
	NextPageToken string  `json:"next_page_token,omitempty"`
	LastRunAt     string  `json:"last_run_at,omitempty"`
	Videos        []Video `json:"videos"` // 新しい順
}

func archivePath(dataDir, channelID string) string {
	return filepath.Join(dataDir, "raw", channelID+".json")
}

func loadArchive(dataDir, channelID string) (*Archive, error) {
	b, err := os.ReadFile(archivePath(dataDir, channelID))
	if errors.Is(err, os.ErrNotExist) {
		return &Archive{ChannelID: channelID, Videos: []Video{}}, nil
	}
	if err != nil {
		return nil, err
	}
	var a Archive
	if err := json.Unmarshal(b, &a); err != nil {
		return nil, err
	}
	return &a, nil
}

// save は一時ファイルに書いてから置き換えるので、途中で止まってもファイルが壊れない。
func (a *Archive) save(dataDir string) error {
	path := archivePath(dataDir, a.ChannelID)
	if err := os.MkdirAll(filepath.Dir(path), 0o755); err != nil {
		return err
	}
	b, err := json.MarshalIndent(a, "", "  ")
	if err != nil {
		return err
	}
	tmp := path + ".tmp"
	if err := os.WriteFile(tmp, b, 0o644); err != nil {
		return err
	}
	return os.Rename(tmp, path)
}

func loadAllArchives(dataDir string) ([]*Archive, error) {
	paths, err := filepath.Glob(filepath.Join(dataDir, "raw", "*.json"))
	if err != nil {
		return nil, err
	}
	var out []*Archive
	for _, p := range paths {
		b, err := os.ReadFile(p)
		if err != nil {
			return nil, err
		}
		var a Archive
		if err := json.Unmarshal(b, &a); err != nil {
			return nil, err
		}
		out = append(out, &a)
	}
	return out, nil
}
