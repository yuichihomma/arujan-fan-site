#!/bin/sh
# 旧DB（Dockerの arujan-mysql）から、移行に使うテーブルをTSVで書き出す。
# パスワードはコンテナ内の環境変数を使い、画面にもファイルにも出さない。
# 使い方: sh dump.sh   → out/dump/<テーブル>.tsv
set -eu
cd "$(dirname "$0")"
mkdir -p out/dump
for t in members games onedayarchives archive_sections archive_section_member archive_section_absent_members; do
  docker exec arujan-mysql sh -c 'mysql -u"$MYSQL_USER" -p"$MYSQL_PASSWORD" "$MYSQL_DATABASE" --default-character-set=utf8mb4 --batch -e "SELECT * FROM '"$t"' ORDER BY id" 2>/dev/null' > "out/dump/$t.tsv"
  echo "$t: $(($(wc -l < "out/dump/$t.tsv") - 1))行"
done
