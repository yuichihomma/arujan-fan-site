<?php

namespace App\Services\Archive;

use App\Models\ArchiveSection;
use App\Models\Onedayarchive;
use App\Models\SpecialSeries;
use App\Services\YoutubeMemberArchiveSyncService;
use Carbon\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/**
 * 日付をまたぐ特別回の「まとめ」（設計書11.11）。
 *
 * - 区切りは実際の配信日ごとに作り、special_series_id で結ぶ（1人だけの日もある）。
 * - 配信日は、行に日付があればそれを使い、空ならYouTubeの動画の配信開始日時から決める
 *   （videos.list。search.list は使わない）。9:00より前に始まった配信はその前の日とする（通常の区切りと同じ数え方）。
 * - まとめの区切りの大会名・ゲームは、まとめの名前・ゲームと同じにする。
 * - 企画名（設計書11.23）を付けると、同じ日でも企画ごとに区切りを分ける。企画名のある区切りのゲームは、まとめとは別に持つ。
 */
class SpecialSeriesService
{
    /** この時刻より前に始まった配信は、前の日の開催とみなす（当日0:00〜翌9:00がその日） */
    private const DAY_BOUNDARY_HOUR = 9;

    /** 参加者の印（設計書11.13）。印を付けた人のURLは空にする */
    public const MARKS = ['no_stream', 'url_expired', 'members_only'];

    public function __construct(private YoutubeMemberArchiveSyncService $youtube)
    {
    }

    /**
     * 「メンバー＋動画URL＋印＋日付（空なら自動）」の行を、配信日ごとの区切りに登録する。
     * 企画名があれば、その企画の区切りに全員を同じ日で入れる（設計書11.23）。ゲームは、企画を新しく作るときだけ使う。
     *
     * @param  array<int, array{member_id: int, video_url: ?string, date: ?string, mark?: ?string}>  $rows
     * @return array<string, int> 日付 => その日に登録した人数
     */
    public function addEntries(SpecialSeries $series, array $rows, ?string $program = null, string $programGame = ''): array
    {
        $program = ArchiveSection::normalizeProgramName($program);
        // 印を付けた人のURLは空にする
        $rows = array_map(fn (array $row) => empty($row['mark']) ? $row : ['video_url' => null] + $row, $rows);
        $dates = $this->resolveDates(array_map(fn (array $row) => $row['video_url'] ?? null, $rows));

        if ($program !== null) {
            $date = $this->programDate($series, $program, $rows, $dates);
            $rows = array_map(fn (array $row) => ['date' => $date] + $row, $rows);
        }

        $errors = [];
        foreach ($rows as $i => $row) {
            if (empty($row['date']) && !isset($dates[$i])) {
                $errors["entries.{$i}.date"] = ($i + 1) . '行目: 配信日が分かりませんでした。日付を入れてください（YouTube以外のURLやURLが無いときは日付が必要です）。';
            }
        }
        if ($errors) {
            throw ValidationException::withMessages($errors);
        }

        $added = [];
        DB::transaction(function () use ($series, $rows, $dates, $program, $programGame, &$added) {
            foreach ($rows as $i => $row) {
                $date = !empty($row['date']) ? Carbon::parse($row['date'])->toDateString() : $dates[$i];
                $section = $this->sectionFor($series, $date, $program, $programGame);
                $section->members()->syncWithoutDetaching([
                    $row['member_id'] => [
                        'video_url' => ($row['video_url'] ?? '') !== '' ? $row['video_url'] : null,
                        ...collect(self::MARKS)->mapWithKeys(fn (string $mark) => [$mark => ($row['mark'] ?? null) === $mark]),
                        'needs_review' => false,
                        'review_reason' => null,
                    ],
                ]);
                $added[$date] = ($added[$date] ?? 0) + 1;
            }
        });

        ksort($added);

        return $added;
    }

    /**
     * 企画の配信日。入れた日付 → 登録済みの企画の日 → 企画の動画のうち一番早い配信日、の順に決める。
     *
     * @param  array<int, array{member_id: int, date: ?string}>  $rows
     * @param  array<int, string>  $videoDates  resolveDates の結果
     */
    private function programDate(SpecialSeries $series, string $program, array $rows, array $videoDates): string
    {
        $fail = fn (string $message) => throw ValidationException::withMessages(['program_name' => "企画「{$program}」: {$message}"]);

        // 1つの企画には1人1本。2行あると、あとの行で上書きされて動画が消えてしまう
        if (count(array_unique(array_column($rows, 'member_id'))) !== count($rows)) {
            $fail('同じメンバーの行が2つ以上あります。1つの企画に入れられる動画は、1人1本です。');
        }

        $entered = collect($rows)->pluck('date')->filter()
            ->map(fn (string $date) => Carbon::parse($date)->toDateString())->unique();
        if ($entered->count() > 1) {
            $fail('配信日が2つ以上あります。企画の参加者は、全員同じ日に入れてください。');
        }
        if ($entered->isNotEmpty()) {
            return $entered->first();
        }

        $registered = $series->sections()->with('onedayarchive')->get()
            ->filter(fn (ArchiveSection $section) => $section->programName() === $program)
            ->map(fn (ArchiveSection $section) => Carbon::parse($section->onedayarchive->event_date)->toDateString())
            ->unique();
        if ($registered->count() === 1) {
            return $registered->first();
        }

        return $videoDates ? min($videoDates) : $fail('配信日が分かりませんでした。どれか1行に配信日を入れてください。');
    }

    /**
     * 企画名とゲームを直す（設計書11.23）。企画名を空にすると、企画名の無い区切りに戻し、ゲームはまとめと同じにする。
     */
    public function updateProgram(ArchiveSection $section, ?string $program, string $game): void
    {
        $program = ArchiveSection::normalizeProgramName($program);
        $series = $section->specialSeries;
        $date = Carbon::parse($section->onedayarchive->event_date)->toDateString();

        $same = $this->findSection($series, $date, $program);
        if ($same && $same->id !== $section->id) {
            throw ValidationException::withMessages(['program_name' => $program === null
                ? 'この日には、企画名の無い区切りがすでにあります。企画名を入れてください。'
                : "この日には、企画「{$program}」がすでにあります。"]);
        }

        $section->update([
            'section_title' => $program ?? ArchiveSection::SPECIAL_TITLE,
            'game_genre' => $program === null ? $series->game_genre : $game,
        ]);
    }

    /**
     * 1日だけの特別回（代表日に全員分を入れたもの）を、まとめに移す。
     * 参加者ごとに動画の配信日を調べて日ごとの区切りに振り分け、配信日が分からない参加者は元の日に残す。
     *
     * @return array{moved: int, kept: int}
     */
    public function moveSectionToSeries(ArchiveSection $section, SpecialSeries $series): array
    {
        $originalDate = Carbon::parse($section->onedayarchive->event_date)->toDateString();
        $members = $section->members()->get();
        $dates = $this->resolveDates($members->map(fn ($m) => $m->pivot->video_url)->all());

        $moved = 0;
        $kept = 0;

        DB::transaction(function () use ($section, $series, $members, $dates, $originalDate, &$moved, &$kept) {
            // 元の日に、このまとめの区切りがすでにあれば、そちらへ寄せる。無ければ元の区切りをそのまとめの区切りにする
            $home = $this->findSection($series, $originalDate);
            if (!$home) {
                $section->update([
                    'special_series_id' => $series->id,
                    'game_genre' => $series->game_genre,
                    'tournament_name' => $series->name,
                ]);
                $home = $section;
            }

            foreach ($members->values() as $i => $member) {
                $date = $dates[$i] ?? $originalDate;
                $target = $date === $originalDate ? $home : $this->sectionFor($series, $date);
                if ($target->id === $section->id) {
                    $kept++;
                    continue;
                }

                $target->members()->syncWithoutDetaching([
                    $member->id => collect($member->pivot->getAttributes())
                        ->only(['video_url', 'needs_review', 'review_reason', 'no_stream', 'url_expired', 'members_only'])
                        ->all(),
                ]);
                $section->members()->detach($member->id);
                $date === $originalDate ? $kept++ : $moved++;
            }

            if ($home->id !== $section->id) {
                $this->deleteSectionIfEmpty($section);
            }
        });

        return ['moved' => $moved, 'kept' => $kept];
    }

    /**
     * まとめの名前・ゲームを変え、全部の日の区切りに反映する。企画名のある区切りは、名前（大会名）だけ変える（設計書11.23）。
     */
    public function updateSeries(SpecialSeries $series, string $name, string $gameGenre): void
    {
        DB::transaction(function () use ($series, $name, $gameGenre) {
            $series->update(['name' => $name, 'game_genre' => $gameGenre]);
            foreach ($series->sections()->get() as $section) {
                $section->update(['tournament_name' => $name] + ($section->programName() === null ? ['game_genre' => $gameGenre] : []));
            }
        });
    }

    /**
     * 参加者を外す。区切りが空になったら区切りを消し、その日に区切りが1つも無くなれば開催日も消す
     * （特別回の管理画面の「この特別回を削除」と同じ考え方）。
     */
    public function removeMember(ArchiveSection $section, int $memberId): void
    {
        DB::transaction(function () use ($section, $memberId) {
            $section->members()->detach($memberId);
            $this->deleteSectionIfEmpty($section);
        });
    }

    /**
     * 動画URLから配信日を決める。YouTubeの動画だけ（まとめてvideos.list、50本で1ユニット）。
     *
     * @param  array<int, ?string>  $urls
     * @return array<int, string> 入力の添字 => 配信日（Y-m-d）。分からないものは入れない
     */
    public function resolveDates(array $urls): array
    {
        $ids = [];
        foreach ($urls as $i => $url) {
            $id = $url ? $this->youtube->extractYouTubeVideoId($url) : null;
            if ($id) {
                $ids[$i] = $id;
            }
        }
        if (!$ids) {
            return [];
        }

        $startedAt = $this->youtube->fetchVideosByUrls(array_values(array_intersect_key($urls, $ids)))
            ->keyBy('video_id')
            ->map(fn (array $video) => $video['published_at']);

        $dates = [];
        foreach ($ids as $i => $id) {
            if (isset($startedAt[$id])) {
                $dates[$i] = self::streamDate(Carbon::parse($startedAt[$id]));
            }
        }

        return $dates;
    }

    public static function streamDate(Carbon $startedAt): string
    {
        $local = $startedAt->copy()->timezone(config('app.timezone', 'Asia/Tokyo'));
        if ($local->hour < self::DAY_BOUNDARY_HOUR) {
            $local->subDay();
        }

        return $local->toDateString();
    }

    /**
     * まとめの、その日の区切り。企画名があればその企画、無ければ企画名の無い区切りを探す。
     * DBの比較は「ハ」と「バ」などを同じとみなすことがあるので、企画名はPHPで比べる。
     */
    private function findSection(SpecialSeries $series, string $date, ?string $program = null): ?ArchiveSection
    {
        return ArchiveSection::query()
            ->where('section_type', 'special')
            ->where('special_series_id', $series->id)
            ->whereHas('onedayarchive', fn ($q) => $q->whereDate('event_date', $date))
            ->orderBy('id')
            ->get()
            ->first(fn (ArchiveSection $section) => $section->programName() === $program);
    }

    /**
     * 特別回の区切りに参加者を足す。登録済みの人は、URLが空（印も無い）のときだけURLを入れ、ほかは変えない（設計書11.2）。
     *
     * @param  array<int, ?string>  $urls  メンバーID => 動画URL（無ければ null）
     */
    public function addKeepingExisting(ArchiveSection $section, array $urls): void
    {
        $existing = $section->members()->get()->keyBy('id');

        foreach ($urls as $memberId => $url) {
            $url = trim((string) $url);
            $pivot = $existing->get($memberId)?->pivot;

            if (!$pivot) {
                $section->members()->attach($memberId, ['video_url' => $url !== '' ? $url : null]);
                continue;
            }

            $isEmpty = trim((string) $pivot->video_url) === '' && !$pivot->no_stream && !$pivot->url_expired && !$pivot->members_only;
            if ($url !== '' && $isEmpty) {
                $section->members()->updateExistingPivot($memberId, [
                    'video_url' => $url,
                    'needs_review' => false,
                    'review_reason' => null,
                ]);
            }
        }
    }

    /** まとめの、その日の区切り（企画名があればその企画の区切り）。無ければ作る。ゲームは企画を新しく作るときだけ使う */
    public function sectionFor(SpecialSeries $series, string $date, ?string $program = null, string $programGame = ''): ArchiveSection
    {
        if ($section = $this->findSection($series, $date, $program)) {
            return $section;
        }

        $archive = Onedayarchive::whereDate('event_date', $date)->first()
            ?? Onedayarchive::create([
                'event_date' => $date,
                'official_title' => '',
                'official_video_url' => '',
                'thumbnail_url' => '',
                'description' => '',
            ]);

        return ArchiveSection::create([
            'onedayarchive_id' => $archive->id,
            'section_type' => 'special',
            'special_series_id' => $series->id,
            'section_title' => $program ?? ArchiveSection::SPECIAL_TITLE,
            'game_genre' => $program === null ? $series->game_genre : $programGame,
            'tournament_name' => $series->name,
        ]);
    }

    private function deleteSectionIfEmpty(ArchiveSection $section): void
    {
        if ($section->members()->exists()) {
            return;
        }

        $archive = $section->onedayarchive;
        $section->delete();

        // 公式配信・公式編集動画が入っている日は、区切りが無くなっても開催日を残す
        if ($archive
            && $archive->sections()->doesntExist()
            && blank($archive->official_video_url)
            && blank($archive->official_edited_video_url)) {
            $archive->delete();
        }
    }
}
