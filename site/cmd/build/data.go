package main

// site:export（旧Laravel）が書き出すJSONの形（設計書13.5、docs/rules/08-site-export.md）。

import (
	"encoding/json"
	"fmt"
	"os"
	"path/filepath"
	"sort"
)

type Link struct {
	Label string `json:"label"`
	URL   string `json:"url"`
}

type Member struct {
	ID     int     `json:"id"`
	Name   string  `json:"name"`
	Avatar *string `json:"avatar"`
	Links  []Link  `json:"links"`
}

type Video struct {
	Title *string `json:"title"`
	URL   *string `json:"url"`
}

type Participant struct {
	ID          int     `json:"id"`
	VideoURL    *string `json:"video_url"`
	NoStream    bool    `json:"no_stream"`
	MembersOnly bool    `json:"members_only"`
	URLExpired  bool    `json:"url_expired"`
}

type Section struct {
	Type       string        `json:"type"`
	Label      string        `json:"label"`
	Game       *string       `json:"game"`
	Tournament *string       `json:"tournament"`
	Title      *string       `json:"title"`
	Series     *Series       `json:"series"`
	Members    []Participant `json:"members"`
}

// Series は日付をまたぐ特別回のまとめ（設計書11.11）。Dates は同じまとめの全部の日付（古い順）。
type Series struct {
	ID    int      `json:"id"`
	Name  string   `json:"name"`
	Dates []string `json:"dates"`
}

type Day struct {
	Date           string    `json:"date"`
	NoStream       bool      `json:"no_stream"`
	Official       *Video    `json:"official"`
	OfficialEdited *Video    `json:"official_edited"`
	Sections       []Section `json:"sections"`
}

type Month struct {
	Month string `json:"month"`
	Days  []Day  `json:"days"`
}

// Data は書き出されたJSON全部。Months は古い順。
type Data struct {
	Members []Member
	Months  []Month
}

func readJSON(path string, v any) error {
	b, err := os.ReadFile(path)
	if err != nil {
		return err
	}
	if err := json.Unmarshal(b, v); err != nil {
		return fmt.Errorf("%s: %w", path, err)
	}
	return nil
}

func LoadData(dir string) (*Data, error) {
	d := &Data{}
	if err := readJSON(filepath.Join(dir, "members.json"), &d.Members); err != nil {
		return nil, err
	}
	files, err := filepath.Glob(filepath.Join(dir, "archives", "*.json"))
	if err != nil {
		return nil, err
	}
	sort.Strings(files)
	for _, f := range files {
		var m Month
		if err := readJSON(f, &m); err != nil {
			return nil, err
		}
		d.Months = append(d.Months, m)
	}
	if len(d.Months) == 0 {
		return nil, fmt.Errorf("%s/archives に月のJSONが無い（php artisan site:export を先に実行する）", dir)
	}
	return d, nil
}
