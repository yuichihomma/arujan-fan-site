"""候補（配信×「アルジャン」）に判定の案を付けるスクリプト（設計書11.7。毎日 scripts/daily-candidates.sh から動く）。

使い方: python3 -I propose.py <candidates.csv> <db-video-ids.txt> <db-sections.tsv> <member-names.txt> <data/raw[,他の保存フォルダ...]> <出力.csv>

- 保存フォルダはカンマ区切りで複数渡せる（ツイキャスの録画を足すため。設計書11.10）。ツイキャスの動画IDは「tc:」付き。

- 推定配信枠: 配信開始時刻（日本時間）を、旧サイトの時間帯（SectionTimeWindows）に当てはめる。
- 推定参加者: 概要欄の参加者欄（【参加者】・めんばー・サムネ など、名前の並び）を主な根拠にする。
  自分の欄に名前が無ければ、同じ時間に配信していて自分の名前を挙げている人の欄を借りる。
  時間の重なりだけで参加者を決めるのは、どちらにも参加者欄が無いときだけ（要確認にする）。
- 参加者欄に名前があり、同じ時間に配信しているのに候補に無い配信（「アルジャン」の記載なし）も、
  保存データから探して候補に足す（例: 2026-12-05 ポン酢野郎）。
"""
import csv
import json
import os
import re
import sys
import unicodedata
from collections import Counter, defaultdict
from datetime import datetime, timedelta, timezone

cand_path, ids_path, sections_path, names_path, raw_dir, out_path = sys.argv[1:7]

JST = timezone(timedelta(hours=9))
WINDOWS = [  # (種類, 開始分, 終了分) イベント当日0:00からの分
    ("0次会", 16 * 60, 20 * 60 + 30),
    ("1次会", 21 * 60, 23 * 60 + 30),
    ("2次会", 23 * 60 + 30, 25 * 60 + 30),
    ("3次会", 25 * 60 + 30, 27 * 60 + 30),
    ("4次会", 27 * 60 + 30, 32 * 60),
]
SECTION_KEY = {"0次会": "pre", "1次会": "primary", "2次会": "secondary", "3次会": "third", "4次会": "fourth"}
MIN_OVERLAP = timedelta(minutes=10)
SHORT = timedelta(minutes=30)
EARLY_START_MINUTES = 15
TEAM_EVENT_WORD = "運動会"  # チーム分けのあるイベント。どちらかのタイトルにあれば同じゲーム（設計書5章）


def seconds(s):
    if not s:
        return 0
    h, m, x = map(int, s.split(":"))
    return h * 3600 + m * 60 + x


def iso_seconds(d):
    m = re.fullmatch(r"P(?:(\d+)D)?T?(?:(\d+)H)?(?:(\d+)M)?(?:(\d+)S)?", d or "")
    if not m:
        return 0
    dd, h, mi, s = (int(x or 0) for x in m.groups())
    return dd * 86400 + h * 3600 + mi * 60 + s


def event_date(t):
    return (t - timedelta(days=1) if t.hour < 8 else t).strftime("%Y-%m-%d")


def section_for(ev_date, start):
    day = datetime.strptime(ev_date, "%Y-%m-%d")
    minutes = int((start - day).total_seconds() // 60)
    for i, (name, lo, hi) in enumerate(WINDOWS):
        if lo <= minutes < hi:
            # 次の区切りの15分前以降に始まった配信は、次の区切りの前倒しとみなす
            # （例: 2026-12-03 23:27開始の2次会スプラ・心臓人狼が1次会に入っていた）
            if i + 1 < len(WINDOWS) and minutes >= hi - EARLY_START_MINUTES:
                return WINDOWS[i + 1][0], False
            return name, False
    if 20 * 60 + 30 <= minutes < 21 * 60:
        return "1次会", False  # 0次会と1次会の間。1次会の数分前の開始はよくあるので前倒しとみなす
    return "時間帯外", True


rows = list(csv.DictReader(open(cand_path, encoding="utf-8-sig")))
db_ids = set(open(ids_path).read().split())
db_sections = {}
for line in open(sections_path, encoding="utf-8"):
    d, t, names = line.rstrip("\n").split("\t")
    db_sections[(d, t)] = names
member_names = [n.strip() for n in open(names_path, encoding="utf-8") if n.strip()]

# 保存データ（概要欄と、キーワード無しの動画を探すため）
raw_by_id = {}
raw_by_member = defaultdict(list)
for one_dir in raw_dir.split(","):
    for fn in os.listdir(one_dir):
        if not fn.endswith(".json"):
            continue
        a = json.load(open(os.path.join(one_dir, fn), encoding="utf-8"))
        for v in a["videos"]:
            raw_by_id[v["id"]] = v
            raw_by_member[a["member_name"]].append(v)


def video_id_of(url):
    """YouTubeは動画ID、ツイキャスは「tc:」を付けた録画ID（CandidateImportService::videoIdFromUrl と同じ）。"""
    m = re.search(r"twitcasting\.tv/[^/]+/movie/(\d+)", url)
    if m:
        return "tc:" + m.group(1)
    return url.rsplit("=", 1)[1]

STRIP = " \t　・-–—*★☆◆◇●○■□▶▷>＞:：/|｜()（）[]【】「」『』"


def clean_line(line):
    line = re.sub(r"@\S+", "", line)  # @ハンドル
    line = re.sub(r"https?://\S+", "", line)
    line = line.strip(STRIP)
    line = re.sub(r"(様|さん|ちゃん|くん)$", "", line)
    return line.strip(STRIP)


# 字の違う書き方 → メンバー表の名前（設計書11.14）。見つけたら足す
ALIASES = {"ひょう太朗": "ひょう太郎"}
# 運営・主催の行の名前は参加者として読まない（設計書11.14）
STAFF_LINE = re.compile(r"^[\W_]*(主催|運営)")
# 概要欄の参加者欄の見出し（例:「【参加者】」「参加者一覧（敬称略）」「― 参加者の皆様 ―」）
PARTICIPANT_HEADER = re.compile(r"参加者")
HEADER_MAX = 25  # これより長い行は文（見出しではない）
SEPARATOR = re.compile(r"^[\s◆◇⟡.·・\-–—=＝_＿━─―~〜*＊✿]+$")


def norm(text):
    """全角・半角をそろえ、行末の「。」を外す（桃＋→桃+、ちゃげぽよ。→ちゃげぽよ。設計書11.14）。"""
    text = unicodedata.normalize("NFKC", text)
    text = "\n".join(l.rstrip().rstrip("。") for l in text.split("\n"))
    for alias, name in ALIASES.items():
        text = text.replace(norm_name(alias), norm_name(name))
    return text


def norm_name(name):
    return unicodedata.normalize("NFKC", name).strip().rstrip("。")


# 見た目が似ていて、人によって書き分けがばらばらな文字（例: おらんじ〜な・おらんじ～な・おらんじーな）。設計書11.19
LONG_MARK = re.compile("[〜～~ー]")


def name_pattern(key):
    """名前の中の「〜」「～」「~」「ー」を、どれが書かれていても一致とみなす正規表現にする。
    本文の側は置き換えない（ParticipantNameExtractor と同じ決まり。設計書11.19）。"""
    return LONG_MARK.pattern.join(re.escape(part) for part in LONG_MARK.split(key))


def participant_block(text):
    """概要欄に「参加者」の見出しがあれば、その下の名前の並び（空行・区切り線まで）を返す。無ければ None。"""
    lines = text.split("\n")
    block, found, i = [], False, 0
    while i < len(lines):
        line = lines[i].strip()
        if PARTICIPANT_HEADER.search(line) and len(line) <= HEADER_MAX:
            found = True
            i += 1
            while i < len(lines) and not lines[i].strip():  # 見出しのすぐ下の空行は飛ばす
                i += 1
            while i < len(lines) and lines[i].strip() and not SEPARATOR.match(lines[i].strip()):
                if not PARTICIPANT_HEADER.search(lines[i]):  # 見出しが続くときは読み飛ばす
                    block.append(lines[i])
                i += 1
            continue
        i += 1
    return "\n".join(block) if found else None


def names_in(text, exclude=""):
    """テキストに出てくるメンバー名。短い名前（2文字以下）は、行（か「/」「、」で区切った1つ）がその名前だけのときに限る。
    運営・主催の行は読まない。名前は norm() でそろえてから比べる。"""
    found = set()
    raw_lines = [l for l in norm(text).splitlines() if not STAFF_LINE.search(l)]
    text = "\n".join(raw_lines)
    lines = {clean_line(l) for l in raw_lines}
    lines |= {clean_line(t) for l in raw_lines for t in re.split(r"[/／、,，]", l)}
    for n in member_names:
        if n == exclude:
            continue
        key = norm_name(n)
        loose = re.compile(name_pattern(key)) if LONG_MARK.search(key) else None
        if key in lines or (loose and any(loose.fullmatch(l) for l in lines)):
            found.add(n)
            continue
        if len(key) <= 2:
            continue
        if re.fullmatch(r"[A-Za-z0-9 ._!+-]+", key):
            if re.search(r"(?<![A-Za-z0-9])" + re.escape(key) + r"(?![A-Za-z0-9])", text):
                found.add(n)
        elif key in text or (loose and loose.search(text)):
            found.add(n)
    return found


def participants_in(title, description, exclude=""):
    """推定参加者の名前。概要欄に参加者欄があればそこだけを読み、無ければ概要欄全体を読む。タイトルはいつも読む（設計書11.14）。"""
    block = participant_block(norm(description))
    body = block if block is not None else description
    return names_in(title + "\n" + body, exclude=exclude)


# 「ストグラ」の配信は候補にしない。ただし「ストグラVSアルジャン」のような対戦は残す（設計書11.12）
VERSUS = re.compile(r"VS|vs|ＶＳ|ｖｓ|対抗|対決")


def excluded_title(title):
    return "ストグラ" in title and not ("アルジャン" in title and VERSUS.search(title))


rows = [r for r in rows if not excluded_title(r["タイトル"])]

for r in rows:
    r["_id"] = video_id_of(r["URL"])
    r["_start"] = datetime.strptime(r["開始(JST)"], "%Y-%m-%d %H:%M")
    r["_end"] = r["_start"] + timedelta(seconds=seconds(r["長さ"]))
    desc = raw_by_id.get(r["_id"], {}).get("description", "")
    r["_names"] = participants_in(r["タイトル"], desc, exclude=r["メンバー"])

streams = [r for r in rows if r["種別"] == "配信"]
by_date = defaultdict(list)
for r in streams:
    by_date[r["推定配信日"]].append(r)


def overlaps(a, b):
    return min(a["_end"], b["_end"]) - max(a["_start"], b["_start"]) >= MIN_OVERLAP


def overlapping(r):
    return [s for s in by_date[r["推定配信日"]] if s["メンバー"] != r["メンバー"] and overlaps(r, s)]


def unmatched_names(r):
    """自分の概要欄にあるが、同じ日に自分の名前を挙げている人たち（2人以上）の誰の概要欄・タイトルにも無い名前。
    別のイベントの告知の出演者などとみなして外す（設計書11.14）。「参加者」の見出しがある概要欄は見比べない。"""
    me = r["メンバー"]
    desc = raw_by_id.get(r["_id"], {}).get("description", "")
    if participant_block(norm(desc)) is not None:
        return set()
    peers = [s for s in by_date[r["推定配信日"]] if s["メンバー"] != me and me in s["_names"]]
    if len({s["メンバー"] for s in peers}) < 2:
        return set()
    backed = {s["メンバー"] for s in peers}.union(*(s["_names"] for s in peers))
    backed |= names_in(r["タイトル"], exclude=me)
    backed |= {s["メンバー"] for s in overlapping(r) if not s["_names"]}
    return r["_names"] - backed


def drop_unmatched(rs):
    """見比べは全員分を先に済ませてから外す（外した結果が他の人の見比べに影響しないように）。"""
    for r, names in [(r, unmatched_names(r)) for r in rs]:
        r["_unmatched"] = names
        r["_names"] = r["_names"] - names


drop_unmatched(streams)

# 対象: タイトル一致の配信と、それに重なる配信（概要欄だけの一致でも）。旧DB登録済みは除く。
title_ids = {r["_id"] for r in streams if r["一致箇所"] == "タイトル"}
targets = []
seen = set()
for r in streams:
    if r["_id"] in db_ids:
        continue
    if r["_id"] in title_ids or any(s["_id"] in title_ids for s in overlapping(r)):
        targets.append(r)
        seen.add(r["_id"])

# 参加者欄に名前があるのに候補に無い配信を、保存データから探して足す
extra = []
extra_ids = set()
for r in list(targets):
    for name in sorted(r["_names"]):
        if any(s["メンバー"] == name for s in overlapping(r)):
            continue
        for v in raw_by_member.get(name, []):
            start_s = v.get("actual_start") or v.get("published_at")
            if not start_s or v["id"] in db_ids or v["id"] in seen or v["id"] in extra_ids:
                continue
            if excluded_title(v.get("title", "")):
                continue
            st = datetime.fromisoformat(start_s.replace("Z", "+00:00")).astimezone(JST).replace(tzinfo=None)
            dur = iso_seconds(v.get("duration"))
            if dur and dur < 600:
                continue  # 10分未満は切り抜きなど
            # 長さが分からない（詳細未取得）ものは、開始が相手の配信中にあるかで見る
            en = st + timedelta(seconds=dur) if dur else st
            if not (st < r["_end"] and en >= r["_start"]):
                continue
            x = {
                "推定配信日": event_date(st), "開始(JST)": st.strftime("%Y-%m-%d %H:%M"), "メンバー": name,
                "一致箇所": "他の人の参加者欄", "種別": "配信",
                "長さ": "" if not dur else f"{dur // 3600}:{dur % 3600 // 60:02d}:{dur % 60:02d}",
                "タイトル": v["title"], "URL": v.get("url") or "https://www.youtube.com/watch?v=" + v["id"],
                "サムネイル": v.get("thumbnail", ""),
                "_id": v["id"], "_start": st, "_end": en if dur else r["_end"],
                "_names": participants_in(v["title"], v.get("description", ""), exclude=name),
                "_no_duration": not dur,
            }
            extra.append(x)
            extra_ids.add(v["id"])
for x in extra:
    by_date[x["推定配信日"]].append(x)
drop_unmatched(extra)
targets += extra

out = []
for r in sorted(targets, key=lambda r: r["_start"]):
    me = r["メンバー"]
    reasons, flags = [], []
    section, odd_time = section_for(r["推定配信日"], r["_start"])
    ov = overlapping(r)
    own = r["_names"]
    named_me = [s for s in ov if me in s["_names"]]  # 自分の名前を参加者欄に挙げている同時配信

    def other_group(name):
        """name が同じ時間に別の組で配信していたか。
        name の配信の参加者欄に自分が無く、さらにその欄に並ぶ人たち（同じ時間に参加者欄つきで配信している人）の
        過半数も自分を挙げていなければ、別の組とみなす（参加者欄は抜けがあるので、1人の欄だけでは決めない）。"""
        theirs = [s for s in ov if s["メンバー"] == name]
        if not theirs or any(not s["_names"] or me in s["_names"] for s in theirs):
            return False
        mates = set().union(*(s["_names"] for s in theirs)) - {me, name}
        votes = [me in s["_names"] for s in ov if s["メンバー"] in mates and s["_names"]]
        return not votes or sum(votes) * 2 < len(votes)

    if own:
        participants = {me} | own
        reasons.append("自分の概要欄・タイトルに名前: " + "、".join(sorted(own)))
    elif named_me:
        participants = {me}
        for s in named_me:
            participants |= {s["メンバー"]} | s["_names"]
        reasons.append("同じ時間の配信の参加者欄に名前あり: " + "、".join(sorted(s["メンバー"] for s in named_me)))
    elif any(s["_names"] for s in ov):
        participants = {me}  # 同じ時間の配信には参加者欄があるのに自分の名前が無い → 別の配信とみなす
    else:
        participants = {me} | {s["メンバー"] for s in ov}

    dropped = sorted(n for n in participants if n != me and other_group(n))
    if dropped:
        participants -= set(dropped)
        reasons.append("同じ時間に別の組で配信していたので外した: " + "、".join(dropped))
    unmatched = sorted(r["_unmatched"] - participants)
    if unmatched:
        dropped = sorted(set(dropped) | set(unmatched))
        reasons.append("同じ日の他の人の概要欄に無いので外した: " + "、".join(unmatched))

    # 同じ区切りに、人数の多い別の組がある（別ゲーム）。旧DBは1区切り1ゲームなので、少ない組は登録しない（設計書5章）。
    # 2次会だけは組ごとに枠を分けられるので、2組目に入れるかを人が決める（設計書11.24）
    my_section = section_for(r["推定配信日"], r["_start"])[0]
    # 別の組 = 自分の組に入っておらず、参加者欄に自分が無く、その欄と自分の組の重なりが半分未満の配信。
    # （参加者欄は抜けがあるので、欄が自分の組と大きく重なるなら同じ組の書き漏れとみなす）
    mates = participants - {me}
    rivals = [s for s in ov if section_for(s["推定配信日"], s["_start"])[0] == my_section
              and s["メンバー"] not in participants and s["_names"] and me not in s["_names"]
              and len(s["_names"] & mates) * 2 < len(mates)
              # チーム分け（運動会）は別の組とみなさず、同じゲームとして扱う（設計書5章）
              and not (TEAM_EVENT_WORD in r["タイトル"] or TEAM_EVENT_WORD in s["タイトル"])]
    bigger = max((len(s["_names"]) + 1 for s in rivals), default=0)
    if bigger > len(participants):
        what = "2組目に入れるか確認" if my_section == "2次会" else "少ない組は登録しない"
        flags.append(f"同じ枠に人数の多い別の組がある（参加者欄に{bigger}人。{what}）")

    if not own and not named_me:
        if not ov:
            flags.append("一緒に配信した人が見つからない")
        elif any(s["_names"] for s in ov):
            flags.append("同じ時間の配信の参加者欄に名前が無い（別の配信の可能性）")
        else:
            flags.append("参加者欄が無く、時間の重なりだけで推定")
    if r["一致箇所"] == "概要欄" and not named_me:
        flags.append("「アルジャン」は概要欄だけ")
    if r["一致箇所"] == "他の人の参加者欄":
        # 概要欄に固定の友達リストを載せている人もいるので、キーワード無しの配信は必ず人が確かめる
        flags.append("「アルジャン」の記載なし（他の人の参加者欄に名前があり、同じ時間に配信）")
    if odd_time:
        flags.append(f"開始時刻 {r['_start']:%H:%M} が通常の時間帯外")
    if r.get("_no_duration"):
        flags.append("長さ不明（詳細未取得。開始は公開時刻）")
    elif r["_end"] - r["_start"] < SHORT:
        flags.append(f"配信が短い（{r['長さ']}）")
    others = [s["メンバー"] for s in ov if s["_names"] and me not in s["_names"] and s["メンバー"] not in own]
    if others and (own or named_me):
        reasons.append("参考: 同じ時間に別の参加者欄の配信あり（" + "、".join(sorted(others)) + "）")

    verdict = "アルジャン" if not flags else "要確認"
    db_names = db_sections.get((r["推定配信日"], SECTION_KEY.get(section, "")), "")
    if db_names:
        if me in db_names.split("、"):
            reasons.append("旧DBの同じ枠に本人が登録済み（URLだけ未登録）")
        else:
            reasons.append("旧DBの同じ枠に本人がいない（参加者の追加候補）")
    else:
        reasons.append("旧DBにこの日・この枠の登録なし")

    o = {k: v for k, v in r.items() if not k.startswith("_") and k not in ("判定", "配信枠")}
    o.update({
        "判定案": verdict,
        "要確認の理由": " / ".join(flags),
        "推定配信枠": section,
        "推定参加者": "、".join(sorted(participants)),
        "外した参加者": "、".join(dropped),
        "根拠": " / ".join(reasons),
        "旧DBの同枠参加者": db_names,
        "承認": "",
    })
    o.setdefault("サムネイル", "")  # ツイキャスの候補だけ値がある
    out.append(o)

if not out:
    print("対象 0")
    sys.exit(0)

fields = list(out[0].keys())
with open(out_path, "w", encoding="utf-8-sig", newline="") as f:
    w = csv.DictWriter(f, fieldnames=fields)
    w.writeheader()
    w.writerows(out)

print("対象", len(out), "（うち他の人の参加者欄から足した配信", len(extra), "）")
print("判定案", dict(Counter(o["判定案"] for o in out)))
print("要確認の理由", Counter(re.sub(r"[（(].*", "", x) for o in out for x in o["要確認の理由"].split(" / ") if x).most_common(8))
