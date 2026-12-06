package main

import (
	"bytes"
	"context"
	"encoding/json"
	"fmt"
	"net/http"
	"net/http/httptest"
	"strconv"
	"strings"
	"sync"
	"testing"
	"time"
)

// fakeYouTube はplaylistItems.list / videos.list だけを真似る偽サーバー。
type fakeYouTube struct {
	mu          sync.Mutex
	videos      []string // 新しい順の動画ID
	unavailable map[string]bool
	old         map[string]bool // trueの動画は2020年公開として返す（それ以外は2026-07-15）
	calls       map[string]int
	quotaAfter  int // 0以外なら、この回数を超えた呼び出しでquotaExceededを返す
}

func newFake(n int) *fakeYouTube {
	f := &fakeYouTube{unavailable: map[string]bool{}, old: map[string]bool{}, calls: map[string]int{}}
	for i := n; i >= 1; i-- {
		f.videos = append(f.videos, fmt.Sprintf("v%03d", i))
	}
	return f
}

func (f *fakeYouTube) prepend(ids ...string) {
	f.mu.Lock()
	defer f.mu.Unlock()
	f.videos = append(append([]string{}, ids...), f.videos...)
}

func (f *fakeYouTube) total() int {
	f.mu.Lock()
	defer f.mu.Unlock()
	return f.calls["playlistItems"] + f.calls["videos"]
}

func (f *fakeYouTube) ServeHTTP(w http.ResponseWriter, r *http.Request) {
	f.mu.Lock()
	defer f.mu.Unlock()
	endpoint := strings.TrimPrefix(r.URL.Path, "/")
	f.calls[endpoint]++
	if f.quotaAfter > 0 && f.calls["playlistItems"]+f.calls["videos"] > f.quotaAfter {
		w.WriteHeader(http.StatusForbidden)
		fmt.Fprint(w, `{"error":{"message":"quota","errors":[{"reason":"quotaExceeded"}]}}`)
		return
	}
	q := r.URL.Query()
	switch endpoint {
	case "playlistItems":
		off, _ := strconv.Atoi(q.Get("pageToken"))
		end := off + 50
		if end > len(f.videos) {
			end = len(f.videos)
		}
		type item struct {
			Snippet        map[string]string `json:"snippet"`
			ContentDetails map[string]string `json:"contentDetails"`
		}
		resp := struct {
			NextPageToken string `json:"nextPageToken,omitempty"`
			Items         []item `json:"items"`
		}{}
		for _, id := range f.videos[off:end] {
			title := "雑談 " + id
			if strings.HasSuffix(id, "0") {
				title = "【アルジャン】Among Us " + id
			}
			published := "2026-07-15T13:00:00Z"
			if f.old[id] {
				published = "2020-01-01T13:00:00Z"
			}
			resp.Items = append(resp.Items, item{
				Snippet:        map[string]string{"title": title, "description": "", "publishedAt": published},
				ContentDetails: map[string]string{"videoId": id, "videoPublishedAt": published},
			})
		}
		if end < len(f.videos) {
			resp.NextPageToken = strconv.Itoa(end)
		}
		json.NewEncoder(w).Encode(resp)
	case "videos":
		var items []map[string]any
		for _, id := range strings.Split(q.Get("id"), ",") {
			if f.unavailable[id] {
				continue
			}
			items = append(items, map[string]any{
				"id":             id,
				"snippet":        map[string]string{"liveBroadcastContent": "none"},
				"contentDetails": map[string]string{"duration": "PT2H5M3S"},
				"liveStreamingDetails": map[string]string{
					"actualStartTime": "2026-07-15T12:30:00Z", "actualEndTime": "2026-07-15T14:35:03Z",
				},
			})
		}
		json.NewEncoder(w).Encode(map[string]any{"items": items})
	default:
		http.NotFound(w, r)
	}
}

const testChannel = "UCabcdefghijklmnopqrstuv"

func newTestCollector(t *testing.T, srv *httptest.Server, dir string, budget int) *Collector {
	t.Helper()
	c := NewClient("test-key", budget)
	c.BaseURL = srv.URL
	c.Sleep = func(time.Duration) {}
	return &Collector{Client: c, DataDir: dir, Now: func() time.Time { return time.Unix(0, 0) }}
}

func TestBackfillResumesAfterBudgetWithoutDuplicates(t *testing.T) {
	fake := newFake(120) // 3ページ分
	srv := httptest.NewServer(fake)
	defer srv.Close()
	dir := t.TempDir()

	// 1回目: 予算2ユニット → 2ページ（100本）で止まる
	col := newTestCollector(t, srv, dir, 2)
	err := col.CollectChannel(context.Background(), "テスト", testChannel)
	if !IsStopError(err) {
		t.Fatalf("予算切れで止まるはず: %v", err)
	}
	a, _ := loadArchive(dir, testChannel)
	if a.Complete || len(a.Videos) != 100 || a.NextPageToken != "100" {
		t.Fatalf("途中保存が不正: complete=%v videos=%d token=%q", a.Complete, len(a.Videos), a.NextPageToken)
	}

	// 2回目: 続きから再開して完了する
	col = newTestCollector(t, srv, dir, 100)
	if err := col.CollectChannel(context.Background(), "テスト", testChannel); err != nil {
		t.Fatal(err)
	}
	a, _ = loadArchive(dir, testChannel)
	if !a.Complete || len(a.Videos) != 120 {
		t.Fatalf("完了していない: complete=%v videos=%d", a.Complete, len(a.Videos))
	}
	seen := map[string]bool{}
	for _, v := range a.Videos {
		if seen[v.ID] {
			t.Fatalf("重複: %s", v.ID)
		}
		seen[v.ID] = true
		if !v.DetailsFetched || v.ActualStart == "" {
			t.Fatalf("詳細が未取得: %s", v.ID)
		}
	}
	// 2回目の消費: 残り1ページ + 完了直後の差分1ページ + 詳細3回（50+50+20本）= 5
	if col.Client.Used != 5 {
		t.Fatalf("2回目の消費ユニット = %d, want 5", col.Client.Used)
	}
}

func TestIncrementalFetchesOnlyNewVideos(t *testing.T) {
	fake := newFake(120)
	srv := httptest.NewServer(fake)
	defer srv.Close()
	dir := t.TempDir()

	if err := newTestCollector(t, srv, dir, 0).CollectChannel(context.Background(), "テスト", testChannel); err != nil {
		t.Fatal(err)
	}

	fake.prepend("new3", "new2", "new1")
	col := newTestCollector(t, srv, dir, 0)
	if err := col.CollectChannel(context.Background(), "テスト", testChannel); err != nil {
		t.Fatal(err)
	}
	a, _ := loadArchive(dir, testChannel)
	if len(a.Videos) != 123 || a.Videos[0].ID != "new3" || a.Videos[2].ID != "new1" {
		t.Fatalf("新着が先頭に入っていない: len=%d first=%s", len(a.Videos), a.Videos[0].ID)
	}
	// 差分1ページ + 新着3本の詳細1回 = 2ユニット
	if col.Client.Used != 2 {
		t.Fatalf("差分取得の消費ユニット = %d, want 2", col.Client.Used)
	}
}

func TestIncrementalInterruptedDoesNotLeaveGap(t *testing.T) {
	fake := newFake(10)
	srv := httptest.NewServer(fake)
	defer srv.Close()
	dir := t.TempDir()
	if err := newTestCollector(t, srv, dir, 0).CollectChannel(context.Background(), "テスト", testChannel); err != nil {
		t.Fatal(err)
	}

	// 新着60本（2ページ分）。1ページ目だけ取ったところで予算切れ。
	var ids []string
	for i := 60; i >= 1; i-- {
		ids = append(ids, fmt.Sprintf("n%02d", i))
	}
	fake.prepend(ids...)
	err := newTestCollector(t, srv, dir, 1).CollectChannel(context.Background(), "テスト", testChannel)
	if !IsStopError(err) {
		t.Fatalf("予算切れで止まるはず: %v", err)
	}
	if a, _ := loadArchive(dir, testChannel); len(a.Videos) != 10 {
		t.Fatalf("半端な差分を保存してはいけない: %d本", len(a.Videos))
	}

	if err := newTestCollector(t, srv, dir, 0).CollectChannel(context.Background(), "テスト", testChannel); err != nil {
		t.Fatal(err)
	}
	if a, _ := loadArchive(dir, testChannel); len(a.Videos) != 70 {
		t.Fatalf("取りこぼしがある: %d本, want 70", len(a.Videos))
	}
}

func TestBackfillStopsAtSinceAndFetchesDetailsOnlyForKeyword(t *testing.T) {
	// v120〜v081 は2026年、v080〜v001 は2020年の公開。1ページ目（v120〜v071）の途中から古くなる。
	fake := newFake(120)
	for i := 1; i <= 80; i++ {
		fake.old[fmt.Sprintf("v%03d", i)] = true
	}
	srv := httptest.NewServer(fake)
	defer srv.Close()
	dir := t.TempDir()

	col := newTestCollector(t, srv, dir, 0)
	col.Since = time.Date(2022, 12, 1, 0, 0, 0, 0, jst)
	col.DetailKeyword = "アルジャン"
	if err := col.CollectChannel(context.Background(), "テスト", testChannel); err != nil {
		t.Fatal(err)
	}

	a, _ := loadArchive(dir, testChannel)
	if !a.Complete || a.BackfilledSince != "2022-12-01" || a.NextPageToken != "" {
		t.Fatalf("Sinceで完了扱いになっていない: complete=%v since=%q token=%q", a.Complete, a.BackfilledSince, a.NextPageToken)
	}
	if len(a.Videos) != 50 {
		t.Fatalf("2ページ目以降を取りに行っている: %d本", len(a.Videos))
	}
	// 詳細を取ったのは、2026年公開で「アルジャン」を含む v120, v110, v100, v090 だけ。
	var detailed []string
	for _, v := range a.Videos {
		if v.DetailsFetched {
			detailed = append(detailed, v.ID)
		}
	}
	if strings.Join(detailed, ",") != "v120,v110,v100,v090" {
		t.Fatalf("詳細を取った動画が違う: %v", detailed)
	}
	// 過去分1ページ + 完了直後の差分1ページ + 詳細1回 = 3ユニット
	if col.Client.Used != 3 {
		t.Fatalf("消費ユニット = %d, want 3", col.Client.Used)
	}

	// 2回目: 新着が無ければ差分1ページだけ。詳細を取らなかった動画を取り直しに行かない。
	col = newTestCollector(t, srv, dir, 0)
	col.Since = time.Date(2022, 12, 1, 0, 0, 0, 0, jst)
	col.DetailKeyword = "アルジャン"
	if err := col.CollectChannel(context.Background(), "テスト", testChannel); err != nil {
		t.Fatal(err)
	}
	if col.Client.Used != 1 {
		t.Fatalf("2回目の消費ユニット = %d, want 1", col.Client.Used)
	}
}

func TestQuotaExceededStopsAndMarksUnavailable(t *testing.T) {
	fake := newFake(3)
	fake.unavailable["v002"] = true
	srv := httptest.NewServer(fake)
	defer srv.Close()
	dir := t.TempDir()

	if err := newTestCollector(t, srv, dir, 0).CollectChannel(context.Background(), "テスト", testChannel); err != nil {
		t.Fatal(err)
	}
	a, _ := loadArchive(dir, testChannel)
	for _, v := range a.Videos {
		if v.ID == "v002" && !v.Unavailable {
			t.Fatal("非公開・削除済みの動画に印が付いていない")
		}
	}

	fake.quotaAfter = fake.total()
	err := newTestCollector(t, srv, dir, 0).CollectChannel(context.Background(), "テスト", testChannel)
	if err != ErrQuota {
		t.Fatalf("got %v, want ErrQuota", err)
	}
}

func TestErrorsDoNotLeakAPIKey(t *testing.T) {
	c := NewClient("SECRET-KEY", 0)
	c.BaseURL = "http://127.0.0.1:1" // 接続できない
	c.Sleep = func(time.Duration) {}
	_, err := c.ListPlaylistPage(context.Background(), "UUx", "")
	if err == nil || strings.Contains(err.Error(), "SECRET-KEY") {
		t.Fatalf("エラーにAPIキーが含まれている: %v", err)
	}
}

func TestEventDate(t *testing.T) {
	cases := map[string]string{
		"2026-07-15T13:30:00Z": "2026-07-15", // JST 22:30 → 当日
		"2026-07-15T17:00:00Z": "2026-07-15", // JST 翌02:00 → 前日のイベント
		"2026-07-15T07:00:00Z": "2026-07-15", // JST 16:00 → 当日
		"2026-02-21T05:12:00Z": "2026-02-21", // JST 14:12 → 当日（昼開始の0次会）
		"2026-07-14T23:00:00Z": "2026-07-15", // JST 08:00 → 当日
		"2026-07-14T22:59:00Z": "2026-07-14", // JST 07:59 → 前日の4次会扱い
	}
	for in, want := range cases {
		ts, _ := time.Parse(time.RFC3339, in)
		if got := eventDate(ts); got != want {
			t.Errorf("eventDate(%s) = %s, want %s", in, got, want)
		}
	}
}

func TestFormatDuration(t *testing.T) {
	cases := map[string]string{"PT2H5M3S": "2:05:03", "PT45S": "0:00:45", "P1DT1H": "25:00:00", "P0D": ""}
	for in, want := range cases {
		if got := formatDuration(in); got != want {
			t.Errorf("formatDuration(%s) = %q, want %q", in, got, want)
		}
	}
}

func TestWriteCandidatesFiltersByKeyword(t *testing.T) {
	archives := []*Archive{{MemberName: "テスト", Videos: []Video{
		{ID: "a", Title: "【アルジャン】Among Us", ActualStart: "2026-07-15T12:30:00Z", Duration: "PT2H"},
		{ID: "b", Title: "雑談", Description: "アルジャン所属", PublishedAt: "2026-07-16T12:00:00Z"},
		{ID: "c", Title: "雑談", PublishedAt: "2026-07-16T12:00:00Z"},
		{ID: "d", Title: "アルジャン", PublishedAt: "2026-07-16T12:00:00Z", Unavailable: true},
	}}}
	var buf bytes.Buffer
	n, err := WriteCandidates(&buf, archives, "アルジャン", "", "")
	if err != nil {
		t.Fatal(err)
	}
	if n != 2 {
		t.Fatalf("候補数 = %d, want 2", n)
	}
	out := buf.String()
	if !strings.Contains(out, "2026-07-15,2026-07-15 21:30,テスト,タイトル,配信,2:00:00") {
		t.Fatalf("タイトル一致の行が不正:\n%s", out)
	}
	if !strings.Contains(out, "概要欄,動画") {
		t.Fatalf("概要欄一致の行がない:\n%s", out)
	}
}
