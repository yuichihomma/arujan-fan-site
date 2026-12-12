<?php

namespace App\Services\Site;

use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\File;

/**
 * 公開サイト用のJSONを書き出す（設計書13.4・13.5）。
 *
 * - members.json: メンバー
 * - archives/YYYY-MM.json: 月ごとの開催日・区切り・参加者
 *
 * 公開しない項目（開催日の status、needs_review・review_reason、候補、欠席、コメント、メンバーの紹介文）は読まない。
 * 同じDBなら同じ中身になるよう、時刻などは入れず、並び順を固定する（git の差分を小さくするため）。
 */
class SiteExportService
{
    /** 区切りの並び順と表示名 */
    public const SECTION_LABELS = [
        'pre' => '0次会',
        'primary' => '1次会',
        'secondary' => '2次会',
        'third' => '3次会',
        'fourth' => '4次会',
        'special' => '特別回',
    ];

    private const JSON_FLAGS = JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR;

    /**
     * @return array{members: int, months: int, days: int, sections: int, participations: int}
     */
    public function export(string $dir): array
    {
        $members = $this->members();
        $months = $this->archivesByMonth();

        File::ensureDirectoryExists($dir);
        $this->writeJson($dir . '/members.json', $members);

        // 消えた月の古いファイルが残らないよう、archives/ は作り直す
        $archiveDir = $dir . '/archives';
        File::deleteDirectory($archiveDir);
        File::ensureDirectoryExists($archiveDir);
        foreach ($months as $month => $days) {
            $this->writeJson("{$archiveDir}/{$month}.json", ['month' => $month, 'days' => $days]);
        }

        $sections = $months->flatten(1)->sum(fn (array $day) => count($day['sections']));
        $participations = $months->flatten(1)->sum(
            fn (array $day) => collect($day['sections'])->sum(fn (array $s) => count($s['members']))
        );

        return [
            'members' => count($members),
            'months' => $months->count(),
            'days' => $months->sum(fn (array $days) => count($days)),
            'sections' => $sections,
            'participations' => $participations,
        ];
    }

    private function members(): array
    {
        return DB::table('members')->orderBy('id')->get()->map(fn ($m) => [
            'id' => (int) $m->id,
            'name' => $m->name,
            'avatar' => $this->blankToNull($m->avatar),
            'links' => array_values(array_filter([
                $this->link('YouTube', $m->youtube_url),
                $this->link('YouTube（アルジャン用）', $m->arujan_youtube_url),
                $this->link('X', $m->x_url),
                $this->link('Twitch', $m->twitch_url),
                $this->link($this->blankToNull($m->other_platform) ?? 'その他', $m->other_url),
            ])),
        ])->all();
    }

    /**
     * @return Collection<string, array<int, array>> 月（YYYY-MM）→ その月の開催日（日付の古い順）
     */
    private function archivesByMonth(): Collection
    {
        $days = DB::table('onedayarchives')->orderBy('event_date')->get();

        $sections = DB::table('archive_sections')
            ->whereIn('onedayarchive_id', $days->pluck('id'))
            ->orderBy('id')
            ->get()
            ->groupBy('onedayarchive_id');

        $participants = DB::table('archive_section_member')
            ->whereIn('archive_section_id', $sections->flatten(1)->pluck('id'))
            ->orderBy('member_id')
            ->get()
            ->groupBy('archive_section_id');

        $order = array_flip(array_keys(self::SECTION_LABELS));
        $series = $this->seriesWithDates($days, $sections, $participants);

        return $days->map(function ($day) use ($sections, $participants, $order, $series) {
            $daySections = ($sections[$day->id] ?? collect())
                ->filter(fn ($s) => isset($order[$s->section_type]))
                ->sortBy(fn ($s) => $order[$s->section_type])
                ->map(fn ($s) => $this->section($s, $participants[$s->id] ?? collect(), $series))
                // 参加者もゲーム名も大会名も無い区切りは、空の入れ物なので出さない
                ->filter(fn (array $s) => $s['members'] !== [] || $s['game'] !== null || $s['tournament'] !== null)
                ->values()
                ->all();

            return [
                'date' => substr((string) $day->event_date, 0, 10),
                'no_stream' => (bool) $day->no_stream,
                'official' => $this->video($day->official_title, $day->official_video_url),
                'official_edited' => $this->video($day->official_edited_title, $day->official_edited_video_url),
                'sections' => $daySections,
            ];
        })->groupBy(fn (array $day) => substr($day['date'], 0, 7))
            ->map(fn (Collection $days) => $days->values()->all());
    }

    /**
     * 日付をまたぐ特別回のまとめ（設計書11.11）。まとめID → 名前と、参加者のいる日付（古い順）。
     *
     * @return array<int, array{name: string, dates: array<int, string>}>
     */
    private function seriesWithDates(Collection $days, Collection $sections, Collection $participants): array
    {
        $dateOf = $days->mapWithKeys(fn ($day) => [$day->id => substr((string) $day->event_date, 0, 10)]);
        $names = DB::table('special_series')->pluck('name', 'id');

        return $sections->flatten(1)
            ->filter(fn ($s) => $s->special_series_id !== null && ($participants[$s->id] ?? collect())->isNotEmpty())
            ->groupBy('special_series_id')
            ->map(fn (Collection $list, $id) => [
                'name' => $names[$id] ?? '',
                'dates' => $list->map(fn ($s) => $dateOf[$s->onedayarchive_id])->unique()->sort()->values()->all(),
            ])
            ->all();
    }

    private function section(object $s, Collection $participants, array $series = []): array
    {
        $label = self::SECTION_LABELS[$s->section_type];
        $title = $this->blankToNull($s->section_title);

        return [
            'type' => $s->section_type,
            'label' => $label,
            'game' => $this->blankToNull($s->game_genre),
            'tournament' => $this->blankToNull($s->tournament_name),
            // ほとんどは区切りの表示名と同じ（「1次会」など）なので、違うときだけ出す
            'title' => $title === $label ? null : $title,
            // 日付をまたぐ特別回のまとめ（設計書11.11）。dates は同じまとめの、参加者のいる全部の日付
            'series' => $s->special_series_id !== null && isset($series[$s->special_series_id])
                ? ['id' => (int) $s->special_series_id] + $series[$s->special_series_id]
                : null,
            'members' => $participants->map(fn ($p) => [
                'id' => (int) $p->member_id,
                'video_url' => $this->blankToNull($p->video_url),
                'no_stream' => (bool) $p->no_stream,
                'members_only' => (bool) $p->members_only,
                'url_expired' => (bool) $p->url_expired,
            ])->values()->all(),
        ];
    }

    private function video(?string $title, ?string $url): ?array
    {
        $title = $this->blankToNull($title);
        $url = $this->blankToNull($url);

        // 管理画面では「公式配信は無かった」をタイトル「なし」で表している（267日）。URLも無ければ、出さない
        if ($url === null && $title === 'なし') {
            return null;
        }

        return $title === null && $url === null ? null : ['title' => $title, 'url' => $url];
    }

    private function link(string $label, ?string $url): ?array
    {
        $url = $this->blankToNull($url);

        return $url === null ? null : ['label' => $label, 'url' => $url];
    }

    private function blankToNull(?string $value): ?string
    {
        $value = $value === null ? null : trim($value);

        return $value === '' ? null : $value;
    }

    private function writeJson(string $path, array $data): void
    {
        File::put($path, json_encode($data, self::JSON_FLAGS) . "\n");
    }
}
