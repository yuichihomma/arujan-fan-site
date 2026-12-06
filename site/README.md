# site（公開サイトの生成）

設計書: [docs/rebuild/design.md](../docs/rebuild/design.md) 13章。

```bash
docker exec arujan-php php artisan site:export   # 旧DB → site/data/*.json（コミットする）
cd site && go run ./cmd/build -serve :8090       # site/data → site/public（HTML）。http://localhost:8090 で確かめる
go test ./...
```

- `data/`: `site:export` が書き出すJSON（[docs/rules/08-site-export.md](../docs/rules/08-site-export.md)）。
- `cmd/build/`: Goのサイト生成。テンプレートとCSSは `cmd/build/templates/`（`html/template`、CSSは手書き1ファイル）。
- `public/`: 生成したHTML。中身は毎回作り直す。
