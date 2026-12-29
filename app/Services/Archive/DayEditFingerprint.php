<?php

namespace App\Services\Archive;

use App\Models\ArchiveSection;
use App\Models\Onedayarchive;

/**
 * 日別編集画面で保存される内容の「しるし」。
 * 画面を開いたあとに登録が変わっていたら、古い内容で上書きしないために使う（設計書11.20）。
 */
class DayEditFingerprint
{
    private const SECTION_TYPES = ['pre', 'primary', 'secondary', 'third', 'fourth'];

    private const DAY_FIELDS = [
        'official_title',
        'official_video_url',
        'official_edited_title',
        'official_edited_video_url',
        'thumbnail_url',
        'description',
    ];

    public function forDate(string $date): string
    {
        // 画面を開いたときと保存のときで同じ値になるよう、毎回DBから読む
        return $this->of(Onedayarchive::with('sections.members')->where('event_date', $date)->first());
    }

    /** まだ何も登録されていない日のしるし */
    public function forEmptyDay(): string
    {
        return $this->of(null);
    }

    private function of(?Onedayarchive $archive): string
    {
        $state = ['no_stream' => (bool) $archive?->no_stream];

        foreach (self::DAY_FIELDS as $field) {
            $state[$field] = (string) $archive?->{$field};
        }

        foreach (self::SECTION_TYPES as $type) {
            $groups = $archive?->groupsOf($type) ?? collect();
            $state[$type] = $this->section($groups->first());

            // 2組目から（設計書11.24）。どの組が変わっても分かるように、枠のIDごとに入れる
            foreach ($groups->slice(1) as $section) {
                $state["{$type}-{$section->id}"] = $this->section($section);
            }
        }

        return sha1(json_encode($state, JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR));
    }

    private function section(?ArchiveSection $section): array
    {
        return [
            'genre' => (string) $section?->game_genre,
            'members' => $section
                ? $section->members->sortBy('id')->map(fn ($member) => [
                    $member->id,
                    (string) $member->pivot->video_url,
                    (bool) $member->pivot->no_stream,
                    (bool) $member->pivot->url_expired,
                    (bool) $member->pivot->members_only,
                ])->values()->all()
                : [],
        ];
    }
}
