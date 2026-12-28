package main

import (
	"os"
	"path/filepath"
	"strings"
	"testing"
)

const membersJSON = `[
  {"id": 1, "name": "りょもう", "avatar": "https://yt3.ggpht.com/a", "links": [{"label": "YouTube", "url": "https://www.youtube.com/@ryomo"}]},
  {"id": 2, "name": "<b>オシオン</b>", "avatar": null, "links": []},
  {"id": 3, "name": "ハッチャン", "avatar": null, "links": []}
]`

const novJSON = `{"month": "2026-11", "days": [
  {"date": "2026-11-30", "no_stream": true, "official": null, "official_edited": null, "sections": []}
]}`

const decJSON = `{"month": "2026-12", "days": [
  {"date": "2026-12-01", "no_stream": false, "official": null, "official_edited": null, "sections": [
    {"type": "primary", "label": "1次会", "game": "Among Us", "tournament": null, "title": null, "members": [
      {"id": 1, "video_url": "https://youtu.be/aaaaaaaaaaa", "no_stream": false, "members_only": false, "url_expired": false}
    ]}
  ]},
  {"date": "2026-12-03", "no_stream": false,
   "official": {"title": "公式", "url": "https://www.youtube.com/watch?v=official0001"},
   "official_edited": null,
   "sections": [
    {"type": "primary", "label": "1次会", "game": null, "tournament": "大会", "title": null, "members": [
      {"id": 1, "video_url": "https://www.youtube.com/watch?v=e66CuW6weV8&t=10", "no_stream": false, "members_only": false, "url_expired": false},
      {"id": 2, "video_url": "https://www.youtube.com/watch?v=RkcjMKtsL1Q", "no_stream": false, "members_only": true, "url_expired": false},
      {"id": 3, "video_url": null, "no_stream": true, "members_only": false, "url_expired": false}
    ]}
  ]}
]}`

func buildTestSite(t *testing.T) string {
	t.Helper()
	data := t.TempDir()
	write := func(rel, body string) {
		p := filepath.Join(data, rel)
		if err := os.MkdirAll(filepath.Dir(p), 0o755); err != nil {
			t.Fatal(err)
		}
		if err := os.WriteFile(p, []byte(body), 0o644); err != nil {
			t.Fatal(err)
		}
	}
	write("members.json", membersJSON)
	write("archives/2026-11.json", novJSON)
	write("archives/2026-12.json", decJSON)

	d, err := LoadData(data)
	if err != nil {
		t.Fatal(err)
	}
	out := filepath.Join(t.TempDir(), "public")
	// 前回の生成物が残っていても消えること
	if err := os.MkdirAll(filepath.Join(out, "old"), 0o755); err != nil {
		t.Fatal(err)
	}
	n, err := NewSite(d).Build(out)
	if err != nil {
		t.Fatal(err)
	}
	// トップ1 + 月2 + 開催日3 + メンバー一覧1 + メンバー3
	if n != 10 {
		t.Fatalf("ページ数 = %d", n)
	}
	if _, err := os.Stat(filepath.Join(out, "old")); !os.IsNotExist(err) {
		t.Fatal("前回の生成物が残っている")
	}
	return out
}

func read(t *testing.T, out, rel string) string {
	t.Helper()
	b, err := os.ReadFile(filepath.Join(out, rel))
	if err != nil {
		t.Fatal(err)
	}
	return string(b)
}

func mustContain(t *testing.T, page, label string, wants ...string) {
	t.Helper()
	for _, w := range wants {
		if !strings.Contains(page, w) {
			t.Errorf("%s に %q が無い", label, w)
		}
	}
}

func TestBuildPages(t *testing.T) {
	out := buildTestSite(t)

	top := read(t, out, "index.html")
	mustContain(t, top, "トップ",
		`href="/archives/2026-12-03/"`, "2026年12月3日（木）", // 最近の配信は新しい順
		`href="/archives/2026-12/"`, "2026年12月", "2026年",
		"/style.css", "/images/main-visual.jpg",
		"アルジャンファンサイト", "非公式応援サイト アーカイブ検索", "このサイトについて",
		`href="/members/"`, "2026年12月のアーカイブ") // メニューの最新の月
	if strings.Contains(top, "2026-11-30/") {
		t.Error("配信なしの日が「最近の配信」に出ている")
	}

	month := read(t, out, "archives/2026-12/index.html")
	mustContain(t, month, "月ごと", "ゲーム未記入", "大会", "Among Us", `href="/archives/2026-11/"`)
	if strings.Index(month, "12月3日") > strings.Index(month, "12月1日") {
		t.Error("月ごとの一覧が新しい順になっていない")
	}

	day := read(t, out, "archives/2026-12-03/index.html")
	mustContain(t, day, "開催日",
		"https://i.ytimg.com/vi/e66CuW6weV8/mqdefault.jpg",
		`href="https://www.youtube.com/watch?v=official0001"`,
		"メンバー限定", "本人の配信なし",
		`href="/archives/2026-12-01/"`)
	if strings.Contains(day, "RkcjMKtsL1Q") {
		t.Error("メンバー限定の動画にリンクしている")
	}
	// 名前はエスケープされる
	if strings.Contains(day, "<b>オシオン</b>") || !strings.Contains(day, "&lt;b&gt;オシオン&lt;/b&gt;") {
		t.Error("名前がエスケープされていない")
	}

	mustContain(t, read(t, out, "archives/2026-11-30/index.html"), "配信なしの日", "配信がありませんでした")

	members := read(t, out, "members/index.html")
	// 参加の多い順（りょもう2回が先頭）
	if strings.Index(members, "りょもう") > strings.Index(members, "ハッチャン") {
		t.Error("メンバー一覧が参加の多い順になっていない")
	}
	mustContain(t, read(t, out, "members/1/index.html"), "メンバーごと",
		"参加した配信（2回）", "https://www.youtube.com/@ryomo", `href="/archives/2026-12-03/"`)

	for _, f := range []string{"style.css", "images/main-visual.jpg"} {
		if _, err := os.Stat(filepath.Join(out, f)); err != nil {
			t.Errorf("%s が無い", f)
		}
	}
}

func TestYoutubeID(t *testing.T) {
	cases := map[string]string{
		"https://www.youtube.com/watch?v=e66CuW6weV8":    "e66CuW6weV8",
		"https://youtube.com/watch?v=e66CuW6weV8&t=1":    "e66CuW6weV8",
		"https://m.youtube.com/watch?v=e66CuW6weV8":      "e66CuW6weV8",
		"https://youtu.be/e66CuW6weV8":                   "e66CuW6weV8",
		"https://www.youtube.com/live/e66CuW6weV8?si=x":  "e66CuW6weV8",
		"https://www.youtube.com/shorts/e66CuW6weV8":     "e66CuW6weV8",
		"https://www.twitch.tv/videos/123":               "",
		"https://www.youtube.com/watch?v=bad\"><script>": "",
		"javascript:alert(1)":                            "",
	}
	for in, want := range cases {
		if got := youtubeID(in); got != want {
			t.Errorf("youtubeID(%q) = %q, want %q", in, got, want)
		}
	}
}

func TestLoadDataNeedsArchives(t *testing.T) {
	dir := t.TempDir()
	os.WriteFile(filepath.Join(dir, "members.json"), []byte("[]"), 0o644)
	if _, err := LoadData(dir); err == nil {
		t.Fatal("月のJSONが無いのにエラーにならない")
	}
}

func TestShowSeriesDatesOncePerDay(t *testing.T) {
	relay := &Series{ID: 1, Name: "リレー", Dates: []string{"2025-01-04", "2025-01-05"}}
	oneDay := &Series{ID: 2, Name: "1日だけ", Dates: []string{"2025-01-04"}}
	other := &Series{ID: 3, Name: "別のまとめ", Dates: []string{"2025-01-04", "2025-02-01"}}
	day := Day{Sections: []Section{{}, {Series: relay}, {Series: relay}, {Series: oneDay}, {Series: other}}}
	for i, want := range []bool{false, true, false, false, true} {
		if got := day.ShowSeriesDates(i); got != want {
			t.Errorf("%d番目の区切り = %v, want %v", i, got, want)
		}
	}
}
