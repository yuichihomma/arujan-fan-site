<?php

namespace App\Services\Archive;

use App\Models\ArchiveCandidate;
use App\Models\Member;

/**
 * 候補ポップアップ（設計書11.2・11.5）に渡す、ある日の候補の一覧。
 * 日別編集画面と特別回の管理画面の両方で使う。取り込み済みの archive_candidates だけを読む（YouTube APIは呼ばない）。
 */
class CandidatePresenter
{
    /**
     * その日の候補を開始時刻順に返す。却下したものも含む（ポップアップの「却下した候補」に出すため）。
     */
    public function forDate(string $date): array
    {
        $candidates = ArchiveCandidate::with('member')
            ->where('event_date', $date)
            ->orderBy('started_at')
            ->get();

        $memberNames = Member::whereIn('id', $candidates->pluck('participant_member_ids')
                ->merge($candidates->pluck('excluded_member_ids'))->flatten()->unique()->filter())
            ->pluck('name', 'id');

        return $candidates->map(fn (ArchiveCandidate $candidate) => [
            'id' => $candidate->id,
            'video_id' => $candidate->video_id,
            'video_url' => $candidate->video_url,
            // ツイキャスの候補（設計書11.10）は、サムネイルをYouTubeの動画IDから作れないので保存した値を使う
            'platform' => str_starts_with($candidate->video_id, 'tc:') ? 'twitcasting' : 'youtube',
            'thumbnail_url' => $candidate->thumbnail_url,
            'title' => $candidate->title,
            'member' => ['id' => $candidate->member_id, 'name' => $candidate->member?->name ?? ''],
            'started_at' => $candidate->started_at?->format('H:i'),
            'duration' => $candidate->duration,
            'section_type' => $candidate->section_type,
            'proposal' => $candidate->proposal,
            'flags' => $candidate->flags,
            'reasons' => $candidate->reasons,
            'participants' => collect($candidate->participant_member_ids ?? [])
                ->filter(fn ($id) => $id !== $candidate->member_id && $memberNames->has($id))
                ->map(fn ($id) => ['id' => $id, 'name' => $memberNames[$id]])
                ->values()
                ->all(),
            // 別の組とみなして外した人。ポップアップでは取り消し線で出し、押せば入れられる
            'excluded' => collect($candidate->excluded_member_ids ?? [])
                ->filter(fn ($id) => $id !== $candidate->member_id && $memberNames->has($id))
                ->map(fn ($id) => ['id' => $id, 'name' => $memberNames[$id]])
                ->values()
                ->all(),
            'status' => $candidate->status,
            'status_label' => ArchiveCandidate::STATUS_LABELS[$candidate->status] ?? $candidate->status,
        ])->all();
    }
}
