package main

import (
	"encoding/csv"
	"errors"
	"fmt"
	"io"
	"os"
	"path/filepath"
	"strings"
)

// 確定データ（設計書4.2のタブ）を読むだけの部分。
// スプシにつなぐまでは、移行CSV（prototype/migration/out/）を読む。画面からは書き換えない。

type ConfirmedDay struct {
	Date, OfficialTitle, OfficialURL, EditedTitle, EditedURL, State string
}

type ConfirmedSection struct {
	ID, Date, Kind, GameName, Tournament string
}

type ConfirmedPart struct {
	SectionID, MemberID, Name, State, URL, Memo string
}

type Confirmed struct {
	Days     map[string]ConfirmedDay
	Sections map[string][]ConfirmedSection // 日付ごと
	Parts    map[string][]ConfirmedPart    // 区切りIDごと
	Source   string                        // 読み込み元（画面に表示する）
}

func emptyConfirmed() *Confirmed {
	return &Confirmed{Days: map[string]ConfirmedDay{}, Sections: map[string][]ConfirmedSection{}, Parts: map[string][]ConfirmedPart{}}
}

// LoadConfirmed は dir の 開催日.csv・区切り.csv・参加.csv を読む。dir が空なら空の確定データを返す。
func LoadConfirmed(dir string) (*Confirmed, error) {
	c := emptyConfirmed()
	if dir == "" {
		return c, nil
	}
	c.Source = dir
	err := readCSVFile(filepath.Join(dir, "開催日.csv"), func(get func(string) string) {
		d := ConfirmedDay{Date: get("日付"), OfficialTitle: get("公式配信のタイトル"), OfficialURL: get("公式配信のURL"),
			EditedTitle: get("公式編集動画のタイトル"), EditedURL: get("公式編集動画のURL"), State: get("状態")}
		c.Days[d.Date] = d
	})
	if err != nil {
		return nil, err
	}
	err = readCSVFile(filepath.Join(dir, "区切り.csv"), func(get func(string) string) {
		s := ConfirmedSection{ID: get("区切りID"), Date: get("日付"), Kind: get("種類"), GameName: get("ゲーム名（確認用）"), Tournament: get("大会名")}
		c.Sections[s.Date] = append(c.Sections[s.Date], s)
	})
	if err != nil {
		return nil, err
	}
	err = readCSVFile(filepath.Join(dir, "参加.csv"), func(get func(string) string) {
		p := ConfirmedPart{SectionID: get("区切りID"), MemberID: get("メンバーID"), Name: get("名前（確認用）"),
			State: get("参加状態"), URL: get("本人の動画URL"), Memo: get("メモ")}
		c.Parts[p.SectionID] = append(c.Parts[p.SectionID], p)
	})
	if err != nil {
		return nil, err
	}
	return c, nil
}

func readCSVFile(path string, each func(get func(string) string)) error {
	f, err := os.Open(path)
	if errors.Is(err, os.ErrNotExist) {
		return fmt.Errorf("%s がありません（prototype/migration で dump.sh と convert.py を先に実行）", path)
	}
	if err != nil {
		return err
	}
	defer f.Close()
	r := csv.NewReader(f)
	header, err := r.Read()
	if err != nil {
		return fmt.Errorf("%s: %w", path, err)
	}
	col := map[string]int{}
	for i, h := range header {
		col[strings.TrimPrefix(h, "\xef\xbb\xbf")] = i
	}
	for {
		rec, err := r.Read()
		if errors.Is(err, io.EOF) {
			return nil
		}
		if err != nil {
			return fmt.Errorf("%s: %w", path, err)
		}
		each(func(name string) string {
			i, ok := col[name]
			if !ok || i >= len(rec) {
				return ""
			}
			return rec[i]
		})
	}
}
