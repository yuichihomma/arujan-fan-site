package main

// JSONからページを作る（設計書13.3）。
//   /                        トップ
//   /archives/2026-12/       月ごとの一覧
//   /archives/2026-12-03/    開催日
//   /members/                メンバー一覧
//   /members/{id}/           メンバーごと

import (
	"bytes"
	"embed"
	"fmt"
	"html/template"
	"io/fs"
	"net/url"
	"os"
	"path"
	"path/filepath"
	"regexp"
	"sort"
	"strings"
	"time"
)

//go:embed templates/*.html templates/style.css static
var assets embed.FS

// LatestDays はトップに出す、最近の開催日の数。
const LatestDays = 10

// Site はページを作るために、JSONを引きやすい形に並べ直したもの。
type Site struct {
	Data       *Data
	members    map[int]*Member
	days       []*Day // 古い順
	dayIndex   map[string]int
	appearance map[int][]Appearance // メンバーID → 参加（新しい順）
}

// Appearance はメンバーごとのページに出す、1回の参加。
type Appearance struct {
	Day     *Day
	Section *Section
	Part    Participant
}

func NewSite(d *Data) *Site {
	s := &Site{
		Data:       d,
		members:    map[int]*Member{},
		dayIndex:   map[string]int{},
		appearance: map[int][]Appearance{},
	}
	for i := range d.Members {
		s.members[d.Members[i].ID] = &d.Members[i]
	}
	for mi := range d.Months {
		for di := range d.Months[mi].Days {
			day := &d.Months[mi].Days[di]
			s.dayIndex[day.Date] = len(s.days)
			s.days = append(s.days, day)
		}
	}
	for i := len(s.days) - 1; i >= 0; i-- {
		day := s.days[i]
		for si := range day.Sections {
			sec := &day.Sections[si]
			for _, p := range sec.Members {
				s.appearance[p.ID] = append(s.appearance[p.ID], Appearance{Day: day, Section: sec, Part: p})
			}
		}
	}
	return s
}

// ---- テンプレートから使う関数 ----

var weekdays = [...]string{"日", "月", "火", "水", "木", "金", "土"}

func dateLabel(date string) string {
	t, err := time.Parse("2006-01-02", date)
	if err != nil {
		return date
	}
	return fmt.Sprintf("%d年%d月%d日（%s）", t.Year(), t.Month(), t.Day(), weekdays[t.Weekday()])
}

func monthLabel(month string) string {
	t, err := time.Parse("2006-01", month)
	if err != nil {
		return month
	}
	return fmt.Sprintf("%d年%d月", t.Year(), t.Month())
}

var youtubeIDPattern = regexp.MustCompile(`^[A-Za-z0-9_-]{11}$`)

// youtubeID は YouTube の動画URLから動画IDを取り出す。YouTube 以外なら空。
func youtubeID(raw string) string {
	u, err := url.Parse(raw)
	if err != nil {
		return ""
	}
	host := strings.TrimPrefix(u.Hostname(), "www.")
	host = strings.TrimPrefix(host, "m.")
	var id string
	switch host {
	case "youtu.be":
		id = strings.TrimPrefix(u.Path, "/")
	case "youtube.com":
		if v := u.Query().Get("v"); v != "" {
			id = v
		} else {
			for _, prefix := range []string{"/live/", "/shorts/", "/embed/"} {
				if strings.HasPrefix(u.Path, prefix) {
					id = strings.TrimPrefix(u.Path, prefix)
				}
			}
		}
	}
	if !youtubeIDPattern.MatchString(id) {
		return ""
	}
	return id
}

func thumbnail(raw string) string {
	if id := youtubeID(raw); id != "" {
		return "https://i.ytimg.com/vi/" + id + "/mqdefault.jpg"
	}
	return ""
}

func deref(s *string) string {
	if s == nil {
		return ""
	}
	return *s
}

func (s *Site) funcs() template.FuncMap {
	return template.FuncMap{
		"dateLabel":  dateLabel,
		"monthLabel": monthLabel,
		"thumbnail":  thumbnail,
		"deref":      deref,
		"member": func(id int) *Member {
			if m, ok := s.members[id]; ok {
				return m
			}
			return &Member{ID: id, Name: fmt.Sprintf("（不明なメンバー %d）", id)}
		},
		"dayURL":    func(date string) string { return "/archives/" + date + "/" },
		"monthURL":  func(month string) string { return "/archives/" + month + "/" },
		"memberURL": func(id int) string { return fmt.Sprintf("/members/%d/", id) },
	}
}

// ---- ページ ----

type page struct {
	Title       string
	Body        any
	LatestMonth string // メニューの「最新の月のアーカイブ」
}

type yearMonths struct {
	Year   string
	Months []Month
}

type topPage struct {
	Latest []*Day
	Years  []yearMonths
}

type monthPage struct {
	Month      Month
	Days       []Day // 新しい順
	Prev, Next string
}

type dayPage struct {
	Day        *Day
	Prev, Next string
}

type memberRow struct {
	Member *Member
	Count  int
}

type memberPage struct {
	Member      *Member
	Appearances []Appearance
}

// Build は out に全ページと style.css を書く。out の中身は作り直す。
func (s *Site) Build(out string) (int, error) {
	if err := os.RemoveAll(out); err != nil {
		return 0, err
	}
	base, err := template.New("").Funcs(s.funcs()).ParseFS(assets, "templates/layout.html")
	if err != nil {
		return 0, err
	}
	count := 0
	render := func(name, rel string, p page) error {
		t, err := base.Clone()
		if err != nil {
			return err
		}
		if _, err := t.ParseFS(assets, "templates/"+name); err != nil {
			return err
		}
		p.LatestMonth = s.Data.Months[len(s.Data.Months)-1].Month
		var buf bytes.Buffer
		if err := t.ExecuteTemplate(&buf, "layout", p); err != nil {
			return fmt.Errorf("%s: %w", rel, err)
		}
		count++
		return writeFile(filepath.Join(out, rel, "index.html"), buf.Bytes())
	}

	// トップ
	top := topPage{}
	for i := len(s.days) - 1; i >= 0 && len(top.Latest) < LatestDays; i-- {
		if d := s.days[i]; !d.NoStream && len(d.Sections) > 0 {
			top.Latest = append(top.Latest, d)
		}
	}
	for i := len(s.Data.Months) - 1; i >= 0; i-- {
		m := s.Data.Months[i]
		y := m.Month[:4]
		if len(top.Years) == 0 || top.Years[len(top.Years)-1].Year != y {
			top.Years = append(top.Years, yearMonths{Year: y})
		}
		top.Years[len(top.Years)-1].Months = append(top.Years[len(top.Years)-1].Months, m)
	}
	if err := render("top.html", "", page{Title: "", Body: top}); err != nil {
		return count, err
	}

	// 月ごと
	for i, m := range s.Data.Months {
		p := monthPage{Month: m}
		for j := len(m.Days) - 1; j >= 0; j-- {
			p.Days = append(p.Days, m.Days[j])
		}
		if i > 0 {
			p.Prev = s.Data.Months[i-1].Month
		}
		if i < len(s.Data.Months)-1 {
			p.Next = s.Data.Months[i+1].Month
		}
		if err := render("month.html", path.Join("archives", m.Month), page{Title: monthLabel(m.Month), Body: p}); err != nil {
			return count, err
		}
	}

	// 開催日
	for i, d := range s.days {
		p := dayPage{Day: d}
		if i > 0 {
			p.Prev = s.days[i-1].Date
		}
		if i < len(s.days)-1 {
			p.Next = s.days[i+1].Date
		}
		if err := render("day.html", path.Join("archives", d.Date), page{Title: dateLabel(d.Date), Body: p}); err != nil {
			return count, err
		}
	}

	// メンバー一覧（参加の多い順、同じなら名前順）
	rows := make([]memberRow, 0, len(s.Data.Members))
	for i := range s.Data.Members {
		m := &s.Data.Members[i]
		rows = append(rows, memberRow{Member: m, Count: len(s.appearance[m.ID])})
	}
	sort.SliceStable(rows, func(i, j int) bool {
		if rows[i].Count != rows[j].Count {
			return rows[i].Count > rows[j].Count
		}
		return rows[i].Member.Name < rows[j].Member.Name
	})
	if err := render("members.html", "members", page{Title: "メンバー", Body: rows}); err != nil {
		return count, err
	}

	// メンバーごと
	for i := range s.Data.Members {
		m := &s.Data.Members[i]
		p := memberPage{Member: m, Appearances: s.appearance[m.ID]}
		if err := render("member.html", path.Join("members", fmt.Sprint(m.ID)), page{Title: m.Name, Body: p}); err != nil {
			return count, err
		}
	}

	css, err := assets.ReadFile("templates/style.css")
	if err != nil {
		return count, err
	}
	if err := writeFile(filepath.Join(out, "style.css"), css); err != nil {
		return count, err
	}
	// 画像など（static/ の中身をそのまま out へ）
	return count, fs.WalkDir(assets, "static", func(p string, e fs.DirEntry, err error) error {
		if err != nil || e.IsDir() {
			return err
		}
		b, err := assets.ReadFile(p)
		if err != nil {
			return err
		}
		return writeFile(filepath.Join(out, strings.TrimPrefix(p, "static/")), b)
	})
}

func writeFile(p string, b []byte) error {
	if err := os.MkdirAll(filepath.Dir(p), 0o755); err != nil {
		return err
	}
	return os.WriteFile(p, b, 0o644)
}
