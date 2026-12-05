package main

import (
	"encoding/csv"
	"fmt"
	"io"
	"regexp"
	"sort"
	"strconv"
	"strings"
	"time"
)

var jst = time.FixedZone("JST", 9*60*60)

// eventDate は開始時刻（JST）から「どの日のアルジャンか」を推定する。
// 1日のイベントは当日の朝8時〜翌朝8時（SectionTimeWindowsの4次会の終わりが翌8:00）とみなし、
// 8時より前に始まったものだけを前日の深夜帯として扱う。
// 昼に始まる配信（0次会の前倒し・昼開催の特別回など）は当日扱いにする。
// 以前は16時区切りにしていたが、2026-02-21 14:12開始の0次会が前日扱いになっていた。
func eventDate(start time.Time) string {
	t := start.In(jst)
	if t.Hour() < 8 {
		t = t.AddDate(0, 0, -1)
	}
	return t.Format("2006-01-02")
}

var durationRe = regexp.MustCompile(`^P(?:(\d+)D)?T?(?:(\d+)H)?(?:(\d+)M)?(?:(\d+)S)?$`)

// formatDuration はISO 8601の長さ（PT3H2M10S）を「3:02:10」に変換する。
func formatDuration(iso string) string {
	m := durationRe.FindStringSubmatch(iso)
	if m == nil || iso == "P0D" {
		return ""
	}
	n := func(s string) int { v, _ := strconv.Atoi(s); return v }
	h := n(m[1])*24 + n(m[2])
	return fmt.Sprintf("%d:%02d:%02d", h, n(m[3]), n(m[4]))
}

type candidate struct {
	EventDate string
	Start     time.Time
	Member    string
	MatchedIn string
	Kind      string
	Duration  string
	Title     string
	URL       string
}

// WriteCandidates は保存済みの生データから候補を絞り込んでCSVに書く。APIは一切呼ばない。
func WriteCandidates(w io.Writer, archives []*Archive, keyword, from, to string) (int, error) {
	var list []candidate
	for _, a := range archives {
		for _, v := range a.Videos {
			if v.Unavailable {
				continue
			}
			matched := ""
			switch {
			case strings.Contains(v.Title, keyword):
				matched = "タイトル"
			case strings.Contains(v.Description, keyword):
				matched = "概要欄"
			default:
				continue
			}

			startRaw, kind := v.ActualStart, "配信"
			if startRaw == "" {
				startRaw, kind = v.PublishedAt, "動画"
			}
			start, err := time.Parse(time.RFC3339, startRaw)
			if err != nil {
				continue
			}
			date := eventDate(start)
			if (from != "" && date < from) || (to != "" && date > to) {
				continue
			}
			list = append(list, candidate{
				EventDate: date,
				Start:     start,
				Member:    a.MemberName,
				MatchedIn: matched,
				Kind:      kind,
				Duration:  formatDuration(v.Duration),
				Title:     v.Title,
				URL:       "https://www.youtube.com/watch?v=" + v.ID,
			})
		}
	}

	sort.Slice(list, func(i, j int) bool {
		if list[i].EventDate != list[j].EventDate {
			return list[i].EventDate < list[j].EventDate
		}
		if !list[i].Start.Equal(list[j].Start) {
			return list[i].Start.Before(list[j].Start)
		}
		return list[i].Member < list[j].Member
	})

	// BOM付きにしておくとExcelでも文字化けしない（スプレッドシートはどちらでも読める）。
	if _, err := io.WriteString(w, "\xef\xbb\xbf"); err != nil {
		return 0, err
	}
	cw := csv.NewWriter(w)
	_ = cw.Write([]string{"推定配信日", "開始(JST)", "メンバー", "一致箇所", "種別", "長さ", "タイトル", "URL", "判定", "配信枠"})
	for _, c := range list {
		_ = cw.Write([]string{
			c.EventDate, c.Start.In(jst).Format("2006-01-02 15:04"), c.Member, c.MatchedIn,
			c.Kind, c.Duration, c.Title, c.URL, "", "",
		})
	}
	cw.Flush()
	return len(list), cw.Error()
}
