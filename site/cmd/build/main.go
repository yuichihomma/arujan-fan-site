// build は、旧DBから書き出したJSON（site/data）から公開サイトのHTML（site/public）を作る（設計書13.5）。
//
//	go run ./cmd/build                  # site/ の中で実行。site/data → site/public
//	go run ./cmd/build -serve :8090     # 作ったあと、手元で http://localhost:8090 を開いて確かめる
package main

import (
	"flag"
	"log"
	"net/http"
)

func main() {
	dataDir := flag.String("data", "data", "site:export が書き出したJSONの場所")
	outDir := flag.String("out", "public", "HTMLの書き出し先（中身は作り直す）")
	serve := flag.String("serve", "", "作ったあと、このアドレスで手元に表示する（例: :8090）")
	flag.Parse()

	data, err := LoadData(*dataDir)
	if err != nil {
		log.Fatal(err)
	}
	n, err := NewSite(data).Build(*outDir)
	if err != nil {
		log.Fatal(err)
	}
	log.Printf("%d ページを %s に作った", n, *outDir)

	if *serve != "" {
		log.Printf("http://localhost%s で表示中（Ctrl+C で止める）", *serve)
		log.Fatal(http.ListenAndServe(*serve, http.FileServer(http.Dir(*outDir))))
	}
}
