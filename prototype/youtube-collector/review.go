package main

import (
	"embed"
	"encoding/csv"
	"encoding/json"
	"errors"
	"fmt"
	"html/template"
	"io"
	"net/http"
	"net/url"
	"os"
	"sort"
	"strings"
	"sync"
	"time"
)

//go:embed review.html days.html day.html parts.html
var reviewFS embed.FS

// ReviewRow は判定案CSV（candidates-review.csv）の1行。
type ReviewRow struct {
	VideoID      string
	EventDate    string
	Start        string
	Member       string
	Duration     string
	Title        string
	URL          string
	Proposal     string // 判定案
	Flags        string // 要確認の理由
	Section      string // 推定配信枠
	Participants string // 推定参加者
	Reasons      string // 根拠
	DBMembers    string // 旧DBの同枠参加者
	raw          []string
}

// Decision は使用者が画面で下した判定。動画IDごとに1つ。
type Decision struct {
	Verdict      string `json:"verdict"` // 承認 / 却下 / 保留
	Section      string `json:"section"`
	Participants string `json:"participants"`
	UpdatedAt    string `json:"updated_at"`
}

var validVerdicts = map[string]bool{"承認": true, "却下": true, "保留": true}

var reviewSections = []string{"0次会", "1次会", "2次会", "3次会", "4次会", "特別回", "時間帯外"}

// ReviewStore は判定案と判定結果を持ち、結果をファイルに保存する。
type ReviewStore struct {
	header    []string
	Rows      []ReviewRow
	path      string
	mu        sync.Mutex
	decisions map[string]Decision
	now       func() time.Time
	Confirmed *Confirmed // 確定データ（読むだけ）
}

func LoadReviewRows(r io.Reader) ([]string, []ReviewRow, error) {
	cr := csv.NewReader(r)
	header, err := cr.Read()
	if err != nil {
		return nil, nil, fmt.Errorf("判定案CSVの見出しを読めません: %w", err)
	}
	if len(header) > 0 {
		header[0] = strings.TrimPrefix(header[0], "\xef\xbb\xbf")
	}
	col := map[string]int{}
	for i, h := range header {
		col[h] = i
	}
	for _, need := range []string{"推定配信日", "開始(JST)", "メンバー", "URL", "判定案", "推定配信枠", "推定参加者"} {
		if _, ok := col[need]; !ok {
			return nil, nil, fmt.Errorf("判定案CSVに「%s」列がありません", need)
		}
	}
	get := func(rec []string, name string) string {
		i, ok := col[name]
		if !ok || i >= len(rec) {
			return ""
		}
		return rec[i]
	}
	var rows []ReviewRow
	for {
		rec, err := cr.Read()
		if errors.Is(err, io.EOF) {
			break
		}
		if err != nil {
			return nil, nil, err
		}
		u := get(rec, "URL")
		id := videoIDFromURL(u)
		if id == "" {
			continue
		}
		rows = append(rows, ReviewRow{
			VideoID: id, EventDate: get(rec, "推定配信日"), Start: get(rec, "開始(JST)"),
			Member: get(rec, "メンバー"), Duration: get(rec, "長さ"), Title: get(rec, "タイトル"), URL: u,
			Proposal: get(rec, "判定案"), Flags: get(rec, "要確認の理由"), Section: get(rec, "推定配信枠"),
			Participants: get(rec, "推定参加者"), Reasons: get(rec, "根拠"), DBMembers: get(rec, "旧DBの同枠参加者"),
			raw: rec,
		})
	}
	sort.SliceStable(rows, func(i, j int) bool {
		if rows[i].EventDate != rows[j].EventDate {
			return rows[i].EventDate > rows[j].EventDate // 新しい日から
		}
		return rows[i].Start < rows[j].Start
	})
	return header, rows, nil
}

func videoIDFromURL(s string) string {
	u, err := url.Parse(s)
	if err != nil {
		return ""
	}
	return u.Query().Get("v")
}

func NewReviewStore(csvPath, decisionsPath string) (*ReviewStore, error) {
	f, err := os.Open(csvPath)
	if err != nil {
		return nil, err
	}
	defer f.Close()
	header, rows, err := LoadReviewRows(f)
	if err != nil {
		return nil, err
	}
	s := &ReviewStore{header: header, Rows: rows, path: decisionsPath, decisions: map[string]Decision{}, now: time.Now, Confirmed: emptyConfirmed()}
	b, err := os.ReadFile(decisionsPath)
	switch {
	case errors.Is(err, os.ErrNotExist):
	case err != nil:
		return nil, err
	default:
		if err := json.Unmarshal(b, &s.decisions); err != nil {
			return nil, fmt.Errorf("%s の形式が不正です: %w", decisionsPath, err)
		}
	}
	return s, nil
}

func (s *ReviewStore) has(id string) bool {
	for _, r := range s.Rows {
		if r.VideoID == id {
			return true
		}
	}
	return false
}

// Decide は判定を保存する。保存に失敗したら、メモリ上の判定も元に戻す。
func (s *ReviewStore) Decide(id string, d Decision) error {
	if !s.has(id) {
		return fmt.Errorf("候補に無い動画です: %s", id)
	}
	if d.Verdict == "" {
		// 判定の取り消し
		s.mu.Lock()
		defer s.mu.Unlock()
		old, had := s.decisions[id]
		delete(s.decisions, id)
		if err := s.saveLocked(); err != nil {
			if had {
				s.decisions[id] = old
			}
			return err
		}
		return nil
	}
	if !validVerdicts[d.Verdict] {
		return fmt.Errorf("判定は 承認・却下・保留 のどれかです: %q", d.Verdict)
	}
	d.Section = strings.TrimSpace(d.Section)
	d.Participants = normalizeNames(d.Participants)
	d.UpdatedAt = s.now().In(jst).Format(time.RFC3339)
	s.mu.Lock()
	defer s.mu.Unlock()
	old, had := s.decisions[id]
	s.decisions[id] = d
	if err := s.saveLocked(); err != nil {
		if had {
			s.decisions[id] = old
		} else {
			delete(s.decisions, id)
		}
		return err
	}
	return nil
}

// normalizeNames は「、」「,」「，」区切りの名前を「、」区切りにそろえ、空と重複を除く。
func normalizeNames(s string) string {
	s = strings.NewReplacer(",", "、", "，", "、", "\n", "、").Replace(s)
	seen := map[string]bool{}
	var out []string
	for _, n := range strings.Split(s, "、") {
		n = strings.TrimSpace(n)
		if n == "" || seen[n] {
			continue
		}
		seen[n] = true
		out = append(out, n)
	}
	return strings.Join(out, "、")
}

func (s *ReviewStore) saveLocked() error {
	b, err := json.MarshalIndent(s.decisions, "", "  ")
	if err != nil {
		return err
	}
	tmp := s.path + ".tmp"
	if err := os.WriteFile(tmp, b, 0o644); err != nil {
		return err
	}
	return os.Rename(tmp, s.path)
}

func (s *ReviewStore) snapshot() map[string]Decision {
	s.mu.Lock()
	defer s.mu.Unlock()
	out := make(map[string]Decision, len(s.decisions))
	for k, v := range s.decisions {
		out[k] = v
	}
	return out
}

// WriteExport は判定案CSVの全列に、判定結果の列を足して書き出す（スプシ取り込み用）。
func (s *ReviewStore) WriteExport(w io.Writer) error {
	if _, err := io.WriteString(w, "\xef\xbb\xbf"); err != nil {
		return err
	}
	ds := s.snapshot()
	cw := csv.NewWriter(w)
	header := append(append([]string{}, s.header...), "判定結果", "確定配信枠", "確定参加者", "判定日時")
	if err := cw.Write(header); err != nil {
		return err
	}
	for _, r := range s.Rows {
		d := ds[r.VideoID]
		rec := make([]string, len(s.header))
		copy(rec, r.raw)
		rec = append(rec, d.Verdict, d.Section, d.Participants, d.UpdatedAt)
		if err := cw.Write(rec); err != nil {
			return err
		}
	}
	cw.Flush()
	return cw.Error()
}

type reviewGroup struct {
	Date, Section, DBMembers string
	Rows                     []reviewRowView
}

type reviewRowView struct {
	ReviewRow
	Decision Decision
	Decided  bool
}

// effectiveSection は、判定済みなら人が選んだ枠、まだなら推定の枠。
func (v reviewRowView) effectiveSection() string {
	if v.Decided && v.Decision.Section != "" {
		return v.Decision.Section
	}
	return v.Section
}

type dayKind struct {
	Index     int
	Kind      string
	Section   ConfirmedSection
	Parts     []ConfirmedPart
	Pending   []ConfirmedPart // 承認済み・確定データに未保存
	Cards     []reviewRowView
	Undecided int
}

type daySummary struct {
	Date, State                                      string
	Sections, Parts, Candidates, Undecided, Approved int
}

var dayKinds = []string{"0次会", "1次会", "2次会", "3次会", "4次会", "特別回"}

func (s *ReviewStore) views() []reviewRowView {
	ds := s.snapshot()
	out := make([]reviewRowView, len(s.Rows))
	for i, r := range s.Rows {
		d, ok := ds[r.VideoID]
		out[i] = reviewRowView{ReviewRow: r, Decision: d, Decided: ok}
	}
	return out
}

func (s *ReviewStore) daySummaries() []daySummary {
	m := map[string]*daySummary{}
	get := func(date string) *daySummary {
		if m[date] == nil {
			m[date] = &daySummary{Date: date}
		}
		return m[date]
	}
	for date, d := range s.Confirmed.Days {
		get(date).State = d.State
	}
	for date, secs := range s.Confirmed.Sections {
		x := get(date)
		x.Sections = len(secs)
		for _, sec := range secs {
			x.Parts += len(s.Confirmed.Parts[sec.ID])
		}
	}
	for _, v := range s.views() {
		x := get(v.EventDate)
		x.Candidates++
		if !v.Decided {
			x.Undecided++
		} else if v.Decision.Verdict == "承認" {
			x.Approved++
		}
	}
	out := make([]daySummary, 0, len(m))
	for _, x := range m {
		out = append(out, *x)
	}
	sort.Slice(out, func(i, j int) bool { return out[i].Date > out[j].Date })
	return out
}

// dayKinds は1日分の表。確定データ・保存待ちの承認・候補を区切りごとにまとめる。
func (s *ReviewStore) dayTable(date string) []dayKind {
	kinds := append([]string{}, dayKinds...)
	byKind := map[string]*dayKind{}
	var cards []reviewRowView
	for _, v := range s.views() {
		if v.EventDate == date {
			cards = append(cards, v)
			k := v.effectiveSection()
			if !slicesContains(kinds, k) {
				kinds = append(kinds, k) // 時間帯外など
			}
		}
	}
	out := make([]dayKind, len(kinds))
	for i, k := range kinds {
		out[i] = dayKind{Index: i, Kind: k}
		byKind[k] = &out[i]
	}
	for _, sec := range s.Confirmed.Sections[date] {
		if dk := byKind[sec.Kind]; dk != nil {
			dk.Section = sec
			dk.Parts = s.Confirmed.Parts[sec.ID]
		}
	}
	for _, v := range cards {
		dk := byKind[v.effectiveSection()]
		dk.Cards = append(dk.Cards, v)
		if !v.Decided {
			dk.Undecided++
			continue
		}
		if v.Decision.Verdict != "承認" {
			continue
		}
		// 本人は動画URL付き、ほかの参加者は名前だけ（確定済み・保存待ちに既にいれば足さない）
		for _, name := range strings.Split(v.Decision.Participants, "、") {
			if name == "" {
				continue
			}
			p := ConfirmedPart{Name: name, State: "保存待ち・参加・URL未登録"}
			if name == v.Member {
				p = ConfirmedPart{Name: name, State: "保存待ち・参加・URLあり", URL: v.URL}
			}
			dk.addPending(p)
		}
	}
	return out
}

func (dk *dayKind) addPending(p ConfirmedPart) {
	for _, c := range dk.Parts {
		if c.Name == p.Name && (c.URL != "" || p.URL == "") {
			return
		}
	}
	for i, c := range dk.Pending {
		if c.Name == p.Name {
			if c.URL == "" && p.URL != "" {
				dk.Pending[i] = p
			}
			return
		}
	}
	dk.Pending = append(dk.Pending, p)
}

func slicesContains(xs []string, x string) bool {
	for _, y := range xs {
		if y == x {
			return true
		}
	}
	return false
}

// neighborDates は一覧に出る日付の中で、date の前後の日付を返す。
func neighborDates(sums []daySummary, date string) (prev, next string) {
	for i, x := range sums { // 新しい順
		if x.Date == date {
			if i+1 < len(sums) {
				prev = sums[i+1].Date
			}
			if i > 0 {
				next = sums[i-1].Date
			}
		}
	}
	return
}

// Handler は判定画面のHTTPハンドラ。
func (s *ReviewStore) Handler() http.Handler {
	tmpl := template.Must(template.New("").Funcs(template.FuncMap{
		"sections": func() []string { return reviewSections },
	}).ParseFS(reviewFS, "parts.html", "review.html", "days.html", "day.html"))
	render := func(w http.ResponseWriter, name string, data any) {
		w.Header().Set("Content-Type", "text/html; charset=utf-8")
		if err := tmpl.ExecuteTemplate(w, name, data); err != nil {
			fmt.Fprintln(os.Stderr, "画面の描画に失敗:", err)
		}
	}
	mux := http.NewServeMux()
	mux.HandleFunc("GET /{$}", func(w http.ResponseWriter, r *http.Request) {
		render(w, "days.html", map[string]any{
			"Days": s.daySummaries(), "Total": len(s.Rows), "Decided": len(s.snapshot()), "Source": s.Confirmed.Source,
		})
	})
	mux.HandleFunc("GET /day/{date}", func(w http.ResponseWriter, r *http.Request) {
		date := r.PathValue("date")
		if _, err := time.Parse("2006-01-02", date); err != nil {
			http.NotFound(w, r)
			return
		}
		prev, next := neighborDates(s.daySummaries(), date)
		render(w, "day.html", map[string]any{
			"Date": date, "Day": s.Confirmed.Days[date], "Kinds": s.dayTable(date), "Prev": prev, "Next": next,
		})
	})
	mux.HandleFunc("GET /list", func(w http.ResponseWriter, r *http.Request) {
		var groups []*reviewGroup
		idx := map[string]*reviewGroup{}
		decided := 0
		for _, v := range s.views() {
			key := v.EventDate + "|" + v.Section
			g := idx[key]
			if g == nil {
				g = &reviewGroup{Date: v.EventDate, Section: v.Section, DBMembers: v.DBMembers}
				idx[key] = g
				groups = append(groups, g)
			}
			g.Rows = append(g.Rows, v)
			if v.Decided {
				decided++
			}
		}
		render(w, "review.html", map[string]any{"Groups": groups, "Total": len(s.Rows), "Decided": decided})
	})
	mux.HandleFunc("POST /decide", func(w http.ResponseWriter, r *http.Request) {
		if !sameOrigin(r) {
			http.Error(w, "別のサイトからの送信は受け付けません", http.StatusForbidden)
			return
		}
		var req struct {
			ID string `json:"id"`
			Decision
		}
		if err := json.NewDecoder(http.MaxBytesReader(w, r.Body, 1<<16)).Decode(&req); err != nil {
			http.Error(w, "送信内容が不正です", http.StatusBadRequest)
			return
		}
		if err := s.Decide(req.ID, req.Decision); err != nil {
			http.Error(w, err.Error(), http.StatusBadRequest)
			return
		}
		w.Header().Set("Content-Type", "application/json")
		json.NewEncoder(w).Encode(map[string]int{"decided": len(s.snapshot())})
	})
	mux.HandleFunc("GET /export.csv", func(w http.ResponseWriter, r *http.Request) {
		w.Header().Set("Content-Type", "text/csv; charset=utf-8")
		w.Header().Set("Content-Disposition", `attachment; filename="review-result.csv"`)
		if err := s.WriteExport(w); err != nil {
			fmt.Fprintln(os.Stderr, "書き出しに失敗:", err)
		}
	})
	return mux
}

// sameOrigin は、他のサイトのページからlocalhostへ送られた書き込みを弾く。
func sameOrigin(r *http.Request) bool {
	o := r.Header.Get("Origin")
	if o == "" {
		return r.Header.Get("Sec-Fetch-Site") != "cross-site"
	}
	u, err := url.Parse(o)
	return err == nil && u.Host == r.Host
}
