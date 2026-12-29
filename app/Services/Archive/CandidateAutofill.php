<?php

namespace App\Services\Archive;

use App\Models\ArchiveCandidate;
use App\Models\Game;
use App\Models\Onedayarchive;
use App\Services\GameGenreInferenceService;

/**
 * 日別編集画面を開いた時点で「フォームに入れた」状態にしておく、確かな候補（設計書11.17・11.18）。
 * 確定データ（DB）には書かない。人が画面で見て「保存」を押したときに、確定・承認になる。
 */
class CandidateAutofill
{
    private const SECTION_TYPES = ['pre', 'primary', 'secondary', 'third', 'fourth'];

    /** 区切りがまだ無い枠に入れるのに必要な、条件に合う候補の人数（設計書11.18） */
    private const MIN_MEMBERS_WITHOUT_SECTION = 2;

    public function __construct(private readonly GameGenreInferenceService $gameGenreInference)
    {
    }

    /**
     * 区切りの種類 => [['candidate_id', 'id'（メンバーID）, 'name', 'video_url', 'title'], ...]
     *
     * 条件（全部を満たすもの）:
     * - 未判定で、判定案が「アルジャン」、タイトルに「アルジャン」がある
     * - 推定枠が0次会〜4次会
     * - 本人がその区切りにまだ登録されていない
     * - 同じ区切り・同じ本人の候補（却下以外）が1件だけ（2件以上は人がポップアップで選ぶ）
     * - その枠の区切りがまだ無いときは、上の条件に合う人が2人以上（設計書11.18）。
     *   「配信なし」の日と、特別回が登録済みの日には入れない
     * - その枠が2つ以上の組に分かれていない（設計書11.24）
     */
    public function forDate(string $date): array
    {
        $archive = Onedayarchive::with('sections.members')->whereDate('event_date', $date)->first();
        $sections = ($archive?->sections ?? collect())
            ->whereIn('section_type', self::SECTION_TYPES)
            ->keyBy('section_type');
        $types = $this->allowsNewSections($archive) ? self::SECTION_TYPES : $sections->keys()->all();
        // 組が分かれている枠は、どの組の人かを題名だけでは決めきれないので入れない（設計書11.24）
        $types = array_values(array_filter($types, fn (string $type) => !$archive?->isSplit($type)));
        if (!$types) {
            return [];
        }

        $candidates = ArchiveCandidate::with('member')
            ->whereDate('event_date', $date)
            ->whereIn('section_type', $types)
            ->where('status', '!=', ArchiveCandidate::STATUS_REJECTED)
            ->orderBy('started_at')
            ->get();

        $result = [];
        foreach ($candidates->groupBy(fn ($c) => $c->section_type . ':' . $c->member_id) as $group) {
            if ($group->count() !== 1) {
                continue;
            }
            $candidate = $group->first();
            if ($candidate->status !== ArchiveCandidate::STATUS_PENDING
                || $candidate->proposal !== 'アルジャン'
                || !str_contains($candidate->title, 'アルジャン')
                || !$candidate->member) {
                continue;
            }
            if ($sections->get($candidate->section_type)?->members->contains('id', $candidate->member_id)) {
                continue;
            }

            $result[$candidate->section_type][] = [
                'candidate_id' => $candidate->id,
                'id' => (string) $candidate->member_id,
                'name' => $candidate->member->name,
                'video_url' => $candidate->video_url,
                'title' => $candidate->title,
            ];
        }

        return array_filter(
            $result,
            fn (array $items, string $type) => $sections->has($type) || count($items) >= self::MIN_MEMBERS_WITHOUT_SECTION,
            ARRAY_FILTER_USE_BOTH
        );
    }

    /**
     * forDate() で入れた候補のタイトルから推定した、区切りごとのゲーム（設計書11.18）。区切りの種類 => ゲーム名。
     * ゲームがすでに入っている区切りは、画面側で上書きしない。
     *
     * 入れるのは、入れた候補の半分以上のタイトルが同じゲームで、同数のゲームがほかに無く、「ゲーム」に登録済みのときだけ。
     */
    public function gamesFor(array $autofill): array
    {
        $games = [];
        foreach ($autofill as $type => $items) {
            $counts = collect($items)
                ->map(fn (array $item) => $this->gameGenreInference->singleGameInTitle($item['title']))
                ->filter()
                ->countBy()
                ->sortDesc();
            $top = $counts->first();
            if (!$top || $top * 2 < count($items) || $counts->filter(fn (int $count) => $count === $top)->count() > 1) {
                continue;
            }
            $games[$type] = $counts->keys()->first();
        }

        $registered = Game::whereIn('name', array_values($games))->pluck('name')->all();

        return array_filter($games, fn (string $name) => in_array($name, $registered, true));
    }

    /**
     * 区切りがまだ無い枠にも入れてよい日か（設計書11.18）。
     * 「配信なし」の日は、保存すると「配信なし」が外れてしまう。特別回の日は、特別回の候補も
     * 開始時刻から「1次会」などと推定されているので、通常の枠に入れてしまう。
     */
    private function allowsNewSections(?Onedayarchive $archive): bool
    {
        if (!$archive) {
            return true;
        }

        return !$archive->no_stream
            && !$archive->sections->contains(fn ($section) => $section->section_type === 'special' && $section->members->isNotEmpty());
    }
}
