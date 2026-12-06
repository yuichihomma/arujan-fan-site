"""旧DBのダンプ（out/dump/*.tsv）を、新しい確定タブ（設計書4.2）の形のCSVに変換する。

使い方: python3 -I convert.py [サブチャンネル一覧.json]
  → out/メンバー.csv, ゲーム.csv, 開催日.csv, 区切り.csv, 参加.csv, 矛盾一覧.csv

対応表は docs/rebuild/design.md の7章「移行の方針と旧DBとの対応」。
"""
import csv
import json
import os
import sys
from collections import Counter

HERE = os.path.dirname(os.path.abspath(__file__))
DUMP = os.path.join(HERE, "out", "dump")
OUT = os.path.join(HERE, "out")
SUB_PATH = sys.argv[1] if len(sys.argv) > 1 else os.path.join(HERE, "..", "youtube-collector", "channels-sub.json")

# 旧コード app/Models/Member.php の mainMemberNames / subMemberNames
MAIN = ["ハッチャン", "ポン酢野郎", "なつぴょん", "瀬戸あさひ", "みさとらん", "はてな", "バブルケーキ"]
SUB = ["オシオン", "詩人さん", "倉持京子", "ちゃげぽよ。", "とっしん", "比良坂芽衣", "偽ペンギン", "柑橘めたる",
       "猫月みお", "町山マチカ", "NORISTRY"]
SECTION = {"pre": "0次会", "primary": "1次会", "secondary": "2次会", "third": "3次会", "fourth": "4次会", "special": "特別回"}
SCORED_GAMES = {"Among Us"}


def unescape(v):
    if v == "NULL":
        return ""
    out, i = [], 0
    while i < len(v):
        c = v[i]
        if c == "\\" and i + 1 < len(v):
            out.append({"n": "\n", "t": "\t", "0": "\0", "\\": "\\"}.get(v[i + 1], v[i + 1]))
            i += 2
        else:
            out.append(c)
            i += 1
    return "".join(out)


def load(name):
    with open(os.path.join(DUMP, name + ".tsv"), encoding="utf-8") as f:
        r = csv.reader(f, delimiter="\t", quoting=csv.QUOTE_NONE)
        header = next(r)
        return [dict(zip(header, map(unescape, row))) for row in r]


def write(name, header, rows):
    path = os.path.join(OUT, name + ".csv")
    with open(path, "w", encoding="utf-8-sig", newline="") as f:
        w = csv.writer(f)
        w.writerow(header)
        w.writerows(rows)
    print(f"{name}.csv: {len(rows)}行")


members = load("members")
games = load("games")
days = load("onedayarchives")
sections = load("archive_sections")
parts = load("archive_section_member")
absents = load("archive_section_absent_members")

subchannels = {}
if os.path.exists(SUB_PATH):
    for e in json.load(open(SUB_PATH, encoding="utf-8")):
        subchannels[e["name"]] = e["channel_ids"]

problems = []  # (種類, 対象, 内容)

# --- メンバー ---
member_rows = []
member_by_id = {}
for m in members:
    member_by_id[m["id"]] = m["name"]
    kind = "メイン" if m["name"] in MAIN else "サブ" if m["name"] in SUB else "ゲスト"
    ch = []
    for c in [m["youtube_channel_id"], m["arujan_youtube_channel_id"], *subchannels.get(m["name"], [])]:
        if c and c not in ch:
            ch.append(c)
    links = [x for x in [m["x_url"], m["twitch_url"], m["other_url"]] if x]
    member_rows.append([m["id"], m["name"], kind, "、".join(ch), "\n".join(links)])
    if not ch:
        problems.append(("メンバーのチャンネルIDなし", m["name"], ""))
write("メンバー", ["メンバーID", "名前", "区分", "YouTubeチャンネルID", "その他のリンク"], member_rows)

# --- ゲーム ---
game_id = {g["name"]: g["id"] for g in games}
next_id = max(int(g["id"]) for g in games) + 1
for s in sections:
    n = s["game_genre"].strip()
    if n and n not in game_id:
        game_id[n] = str(next_id)
        problems.append(("ゲームに無い名前を足した", n, f"ゲームID {next_id}"))
        next_id += 1
write("ゲーム", ["ゲームID", "名前", "戦績を記録するか"],
      [[i, n, "はい" if n in SCORED_GAMES else "いいえ"] for n, i in sorted(game_id.items(), key=lambda x: int(x[1]))])

# --- 開催日 ---
day_by_id = {d["id"]: d for d in days}
days_with_sections = {s["onedayarchive_id"] for s in sections}
day_rows = []
for d in sorted(days, key=lambda d: d["event_date"]):
    if d["no_stream"] == "1":
        state = "配信なし"
        if d["id"] in days_with_sections:
            problems.append(("配信なしの日に区切りがある", d["event_date"], "状態は「配信なし」のまま移した"))
    elif d["id"] not in days_with_sections:
        state = "未着手"
    else:
        state = "確認中"
    day_rows.append([d["event_date"], d["official_title"], d["official_video_url"],
                     d["official_edited_title"], d["official_edited_video_url"], state])
dates = Counter(d["event_date"] for d in days)
for dt, n in dates.items():
    if n > 1:
        problems.append(("同じ日付の開催日が複数", dt, f"{n}件"))
write("開催日", ["日付", "公式配信のタイトル", "公式配信のURL", "公式編集動画のタイトル", "公式編集動画のURL", "状態"], day_rows)

# --- 区切り ---
section_key = {}
section_rows = []
for s in sections:
    d = day_by_id.get(s["onedayarchive_id"])
    if not d:
        problems.append(("開催日の無い区切り", s["id"], ""))
        continue
    kind = SECTION.get(s["section_type"])
    if not kind:
        problems.append(("不明な区切りの種類", s["id"], s["section_type"]))
        continue
    sid = f'{d["event_date"]}-{kind}'
    section_key[s["id"]] = sid
    g = s["game_genre"].strip()
    # section_title は全件が種類と同じ文字（「1次会」など）だったので移さない
    section_rows.append([sid, d["event_date"], kind, game_id.get(g, ""), g, s["tournament_name"]])
order = {k: i for i, k in enumerate(["0次会", "1次会", "2次会", "3次会", "4次会", "特別回"])}
section_rows.sort(key=lambda r: (r[1], order[r[2]]))
write("区切り", ["区切りID", "日付", "種類", "ゲームID", "ゲーム名（確認用）", "大会名"], section_rows)

# --- 参加 ---
part_rows = []
states = Counter()
for p in parts:
    sid = section_key.get(p["archive_section_id"])
    name = member_by_id.get(p["member_id"])
    if not sid or not name:
        problems.append(("区切りかメンバーが無い参加", p["id"], ""))
        continue
    url = p["video_url"]
    flags = [k for k in ("no_stream", "url_expired", "members_only", "needs_review") if p[k] == "1"]
    if len(flags) > 1:
        problems.append(("参加のフラグが複数", f"{sid} {name}", "、".join(flags)))
    if "needs_review" in flags:
        state = "要確認"
    elif "url_expired" in flags:
        state = "参加・URL消失"
    elif "no_stream" in flags:
        state = "参加・配信なし"
    elif "members_only" in flags:
        state = "参加・メン限"
    elif url:
        state = "参加・URLあり"
    else:
        state = "参加・URL未登録"
    if url and state in ("参加・URL消失", "参加・配信なし", "参加・メン限"):
        problems.append(("URLがあるのにURL無しの状態", f"{sid} {name}", state))
    states[state] += 1
    part_rows.append([sid, p["member_id"], name, state, url, p["review_reason"]])
section_by_date_type = {(r[1], r[2]): r[0] for r in section_rows}
for a in absents:
    sid = section_by_date_type.get((a["event_date"], SECTION.get(a["section_type"], "")))
    name = member_by_id.get(a["member_id"])
    if not sid or not name:
        problems.append(("区切りの無い急遽不参加", f'{a["event_date"]} {a["section_type"]}', name or a["member_id"]))
        continue
    states["急遽不参加"] += 1
    part_rows.append([sid, a["member_id"], name, "急遽不参加", "", ""])
part_rows.sort(key=lambda r: (r[0][:10], order[r[0][11:]], r[2]))
write("参加", ["区切りID", "メンバーID", "名前（確認用）", "参加状態", "本人の動画URL", "メモ"], part_rows)
print("参加状態", dict(states))

write("矛盾一覧", ["種類", "対象", "内容"], problems)
print("矛盾", dict(Counter(p[0] for p in problems)))
