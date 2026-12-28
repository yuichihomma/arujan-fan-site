<?php

namespace App\Http\Controllers\Admin;

use App\Http\Controllers\Controller;
use App\Models\ArchiveSection;
use App\Models\Game;
use App\Models\Member;
use App\Models\SpecialSeries;
use App\Services\Archive\SpecialSeriesService;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;

/**
 * 日付をまたぐ特別回（まとめ）の管理画面（設計書11.11）。
 * 例: アルジャンフェスの振り返り雑談。メンバーがそれぞれ別の日に配信したものを、1つのまとめとして登録する。
 * まとめで登録する区切りには、特別回の登録ルール（メインメンバー2人以上・通常アーカイブがある日は不可）をかけない。
 */
class AdminSpecialSeriesController extends Controller
{
    public function __construct(private SpecialSeriesService $service)
    {
    }

    public function index()
    {
        $seriesList = SpecialSeries::query()
            ->with(['sections.onedayarchive', 'sections.members'])
            ->orderByDesc('id')
            ->get();

        return view('admin.archives.special-series.index', compact('seriesList'));
    }

    public function store(Request $request)
    {
        $validated = $this->validateSeries($request);

        $series = SpecialSeries::create([
            'name' => $validated['name'],
            'game_genre' => $validated['game_genre'] ?? '',
        ]);

        return redirect()
            ->route('admin.archives.special-series.show', $series)
            ->with('success', "まとめ「{$series->name}」を作りました。参加者を足してください。");
    }

    public function show(SpecialSeries $series)
    {
        $sections = $series->sections()
            ->with(['onedayarchive', 'members'])
            ->get()
            // 同じ日の企画は、登録した順（設計書11.23）
            ->sort(fn (ArchiveSection $a, ArchiveSection $b) => [$a->onedayarchive?->event_date, $a->id] <=> [$b->onedayarchive?->event_date, $b->id])
            ->values();
        $members = Member::orderBy('name')->get(['id', 'name']);

        return view('admin.archives.special-series.show', compact('series', 'sections', 'members'));
    }

    public function update(Request $request, SpecialSeries $series)
    {
        $validated = $this->validateSeries($request, $series->game_genre);

        $this->service->updateSeries($series, $validated['name'], $validated['game_genre'] ?? '');

        return redirect()
            ->route('admin.archives.special-series.show', $series)
            ->with('success', 'まとめを更新しました（全部の日に反映しました）。');
    }

    public function addEntries(Request $request, SpecialSeries $series)
    {
        $validated = $request->validate([
            'entries' => ['required', 'array'],
            'entries.*.member_id' => ['nullable', 'integer', 'exists:members,id'],
            'entries.*.video_url' => ['nullable', 'string', 'max:2048'],
            'entries.*.date' => ['nullable', 'date'],
            'entries.*.mark' => ['nullable', Rule::in(SpecialSeriesService::MARKS)],
        ]);
        [$program, $programGame] = $this->validateProgram($request);

        // メンバーが選ばれていない行（空の行）は無視する
        $rows = collect($validated['entries'])
            ->filter(fn (array $row) => !empty($row['member_id']))
            ->map(fn (array $row) => [
                'member_id' => (int) $row['member_id'],
                'video_url' => trim((string) ($row['video_url'] ?? '')),
                'date' => $row['date'] ?? null,
                'mark' => $row['mark'] ?? null,
            ])
            ->values()
            ->all();

        if (!$rows) {
            throw ValidationException::withMessages(['entries' => 'メンバーを選んでください。']);
        }

        $added = $this->service->addEntries($series, $rows, $program, $programGame);

        $summary = collect($added)->map(fn (int $count, string $date) => "{$date}（{$count}人）")->implode('、');

        return redirect()
            ->route('admin.archives.special-series.show', $series)
            ->with('success', '登録しました: ' . ($program === null ? '' : "企画「{$program}」 ") . $summary);
    }

    /** 登録済みの区切りの、企画名とゲームを直す（設計書11.23） */
    public function updateSection(Request $request, SpecialSeries $series, ArchiveSection $section)
    {
        if ($section->special_series_id !== $series->id) {
            abort(404);
        }

        [$program, $game] = $this->validateProgram($request, $section->game_genre, $series->game_genre);

        $this->service->updateProgram($section, $program, $game);

        return redirect()
            ->route('admin.archives.special-series.show', $series)
            ->with('success', $program === null ? '企画名の無い区切りにしました（ゲームはまとめと同じです）。' : "企画「{$program}」を更新しました。");
    }

    public function removeMember(Request $request, SpecialSeries $series, ArchiveSection $section)
    {
        if ($section->special_series_id !== $series->id) {
            abort(404);
        }

        $validated = $request->validate([
            'member_id' => ['required', 'integer', 'exists:members,id'],
        ]);

        $this->service->removeMember($section, (int) $validated['member_id']);

        return redirect()
            ->route('admin.archives.special-series.show', $series)
            ->with('success', '参加者を外しました。');
    }

    /**
     * 特別回の管理画面の「まとめに移す」。代表日に全員分を入れた1日だけの特別回を、配信日ごとに振り分ける。
     * まとめは選ぶか、名前を入れて新しく作る。
     */
    public function attachSection(Request $request, ArchiveSection $section)
    {
        if ($section->section_type !== 'special' || $section->special_series_id !== null) {
            abort(404);
        }

        $validated = $request->validate([
            'series_id' => ['nullable', 'integer', 'exists:special_series,id'],
            'new_series_name' => ['nullable', 'string', 'max:255'],
        ]);

        if (!empty($validated['series_id'])) {
            $series = SpecialSeries::findOrFail($validated['series_id']);
        } elseif (trim((string) ($validated['new_series_name'] ?? '')) !== '') {
            $series = SpecialSeries::create([
                'name' => trim($validated['new_series_name']),
                'game_genre' => $section->game_genre ?? '',
            ]);
        } else {
            throw ValidationException::withMessages(['series_id' => '移す先のまとめを選ぶか、新しいまとめの名前を入れてください。']);
        }

        $result = $this->service->moveSectionToSeries($section, $series);

        return redirect()
            ->route('admin.archives.special-series.show', $series)
            ->with('success', "まとめ「{$series->name}」に移しました。配信日の別の日へ {$result['moved']}人、元の日に {$result['kept']}人。");
    }

    /**
     * 企画名と企画のゲーム（設計書11.23）。企画名が無いとゲームは持てない（まとめのゲームと同じになる）。
     *
     * @return array{0: ?string, 1: string}
     */
    private function validateProgram(Request $request, ?string $currentGame = null, ?string $seriesGame = null): array
    {
        $validated = $request->validate([
            'program_name' => ['nullable', 'string', 'max:255'],
            'program_game' => ['nullable', 'string', 'max:255'],
        ]);
        $program = ArchiveSection::normalizeProgramName($validated['program_name'] ?? null);
        $game = trim((string) ($validated['program_game'] ?? ''));

        if ($program === null && $game !== '' && $game !== trim((string) $seriesGame)) {
            throw ValidationException::withMessages(['program_name' => '企画のゲームを入れるときは、企画名も入れてください（企画名が無い区切りのゲームは、まとめのゲームと同じです）。']);
        }
        if (!Game::isSelectableName($game, $currentGame)) {
            throw ValidationException::withMessages(['program_game' => "ゲーム「{$game}」は登録されていません。一覧から選ぶか、新しいゲームとして登録してください。"]);
        }

        return [$program, $game];
    }

    /**
     * @return array{name: string, game_genre: ?string}
     */
    private function validateSeries(Request $request, ?string $currentGame = null): array
    {
        $validated = $request->validate([
            'name' => ['required', 'string', 'max:255'],
            'game_genre' => ['nullable', 'string', 'max:255'],
        ]);

        // ゲーム欄は、登録済みのゲームか未設定だけ保存できる（設計書11.6）
        if (!Game::isSelectableName($validated['game_genre'] ?? '', $currentGame)) {
            throw ValidationException::withMessages([
                'game_genre' => "ゲーム「{$validated['game_genre']}」は登録されていません。一覧から選ぶか、新しいゲームとして登録してください。",
            ]);
        }

        $validated['name'] = trim($validated['name']);

        return $validated;
    }
}
