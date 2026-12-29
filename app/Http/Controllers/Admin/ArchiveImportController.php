<?php

namespace App\Http\Controllers\Admin;

use App\Http\Controllers\Controller;
use App\Jobs\FetchArchiveImportCandidatesJob;
use App\Models\ArchiveSection;
use App\Models\Game;
use App\Models\Member;
use App\Services\Archive\ArchiveImportOrchestrator;
use App\Services\Archive\SectionTimeWindows;
use Carbon\Carbon;
use Illuminate\Http\Request;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Str;

/**
 * 「YouTube/Twitch/ツイキャス → スプシに一時保存 → 管理画面で確認 → DB保存 or 再取得」の管理画面側。
 * 配信アーカイブのデータ取得.drawio の全体フローに対応する。
 */
class ArchiveImportController extends Controller
{
    /**
     * admin/archives編集画面の表記に合わせたsection_typeラベル。
     */
    private const SECTION_TYPE_LABELS = [
        'pre' => '0次会',
        'primary' => '1次会',
        'secondary' => '2次会',
        'third' => '3次会',
        'fourth' => '4次会',
    ];

    public function index()
    {
        $sections = ArchiveSection::query()
            ->with(['onedayarchive', 'members'])
            ->get()
            ->filter(fn (ArchiveSection $section) => $section->onedayarchive && $section->members->isNotEmpty())
            ->sortByDesc(fn (ArchiveSection $section) => $section->onedayarchive->event_date)
            ->values();

        $members = Member::orderBy('name')->get(['id', 'name']);
        $games = Game::orderBy('name')->pluck('name');

        return view('admin.archive-import.index', [
            'sections' => $sections,
            'sectionNames' => $this->sectionNames($sections),
            'members' => $members,
            'games' => $games,
        ]);
    }

    /**
     * 指定したセクション（例: 8/3の1次会）の参加者だけに絞って取得する。
     * 深夜またぎのセクションも拾えるよう、取得期間はその日〜翌日までとする。
     * カレンダー未登録の日は、section_idの代わりにdate + member_idsで直接指定する。
     *
     * 対象メンバー×対応プラットフォーム数ぶんライブAPI呼び出しが発生し、Webリクエスト内の
     * 同期実行だとタイムアウトするため、他の抽出系エンドポイントと同様にジョブキューに投げて
     * すぐ202を返す。画面側はfetchStatusをポーリングし、完了後にreview画面へ
     * ?fetch_token= 付きで遷移する（ジョブの結果はセッションではなくCacheに置く）。
     */
    public function fetch(Request $request)
    {
        $validated = $request->validate([
            'section_id' => ['nullable', 'integer', 'exists:archive_sections,id'],
            'date' => ['nullable', 'date'],
            'member_ids' => ['nullable', 'array'],
            'member_ids.*' => ['integer', 'exists:members,id'],
            'game' => ['nullable', 'string', 'max:255'],
        ]);

        $timezone = config('app.timezone', 'Asia/Tokyo');
        $section = null;
        $skippedWithUrlCount = 0;

        if (!empty($validated['section_id'])) {
            $section = ArchiveSection::with(['onedayarchive', 'members'])->findOrFail($validated['section_id']);

            if (!$section->onedayarchive) {
                return response()->json(['message' => 'このセクションには開催日が設定されていません。'], 422);
            }

            $eventDate = $section->onedayarchive->event_date;

            // 設計書インポート等で既に動画URLが確定しているメンバー（主にメインメンバー）は、
            // search.listを叩くまでもなく分かっているため、クォータ節約のため検索対象から除外する。
            $allMembers = $section->members;
            $members = $allMembers->filter(fn (Member $member) => empty($member->pivot->video_url))->values();
            $skippedWithUrlCount = $allMembers->count() - $members->count();
        } elseif (!empty($validated['date']) && !empty($validated['member_ids'])) {
            $eventDate = $validated['date'];
            $members = Member::whereIn('id', $validated['member_ids'])->get();
        } else {
            return response()->json(['message' => 'セクションを選ぶか、日付と参加者を指定してください。'], 422);
        }

        $from = Carbon::parse($eventDate, $timezone)->startOfDay();
        // 4次会は翌朝8時頃まで続くことがあるため、深夜またぎ分だけ拾えるよう翌日9時までに留める。
        // 翌日いっぱい（24時まで）にすると、翌日の別セッションの配信まで巻き込んでしまうため。
        $to = $from->copy()->addDay()->setTime(9, 0);

        // セクション指定の取得は、既にそのセクションの参加者として確定しているメンバーに絞って
        // 検索している。よって、そのメンバー自身の投稿に「アルジャン」の文字列が無いだけの動画も、
        // セクションの時間帯・（保存済みなら）ゲームジャンルの一致で拾えるよう、補助検索を有効にする。
        $game = $validated['game'] ?? null;

        if (!$game && $section) {
            $game = $section->game_genre ?: null;
        }

        $token = (string) Str::uuid();
        $key = FetchArchiveImportCandidatesJob::cacheKey($token);

        if ($members->isEmpty()) {
            // 全員既にURL確定済み（skippedWithUrlCount > 0）なら、search.listを一切叩かず終える
            // （ジョブを投げるまでもないため、その場でCacheに完了結果を書いて即座に返す）。
            $result = [
                'staged' => 0,
                'fetched' => 0,
                'errors' => [],
                'message' => $skippedWithUrlCount > 0
                    ? '対象メンバー全員が既に動画URL登録済みのため、取得をスキップしました。'
                    : 'ok',
                'skipped_with_url' => $skippedWithUrlCount,
                // 誤った保存先セクションへの一括保存を防ぐため、取得時に絞り込んだセクションを
                // 確認画面の「一括保存」プルダウンの初期選択にも引き継ぐ。
                'section_id' => $section?->id,
                'date' => $eventDate,
            ];

            Cache::put($key, array_merge(['status' => 'done'], $result), now()->addMinutes(30));

            return response()->json(['token' => $token], 202);
        }

        Cache::put($key, ['status' => 'pending'], now()->addMinutes(30));

        FetchArchiveImportCandidatesJob::dispatch(
            $members->pluck('id')->all(),
            $from->toIso8601String(),
            $to->toIso8601String(),
            $game,
            $section?->section_type,
            $section ? $from->copy()->toIso8601String() : null,
            $skippedWithUrlCount,
            $section?->id,
            $token
        );

        return response()->json(['token' => $token], 202);
    }

    /**
     * fetchが投げたジョブの進捗確認用。
     * status: pending（処理中）/ done（完了、staged・fetched・errors等を含む）/ failed（失敗、messageを含む）。
     */
    public function fetchStatus(string $token)
    {
        $result = Cache::get(FetchArchiveImportCandidatesJob::cacheKey($token));

        if (!$result) {
            return response()->json([
                'status' => 'failed',
                'message' => '取得処理の状態が見つかりません。時間を置いて再度お試しください。',
            ], 404);
        }

        return response()->json($result);
    }

    /**
     * スプシに溜まっている候補行を確認する画面。
     * fetchが非同期ジョブ化されたため、取得結果はセッションフラッシュではなく
     * ?fetch_token= クエリ経由でCacheから読む（画面側がポーリング完了後にこのクエリ付きで遷移してくる）。
     *
     * スプシの候補はリクエストごとにスコープされておらず、未処理分が溜まる共有の置き場のため、
     * ?fetch_token= 付きで来た場合（＝直前に「取得」した直後）は、その取得範囲に関係する候補だけに
     * 絞り込んで表示する。絞り込みは候補動画の配信時刻とセクションの時間帯の重なり
     * （candidateSectionIdsForRow、時間帯が不明な場合は同日全セクション）で判定する。
     * ?show_all=1 を付けると絞り込みを解除して全件表示に戻せる。
     */
    public function review(Request $request, ArchiveImportOrchestrator $orchestrator)
    {
        $fetchResult = $request->query('fetch_token')
            ? Cache::get(FetchArchiveImportCandidatesJob::cacheKey($request->query('fetch_token')))
            : null;

        $sections = ArchiveSection::query()
            ->with('onedayarchive')
            ->get()
            ->filter(fn (ArchiveSection $section) => $section->onedayarchive !== null);

        $timezone = config('app.timezone', 'Asia/Tokyo');

        $allRows = $orchestrator->reviewStaged()->map(function (array $row) use ($sections, $timezone) {
            $row['candidate_section_ids'] = $this->candidateSectionIdsForRow($row, $sections, $timezone);

            return $row;
        });

        $rows = $allRows;
        $isFiltered = false;

        if ($fetchResult && !$request->boolean('show_all')) {
            if (!empty($fetchResult['section_id'])) {
                $isFiltered = true;
                $rows = $allRows->filter(
                    fn (array $row) => in_array($fetchResult['section_id'], $row['candidate_section_ids'], true)
                )->values();
            } elseif (!empty($fetchResult['date'])) {
                // ②日付と参加者を直接指定した取得（カレンダー未登録でセクションが存在しない）は
                // 時間帯での絞り込みができないため、取得対象日（深夜またぎ分の翌日も含む）だけで絞る。
                $isFiltered = true;
                $targetDate = Carbon::parse($fetchResult['date']);
                $targetDates = [$targetDate->toDateString(), $targetDate->copy()->addDay()->toDateString()];

                $rows = $allRows->filter(
                    fn (array $row) => in_array($row['date'] ?? null, $targetDates, true)
                )->values();
            }
        }

        // 一括保存の「保存先セクション」プルダウンは、全日程ではなく表示中の候補の日付
        // （深夜またぎを考慮して前日も含む）だけに絞る。取得自体が特定の日にスコープされて
        // いるのに、選択肢だけ全日程分並ぶとスクロールが大変なため。
        $relevantDates = $rows->flatMap(function (array $row) {
            if (empty($row['date'])) {
                return [];
            }

            $date = Carbon::parse($row['date']);

            return [$date->toDateString(), $date->copy()->subDay()->toDateString()];
        })->unique();

        $bulkSections = $relevantDates->isEmpty()
            ? $sections
            : $sections->filter(
                fn (ArchiveSection $section) => $relevantDates->contains(
                    Carbon::parse($section->onedayarchive->event_date)->toDateString()
                )
            );

        return view('admin.archive-import.review', [
            'rows' => $rows,
            'allRowsCount' => $allRows->count(),
            'isFiltered' => $isFiltered,
            'sections' => $sections,
            'bulkSections' => $bulkSections,
            'fetchResult' => $fetchResult,
            'sectionNames' => $this->sectionNames($sections),
        ]);
    }

    /**
     * 枠の選択肢に出す名前。枠のID => 名前。組が分かれている日（設計書11.24）は、見分けられるようにゲーム名も付ける。
     *
     * @return array<int, string>
     */
    private function sectionNames(Collection $sections): array
    {
        $names = [];
        foreach ($sections->groupBy(fn (ArchiveSection $s) => "{$s->onedayarchive_id}:{$s->section_type}") as $group) {
            foreach ($group as $section) {
                $name = self::SECTION_TYPE_LABELS[$section->section_type] ?? (string) $section->section_title;
                $isSplit = $group->count() > 1 && in_array($section->section_type, ArchiveSection::GROUPABLE_TYPES, true);
                $names[$section->id] = $isSplit ? $name . '（' . ($section->game_genre ?: 'ゲーム未設定') . '）' : $name;
            }
        }

        return $names;
    }

    /**
     * ある候補行が、どのセクションのvideo_urlになり得るかを判定する。
     * 配信開始時刻が分かる場合は、共通ルール(SectionTimeWindows)で時間帯まで絞り込む
     * （深夜またぎで配信日の翌日側に日付がずれるケースも、前日のセクションを候補に含めて判定する）。
     * 時間帯で1件も絞り込めなかった場合は、判定不能とみなして同日の全セクションを候補として残す。
     */
    private function candidateSectionIdsForRow(array $row, Collection $sections, string $timezone): array
    {
        $sameDaySectionIds = fn () => $sections->filter(
            fn (ArchiveSection $section) => Carbon::parse($section->onedayarchive->event_date)->toDateString() === $row['date']
        )->pluck('id')->all();

        if (empty($row['published_at'])) {
            return $sameDaySectionIds();
        }

        $publishedAt = Carbon::parse($row['published_at'], $timezone);
        $durationSeconds = $row['duration_seconds'] !== '' ? (int) $row['duration_seconds'] : null;
        $endedAt = $durationSeconds ? $publishedAt->copy()->addSeconds($durationSeconds) : $publishedAt;

        $matches = $sections->filter(function (ArchiveSection $section) use ($row, $publishedAt, $endedAt, $timezone) {
            $eventDate = Carbon::parse($section->onedayarchive->event_date)->toDateString();

            // 4次会等は翌朝まで続き配信の日付が1日ずれることがあるため、
            // 「同日」と「配信日の前日」のセクションを候補に含めた上で時間帯の重なりを見る。
            if ($eventDate !== $row['date'] && $eventDate !== Carbon::parse($row['date'])->subDay()->toDateString()) {
                return false;
            }

            $dayStart = Carbon::parse($section->onedayarchive->event_date, $timezone)->startOfDay();

            return SectionTimeWindows::overlapsWindow($section->section_type, $dayStart, $publishedAt, $endedAt);
        });

        return $matches->isNotEmpty() ? $matches->pluck('id')->all() : $sameDaySectionIds();
    }

    /**
     * 確認画面から「保存」: 指定したスプシ行を指定セクション・メンバーのvideo_urlとして確定する。
     */
    public function commit(Request $request, ArchiveImportOrchestrator $orchestrator)
    {
        $validated = $request->validate([
            'sheet_row' => ['required', 'integer'],
            'url' => ['required', 'string'],
            'member_id' => ['required', 'integer', 'exists:members,id'],
            'section_id' => ['required', 'integer', 'exists:archive_sections,id'],
        ]);

        $committed = $orchestrator->commitRow(
            (int) $validated['sheet_row'],
            $validated['url'],
            (int) $validated['member_id'],
            (int) $validated['section_id']
        );

        if (!$committed) {
            return redirect()->route('admin.archive-import.review')->with('error', 'この候補はもう保存か削除されています。画面を読み直しました。');
        }

        $eventDate = ArchiveSection::with('onedayarchive')->find($validated['section_id'])?->onedayarchive?->event_date;

        return redirect()
            ->route('admin.archive-import.review')
            ->with('success', 'DBに保存しました。')
            ->with('committed_date', $eventDate);
    }

    /**
     * 確認画面から「選択した行を一括保存」: チェックした複数行を、1つのセクションにまとめて確定する。
     */
    public function bulkCommit(Request $request, ArchiveImportOrchestrator $orchestrator)
    {
        $validated = $request->validate([
            'rows' => ['required', 'array', 'min:1'],
            'rows.*.sheet_row' => ['required', 'integer'],
            'rows.*.url' => ['required', 'string'],
            'section_id' => ['required', 'integer', 'exists:archive_sections,id'],
        ]);

        $result = $orchestrator->commitRows(
            array_values($validated['rows']),
            (int) $validated['section_id']
        );

        $message = "{$result['committed']}件をDBに保存しました。";

        if (!empty($result['errors'])) {
            $message .= ' (' . implode(' / ', $result['errors']) . ')';
        }

        $eventDate = ArchiveSection::with('onedayarchive')->find($validated['section_id'])?->onedayarchive?->event_date;

        return redirect()
            ->route('admin.archive-import.review')
            ->with('success', $message)
            ->with('committed_date', $eventDate);
    }

    /**
     * 確認画面から「削除」: 不要な候補行をスプシから取り除く。DBには保存しない。
     */
    public function discard(Request $request, ArchiveImportOrchestrator $orchestrator)
    {
        $validated = $request->validate([
            'sheet_row' => ['required', 'integer'],
            'url' => ['required', 'string'],
        ]);

        if (!$orchestrator->discardRow((int) $validated['sheet_row'], $validated['url'])) {
            return redirect()->route('admin.archive-import.review')->with('error', 'この候補はもう保存か削除されています。画面を読み直しました。');
        }

        return redirect()
            ->route('admin.archive-import.review')
            ->with('success', '候補から削除しました。');
    }
}
