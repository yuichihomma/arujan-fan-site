<?php

namespace App\Services\Archive;

use App\Models\ArchiveCandidate;
use App\Models\Onedayarchive;

/**
 * 日別編集画面を開いた時点で「フォームに入れた」状態にしておく、確かな候補（設計書11.17）。
 * 確定データ（DB）には書かない。人が画面で見て「保存」を押したときに、確定・承認になる。
 */
class CandidateAutofill
{
    private const SECTION_TYPES = ['pre', 'primary', 'secondary', 'third', 'fourth'];

    /**
     * 区切りの種類 => [['candidate_id', 'id'（メンバーID）, 'name', 'video_url', 'title'], ...]
     *
     * 条件（全部を満たすもの）:
     * - 未判定で、判定案が「アルジャン」、タイトルに「アルジャン」がある
     * - 推定枠が0次会〜4次会で、その日・その枠の区切りが旧DBにある（区切りは自動で作らない）
     * - 本人がその区切りにまだ登録されていない
     * - 同じ区切り・同じ本人の候補（却下以外）が1件だけ（2件以上は人がポップアップで選ぶ）
     */
    public function forDate(string $date): array
    {
        $archive = Onedayarchive::with('sections.members')->whereDate('event_date', $date)->first();
        if (!$archive) {
            return [];
        }

        $sections = $archive->sections
            ->whereIn('section_type', self::SECTION_TYPES)
            ->keyBy('section_type');
        if ($sections->isEmpty()) {
            return [];
        }

        $candidates = ArchiveCandidate::with('member')
            ->whereDate('event_date', $date)
            ->whereIn('section_type', $sections->keys())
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
            if ($sections[$candidate->section_type]->members->contains('id', $candidate->member_id)) {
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

        return $result;
    }
}
