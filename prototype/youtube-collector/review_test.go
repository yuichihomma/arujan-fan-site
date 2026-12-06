package main

import (
	"bytes"
	"encoding/csv"
	"net/http"
	"net/http/httptest"
	"os"
	"path/filepath"
	"strings"
	"testing"
	"time"
)

const reviewCSV = "\xef\xbb\xbf" + `推定配信日,開始(JST),メンバー,一致箇所,種別,長さ,タイトル,URL,判定案,要確認の理由,推定配信枠,推定参加者,根拠,旧DBの同枠参加者,承認
2026-01-01,2026-01-01 21:00,はてな,タイトル,配信,2:00:00,アモアス #アルジャン,https://www.youtube.com/watch?v=aaa,アルジャン,,1次会,はてな、オシオン,同時配信: オシオン,オシオン,
2026-01-02,2026-01-02 15:30,ポン酢野郎,タイトル,配信,0:20:00,<script>歌枠</script>,https://www.youtube.com/watch?v=bbb,要確認,配信が短い,時間帯外,ポン酢野郎,,,
`

func newTestReviewStore(t *testing.T) (*ReviewStore, string) {
	t.Helper()
	dir := t.TempDir()
	in := filepath.Join(dir, "review.csv")
	if err := os.WriteFile(in, []byte(reviewCSV), 0o644); err != nil {
		t.Fatal(err)
	}
	dec := filepath.Join(dir, "decisions.json")
	s, err := NewReviewStore(in, dec)
	if err != nil {
		t.Fatal(err)
	}
	s.now = func() time.Time { return time.Date(2026, 12, 6, 0, 0, 0, 0, time.UTC) }
	return s, dec
}

func TestReviewLoadsRowsNewestFirst(t *testing.T) {
	s, _ := newTestReviewStore(t)
	if len(s.Rows) != 2 || s.Rows[0].VideoID != "bbb" || s.Rows[1].VideoID != "aaa" {
		t.Fatalf("rows = %+v", s.Rows)
	}
	if s.Rows[1].Participants != "はてな、オシオン" || s.Rows[1].Section != "1次会" {
		t.Fatalf("列の対応がずれている: %+v", s.Rows[1])
	}
}

func TestReviewDecisionPersistsAndReloads(t *testing.T) {
	s, dec := newTestReviewStore(t)
	if err := s.Decide("aaa", Decision{Verdict: "承認", Section: "2次会", Participants: "はてな, オシオン，はてな、 "}); err != nil {
		t.Fatal(err)
	}
	s2, err := NewReviewStore(filepath.Join(filepath.Dir(dec), "review.csv"), dec)
	if err != nil {
		t.Fatal(err)
	}
	d := s2.snapshot()["aaa"]
	if d.Verdict != "承認" || d.Section != "2次会" || d.Participants != "はてな、オシオン" {
		t.Fatalf("再読み込み後の判定 = %+v", d)
	}
	// 取り消し
	if err := s2.Decide("aaa", Decision{}); err != nil {
		t.Fatal(err)
	}
	if _, ok := s2.snapshot()["aaa"]; ok {
		t.Fatal("取り消しが反映されていない")
	}
}

func TestReviewRejectsBadInput(t *testing.T) {
	s, _ := newTestReviewStore(t)
	if err := s.Decide("zzz", Decision{Verdict: "承認"}); err == nil {
		t.Fatal("候補に無い動画を受け付けた")
	}
	if err := s.Decide("aaa", Decision{Verdict: "たぶん"}); err == nil {
		t.Fatal("不正な判定を受け付けた")
	}
	if len(s.snapshot()) != 0 {
		t.Fatal("不正な入力で判定が残った")
	}
}

func TestReviewExportKeepsColumnsAndAddsResult(t *testing.T) {
	s, _ := newTestReviewStore(t)
	s.Decide("bbb", Decision{Verdict: "却下", Section: "時間帯外", Participants: "ポン酢野郎"})
	var buf bytes.Buffer
	if err := s.WriteExport(&buf); err != nil {
		t.Fatal(err)
	}
	if !strings.HasPrefix(buf.String(), "\xef\xbb\xbf") {
		t.Fatal("BOMが無い（スプシで文字化けする）")
	}
	recs, err := csv.NewReader(strings.NewReader(strings.TrimPrefix(buf.String(), "\xef\xbb\xbf"))).ReadAll()
	if err != nil {
		t.Fatal(err)
	}
	h := recs[0]
	if h[0] != "推定配信日" || h[len(h)-4] != "判定結果" {
		t.Fatalf("見出し = %v", h)
	}
	if recs[1][7] != "https://www.youtube.com/watch?v=bbb" || recs[1][len(h)-4] != "却下" {
		t.Fatalf("1行目 = %v", recs[1])
	}
	if recs[2][len(h)-4] != "" {
		t.Fatalf("未判定の行に結果が入っている: %v", recs[2])
	}
}

func TestReviewHTTP(t *testing.T) {
	s, _ := newTestReviewStore(t)
	srv := httptest.NewServer(s.Handler())
	defer srv.Close()

	res, err := http.Get(srv.URL + "/list")
	if err != nil {
		t.Fatal(err)
	}
	var page bytes.Buffer
	page.ReadFrom(res.Body)
	res.Body.Close()
	if res.StatusCode != 200 || !strings.Contains(page.String(), "アモアス #アルジャン") {
		t.Fatalf("画面が出ない: %d", res.StatusCode)
	}
	if strings.Contains(page.String(), "<script>歌枠") {
		t.Fatal("タイトルがエスケープされていない")
	}

	post := func(origin string) int {
		req, _ := http.NewRequest("POST", srv.URL+"/decide", strings.NewReader(`{"id":"aaa","verdict":"承認","section":"1次会","participants":"はてな"}`))
		req.Header.Set("Content-Type", "application/json")
		if origin != "" {
			req.Header.Set("Origin", origin)
		}
		r, err := http.DefaultClient.Do(req)
		if err != nil {
			t.Fatal(err)
		}
		r.Body.Close()
		return r.StatusCode
	}
	if code := post("https://evil.example"); code != http.StatusForbidden {
		t.Fatalf("別サイトからの送信 = %d", code)
	}
	if len(s.snapshot()) != 0 {
		t.Fatal("別サイトからの送信で判定が保存された")
	}
	if code := post(srv.URL); code != 200 {
		t.Fatalf("同じサイトからの送信 = %d", code)
	}
	if s.snapshot()["aaa"].Verdict != "承認" {
		t.Fatal("判定が保存されていない")
	}
}

func writeConfirmedCSVs(t *testing.T) string {
	t.Helper()
	dir := t.TempDir()
	files := map[string]string{
		"開催日.csv": "\xef\xbb\xbf日付,公式配信のタイトル,公式配信のURL,公式編集動画のタイトル,公式編集動画のURL,状態\n2026-01-01,,,,,確認中\n2025-12-31,,,,,未着手\n",
		"区切り.csv": "\xef\xbb\xbf区切りID,日付,種類,ゲームID,ゲーム名（確認用）,大会名\n2026-01-01-1次会,2026-01-01,1次会,72,Among Us,\n",
		"参加.csv":  "\xef\xbb\xbf区切りID,メンバーID,名前（確認用）,参加状態,本人の動画URL,メモ\n2026-01-01-1次会,10,オシオン,参加・URLあり,https://www.youtube.com/watch?v=ooo,\n",
	}
	for name, body := range files {
		if err := os.WriteFile(filepath.Join(dir, name), []byte(body), 0o644); err != nil {
			t.Fatal(err)
		}
	}
	return dir
}

func TestDayPageShowsConfirmedCandidatesAndPending(t *testing.T) {
	s, _ := newTestReviewStore(t)
	c, err := LoadConfirmed(writeConfirmedCSVs(t))
	if err != nil {
		t.Fatal(err)
	}
	s.Confirmed = c

	table := s.dayTable("2026-01-01")
	var primary *dayKind
	for i := range table {
		if table[i].Kind == "1次会" {
			primary = &table[i]
		}
	}
	if primary == nil || primary.Section.GameName != "Among Us" || len(primary.Parts) != 1 || len(primary.Cards) != 1 || primary.Undecided != 1 {
		t.Fatalf("1次会 = %+v", primary)
	}

	// 承認すると、本人はURL付きで保存待ちに出る。確定済みのオシオンは重ねて出さない。
	if err := s.Decide("aaa", Decision{Verdict: "承認", Section: "1次会", Participants: "はてな、オシオン"}); err != nil {
		t.Fatal(err)
	}
	for _, k := range s.dayTable("2026-01-01") {
		if k.Kind != "1次会" {
			continue
		}
		if len(k.Pending) != 1 || k.Pending[0].Name != "はてな" || k.Pending[0].URL == "" || k.Undecided != 0 {
			t.Fatalf("承認後の1次会 = %+v", k)
		}
	}

	// 枠を変えて承認すると、変えた先の枠に移る
	s.Decide("aaa", Decision{Verdict: "承認", Section: "2次会", Participants: "はてな"})
	for _, k := range s.dayTable("2026-01-01") {
		if (k.Kind == "1次会" && len(k.Cards) != 0) || (k.Kind == "2次会" && len(k.Cards) != 1) {
			t.Fatalf("枠の移動が反映されていない: %s %d", k.Kind, len(k.Cards))
		}
	}

	// 時間帯外の候補は、表に「時間帯外」の行を足して出す
	found := false
	for _, k := range s.dayTable("2026-01-02") {
		if k.Kind == "時間帯外" && len(k.Cards) == 1 {
			found = true
		}
	}
	if !found {
		t.Fatal("時間帯外の候補が表に出ない")
	}

	srv := httptest.NewServer(s.Handler())
	defer srv.Close()
	for path, want := range map[string]string{
		"/":               "2025-12-31",
		"/day/2026-01-01": "オシオン",
		"/day/2026-01-02": "候補 1件",
	} {
		res, err := http.Get(srv.URL + path)
		if err != nil {
			t.Fatal(err)
		}
		var b bytes.Buffer
		b.ReadFrom(res.Body)
		res.Body.Close()
		if res.StatusCode != 200 || !strings.Contains(b.String(), want) {
			t.Fatalf("%s: %d に %q が無い", path, res.StatusCode, want)
		}
	}
	if res, _ := http.Get(srv.URL + "/day/../etc"); res.StatusCode == 200 {
		t.Fatal("不正な日付で200が返った")
	}
}
