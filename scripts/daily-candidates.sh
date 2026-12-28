#!/bin/bash
# 毎日の候補の取り込み（設計書11.7）。launchd から毎日12:00に動く。手で動かしてもよい。
#   1. Goの収集ツール fetch: 全動画リストの差分と、「アルジャン」を含む動画の詳細を data/raw/ に保存
#   2. Goの収集ツール candidates: 直近7日分の候補CSVを書き出す（APIは呼ばない）
#   3. propose.py: 推定枠・推定参加者・判定案を付ける（旧DBの登録済み動画ID・区切り・メンバー名を読む）
#   4. archives:import-candidates: archive_candidates に取り込む（人の判定は消さない）
#   2'. ツイキャス: 対象メンバーの録画を書き出し、候補CSVと判定案の材料に足す（設計書11.10）
#   5. 公式チャンネル: 全動画の差分を data-official/raw/ に保存し、公式編集動画の候補に取り込み、空いている公式の欄に入れる（設計書11.9）
# ログは storage/logs/daily-candidates.log に追記する。APIキーはログに出さない。

set -u -o pipefail
export PATH="/usr/local/bin:/opt/homebrew/bin:/usr/bin:/bin:/usr/sbin:/sbin"

ROOT="$(cd "$(dirname "$0")/.." && pwd)"
COLLECTOR="$ROOT/prototype/youtube-collector"
WORK="$COLLECTOR/daily"
LOG="$ROOT/storage/logs/daily-candidates.log"
LOCK="$WORK/.lock"
# 直近何日分を候補にするか。過去分を一度だけ取り直すときは DAYS=800 scripts/daily-candidates.sh のように渡す
DAYS="${DAYS:-7}"
# 1回で使ってよいユニット数（合わせて1,000まで）
BUDGET_MAIN=800
BUDGET_SUB=150
BUDGET_OFFICIAL=50

mkdir -p "$WORK" "$(dirname "$LOG")"
exec >>"$LOG" 2>&1

log() { echo "[$(date '+%Y-%m-%d %H:%M:%S')] $*"; }
fail() { log "失敗: $*"; exit 1; }

if ! mkdir "$LOCK" 2>/dev/null; then
    log "前の実行がまだ終わっていないので飛ばします（$LOCK）"
    exit 0
fi
trap 'rmdir "$LOCK"' EXIT

log "開始"

docker exec arujan-mysql true >/dev/null 2>&1 || fail "Docker（arujan-mysql）が動いていません"
docker exec arujan-php true >/dev/null 2>&1 || fail "Docker（arujan-php）が動いていません"

YOUTUBE_API_KEY="$(grep '^YOUTUBE_API_KEY=' "$ROOT/.env" | cut -d= -f2- | tr -d '"')"
[ -n "$YOUTUBE_API_KEY" ] || fail ".env に YOUTUBE_API_KEY がありません"
export YOUTUBE_API_KEY

cd "$COLLECTOR" || fail "$COLLECTOR がありません"

# 1. 収集（メインのチャンネルとサブチャンネル）
for pair in "channels.json:$BUDGET_MAIN" "channels-sub.json:$BUDGET_SUB"; do
    channels="${pair%%:*}"
    budget="${pair##*:}"
    [ -f "$channels" ] || continue
    out="$(go run . fetch -channels "$channels" -budget "$budget" -since 2022-12-01 -detail-keyword アルジャン 2>&1)" \
        || { echo "$out" | tail -20; fail "fetch（$channels）"; }
    echo "$out" | grep -E "スキップ|消費|停止" | sed "s/^/  $channels: /"
done

# 公式チャンネル（メンバーの候補と混ざらないよう別のフォルダに保存する。全動画が対象なので詳細も全部取る）
OFFICIAL_ID="$(grep '^YOUTUBE_CHANNEL_ID=' "$ROOT/.env" | cut -d= -f2- | tr -d '"')"
if [ -n "$OFFICIAL_ID" ]; then
    printf '[{"name":"公式","channel_ids":["%s"]}]\n' "$OFFICIAL_ID" > channels-official.json
    out="$(go run . fetch -channels channels-official.json -data data-official -budget "$BUDGET_OFFICIAL" -since 2022-12-01 2>&1)" \
        || { echo "$out" | tail -20; fail "fetch（公式）"; }
    echo "$out" | grep -E "スキップ|消費|停止" | sed "s/^/  公式: /"
else
    log ".env に YOUTUBE_CHANNEL_ID が無いので、公式チャンネルは飛ばします"
fi
unset YOUTUBE_API_KEY

# 2. 候補CSV（直近 DAYS 日分）
FROM="$(date -v-"$DAYS"d '+%Y-%m-%d')"
go run . candidates -from "$FROM" -out "$WORK/candidates.csv" | sed 's/^/  /' || fail "candidates"

# 2'. ツイキャス。トークン切れなどで失敗しても、YouTubeの取り込みは続ける
RAW_DIRS="data/raw"
TC_DIR="$WORK/twitcasting"
rm -rf "$TC_DIR"
if docker exec arujan-php php artisan archives:export-twitcasting-candidates prototype/youtube-collector/daily/twitcasting --from="$FROM" | sed 's/^/  /'; then
    RAW_DIRS="data/raw,$TC_DIR/raw"
    python3 -I - "$WORK/candidates.csv" "$TC_DIR/candidates.csv" <<'PY' || fail "ツイキャスの候補を候補CSVに足せません"
import csv, sys
main, extra = sys.argv[1], sys.argv[2]
rows = list(csv.DictReader(open(main, encoding="utf-8-sig")))
tc = list(csv.DictReader(open(extra, encoding="utf-8-sig")))
fields = list(rows[0].keys()) if rows else []
for k in (tc[0].keys() if tc else []):
    if k not in fields:
        fields.append(k)
with open(main, "w", encoding="utf-8-sig", newline="") as f:
    w = csv.DictWriter(f, fieldnames=fields, restval="")
    w.writeheader()
    w.writerows(rows + tc)
print(f"  ツイキャスの候補 {len(tc)}件を足しました")
PY
else
    log "ツイキャスは飛ばしました（上のメッセージを参照。トークン切れなら作り直してから docker restart arujan-queue-worker）"
fi

# 3. 旧DBから判定案に使うものを書き出して、判定案を付ける
mysql_q() {
    docker exec arujan-mysql sh -c 'mysql --default-character-set=utf8mb4 -N -u"$MYSQL_USER" -p"$MYSQL_PASSWORD" "$MYSQL_DATABASE" 2>/dev/null -e "$0"' "$1"
}
mysql_q 'SELECT video_url FROM archive_section_member WHERE IFNULL(video_url,"")<>""
UNION ALL SELECT official_video_url FROM onedayarchives WHERE IFNULL(official_video_url,"")<>""
UNION ALL SELECT official_edited_video_url FROM onedayarchives WHERE IFNULL(official_edited_video_url,"")<>""' \
    > "$WORK/db-urls.txt" || fail "旧DBから動画URLを読めません"
mysql_q 'SELECT o.event_date, s.section_type, GROUP_CONCAT(mb.name ORDER BY mb.name SEPARATOR "、")
FROM onedayarchives o JOIN archive_sections s ON s.onedayarchive_id=o.id
JOIN archive_section_member m ON m.archive_section_id=s.id JOIN members mb ON mb.id=m.member_id
GROUP BY o.event_date, s.section_type' > "$WORK/db-sections.tsv" || fail "旧DBから区切りを読めません"
mysql_q 'SELECT name FROM members' > "$WORK/member-names.txt" || fail "旧DBからメンバー名を読めません"
[ -s "$WORK/member-names.txt" ] || fail "旧DBのメンバー名が空です"

python3 -I - "$WORK/db-urls.txt" "$WORK/db-video-ids.txt" <<'EOF' || fail "動画IDの取り出し"
import re, sys
from urllib.parse import urlparse, parse_qs
ids = set()
for u in open(sys.argv[1], encoding="utf-8"):
    u = u.strip()
    if not u:
        continue
    p = urlparse(u if u.startswith("http") else "https://" + u)
    h = p.netloc.lower()
    vid = None
    if "youtu.be" in h:
        vid = p.path.strip("/").split("/")[0]
    elif "youtube.com" in h:
        q = parse_qs(p.query)
        if q.get("v"):
            vid = q["v"][0]
        else:
            seg = p.path.strip("/").split("/")
            for k in ("live", "shorts", "embed"):
                if k in seg and seg.index(k) + 1 < len(seg):
                    vid = seg[seg.index(k) + 1]
    elif "twitcasting.tv" in h:
        m = re.search(r"/movie/(\d+)", p.path)
        if m:
            ids.add("tc:" + m.group(1))  # ツイキャスの録画（設計書11.10）
        continue
    if vid and re.fullmatch(r"[A-Za-z0-9_-]{11}", vid):
        ids.add(vid)
open(sys.argv[2], "w").write("\n".join(sorted(ids)))
EOF

rm -f "$WORK/candidates-review.csv"
python3 -I propose.py "$WORK/candidates.csv" "$WORK/db-video-ids.txt" "$WORK/db-sections.tsv" \
    "$WORK/member-names.txt" "$RAW_DIRS" "$WORK/candidates-review.csv" | sed 's/^/  /' || fail "propose.py"

# 4. 取り込み（コンテナの中では /var/www がリポジトリ）
if [ -f "$WORK/candidates-review.csv" ]; then
    docker exec arujan-php php artisan archives:import-candidates prototype/youtube-collector/daily/candidates-review.csv \
        | sed 's/^/  /' || fail "archives:import-candidates"
else
    log "取り込む候補はありません"
fi

# 5. 公式編集動画の候補（直近 DAYS 日に投稿された分）
if [ -n "$OFFICIAL_ID" ] && [ -f "data-official/raw/$OFFICIAL_ID.json" ]; then
    docker exec arujan-php php artisan archives:import-official-candidates \
        "prototype/youtube-collector/data-official/raw/$OFFICIAL_ID.json" --from="$FROM" \
        | sed 's/^/  公式: /' || fail "archives:import-official-candidates"
fi

log "終了"
