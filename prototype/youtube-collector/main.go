// youtube-collector はメンバーのYouTubeチャンネルの全動画リストを、無料枠の範囲で取得・保存する試作。
//
//	go run . fetch      -channels channels.json -budget 3000
//	go run . candidates -keyword アルジャン -from 2026-01-01 -out candidates.csv
//	go run . review     -in candidates-review.csv
package main

import (
	"context"
	"encoding/json"
	"flag"
	"fmt"
	"net/http"
	"os"
	"os/signal"
	"time"
)

type channelEntry struct {
	Name       string   `json:"name"`
	ChannelIDs []string `json:"channel_ids"`
}

func main() {
	if len(os.Args) < 2 {
		usage()
		os.Exit(2)
	}
	var err error
	switch os.Args[1] {
	case "fetch":
		err = runFetch(os.Args[2:])
	case "candidates":
		err = runCandidates(os.Args[2:])
	case "review":
		err = runReview(os.Args[2:])
	default:
		usage()
		os.Exit(2)
	}
	if err != nil {
		fmt.Fprintln(os.Stderr, "エラー:", err)
		os.Exit(1)
	}
}

func usage() {
	fmt.Fprintln(os.Stderr, `使い方:
  fetch       全動画リストを取得して data/raw/ に保存する（YOUTUBE_API_KEY が必要）
  candidates  保存済みデータから候補を絞り込んでCSVに書き出す（APIは呼ばない）
  review      判定案CSVをブラウザで見て、承認・却下する画面を開く（localhostのみ）

詳しくは: go run . fetch -h / go run . candidates -h`)
}

func runFetch(args []string) error {
	fs := flag.NewFlagSet("fetch", flag.ExitOnError)
	channelsPath := fs.String("channels", "channels.json", "メンバーとチャンネルIDの一覧")
	dataDir := fs.String("data", "data", "保存先フォルダ")
	budget := fs.Int("budget", 3000, "今回使ってよいユニット数の上限（1日の無料枠は10,000）")
	only := fs.String("only", "", "このメンバー名だけ取得する（試し用）")
	since := fs.String("since", "", "この日付（例: 2022-12-01、日本時間）より前まで遡ったら止める。空なら最初の動画まで遡る")
	detailKeyword := fs.String("detail-keyword", "", "タイトルか概要欄にこの語を含む動画だけ詳細を取る。空なら全動画")
	fs.Parse(args)

	var sinceTime time.Time
	if *since != "" {
		t, err := time.ParseInLocation("2006-01-02", *since, jst)
		if err != nil {
			return fmt.Errorf("-since の形式が不正です（例: 2022-12-01）: %w", err)
		}
		sinceTime = t
	}

	apiKey := os.Getenv("YOUTUBE_API_KEY")
	if apiKey == "" {
		return fmt.Errorf("環境変数 YOUTUBE_API_KEY が設定されていません")
	}

	b, err := os.ReadFile(*channelsPath)
	if err != nil {
		return err
	}
	var entries []channelEntry
	if err := json.Unmarshal(b, &entries); err != nil {
		return fmt.Errorf("%s の形式が不正です: %w", *channelsPath, err)
	}

	ctx, stop := signal.NotifyContext(context.Background(), os.Interrupt)
	defer stop()

	client := NewClient(apiKey, *budget)
	col := &Collector{
		Client:        client,
		DataDir:       *dataDir,
		Log:           os.Stdout,
		Now:           time.Now,
		Since:         sinceTime,
		DetailKeyword: *detailKeyword,
	}

	var stopErr error
loop:
	for _, e := range entries {
		if *only != "" && e.Name != *only {
			continue
		}
		for _, id := range e.ChannelIDs {
			fmt.Printf("%s (%s)\n", e.Name, id)
			err := col.CollectChannel(ctx, e.Name, id)
			if err == nil {
				continue
			}
			if IsStopError(err) {
				stopErr = err
				break loop
			}
			// 1チャンネルの失敗で全体を止めない。
			fmt.Fprintf(os.Stderr, "  %s (%s) をスキップ: %v\n", e.Name, id, err)
		}
	}

	fmt.Printf("\n今回の消費: %dユニット\n", client.Used)
	if stopErr != nil {
		fmt.Printf("途中で停止しました: %v\n同じコマンドをもう一度実行すれば、続きから再開します。\n", stopErr)
	}
	return nil
}

func runCandidates(args []string) error {
	fs := flag.NewFlagSet("candidates", flag.ExitOnError)
	dataDir := fs.String("data", "data", "保存先フォルダ")
	keyword := fs.String("keyword", "アルジャン", "タイトルか概要欄に含まれる語")
	from := fs.String("from", "", "推定配信日の開始（例: 2026-01-01）")
	to := fs.String("to", "", "推定配信日の終了（例: 2026-12-31）")
	out := fs.String("out", "candidates.csv", "出力先CSV")
	fs.Parse(args)

	archives, err := loadAllArchives(*dataDir)
	if err != nil {
		return err
	}
	f, err := os.Create(*out)
	if err != nil {
		return err
	}
	defer f.Close()
	n, err := WriteCandidates(f, archives, *keyword, *from, *to)
	if err != nil {
		return err
	}
	fmt.Printf("%d件の候補を %s に書き出しました（API呼び出し: 0）\n", n, *out)
	return nil
}

func runReview(args []string) error {
	fs := flag.NewFlagSet("review", flag.ExitOnError)
	in := fs.String("in", "candidates-review.csv", "判定案CSV")
	decisions := fs.String("decisions", "review-decisions.json", "判定結果の保存先")
	addr := fs.String("addr", "127.0.0.1:8765", "待ち受けるアドレス（外から見えないよう127.0.0.1にしておく）")
	confirmed := fs.String("confirmed", "../migration/out", "確定データ（移行CSV）のフォルダ。空なら読まない")
	fs.Parse(args)

	store, err := NewReviewStore(*in, *decisions)
	if err != nil {
		return err
	}
	if store.Confirmed, err = LoadConfirmed(*confirmed); err != nil {
		return err
	}
	fmt.Printf("候補 %d件（判定済み %d件）\nブラウザで http://%s/ を開いてください。終わるときは Ctrl+C。\n",
		len(store.Rows), len(store.snapshot()), *addr)
	return http.ListenAndServe(*addr, store.Handler())
}
