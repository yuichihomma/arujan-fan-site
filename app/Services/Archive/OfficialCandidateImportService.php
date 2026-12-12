<?php

namespace App\Services\Archive;

use App\Models\OfficialVideoCandidate;
use App\Models\Onedayarchive;
use Carbon\Carbon;
use RuntimeException;

/**
 * Goの収集ツールが保存した公式チャンネルの動画（data-official/raw/<チャンネルID>.json）を、
 * 公式編集動画の候補（official_video_candidates）に取り込む（設計書11.9）。YouTube APIは呼ばない。
 */
class OfficialCandidateImportService
{
    private const TIMEZONE = 'Asia/Tokyo';
    private const SHORT_MAX_SECONDS = 180; // 旧の isShortsVideo() と同じ

    /**
     * @return array{created:int, updated:int, skipped:int, auto_approved:int}
     */
    public function import(string $path, ?string $from = null, bool $dryRun = false): array
    {
        if (!is_file($path)) {
            throw new RuntimeException("ファイルがありません: {$path}");
        }
        $archive = json_decode((string) file_get_contents($path), true);
        if (!is_array($archive) || !isset($archive['videos']) || !is_array($archive['videos'])) {
            throw new RuntimeException("収集ツールの保存ファイルの形ではありません: {$path}");
        }

        $result = ['created' => 0, 'updated' => 0, 'skipped' => 0, 'auto_approved' => 0];

        foreach ($archive['videos'] as $video) {
            $row = $this->toRow($video);
            if ($row === null || ($from !== null && $row['candidate_date'] < $from)) {
                $result['skipped']++;
                continue;
            }

            // 同じ動画は中身を更新するが、判定（status・decided_at）は消さない（fillable に入れていない）
            $candidate = OfficialVideoCandidate::firstOrNew(['video_id' => $row['video_id']]);
            $result[$candidate->exists ? 'updated' : 'created']++;
            if (!$dryRun) {
                $candidate->fill($row)->save();
            }
        }

        if (!$dryRun) {
            $result['auto_approved'] = self::approveAlreadyFilled();
        }

        return $result;
    }

    /**
     * 公式編集動画の欄にすでに同じ動画が入っている日の未判定の候補を、承認にする（設計書11.9）。
     * 欄に別の動画が入っている日の候補は未判定のまま残す。$date を渡すとその日だけ見る。
     *
     * @return int 承認にした件数
     */
    public static function approveAlreadyFilled(?string $date = null): int
    {
        $query = OfficialVideoCandidate::where('status', OfficialVideoCandidate::STATUS_PENDING);
        if ($date !== null) {
            $query->whereDate('candidate_date', $date);
        }
        $candidates = $query->get();
        if ($candidates->isEmpty()) {
            return 0;
        }

        $urlsByDate = Onedayarchive::whereIn('event_date', $candidates->map(fn ($c) => $c->candidate_date->toDateString())->unique()->all())
            ->pluck('official_edited_video_url', 'event_date')
            ->mapWithKeys(fn ($url, $eventDate) => [Carbon::parse($eventDate)->toDateString() => (string) $url]);

        $approved = 0;
        foreach ($candidates as $candidate) {
            $url = $urlsByDate->get($candidate->candidate_date->toDateString(), '');
            if ($url !== '' && str_contains($url, $candidate->video_id)) {
                $candidate->status = OfficialVideoCandidate::STATUS_APPROVED;
                $candidate->decided_at = now();
                $candidate->save();
                $approved++;
            }
        }

        return $approved;
    }

    /** 候補にしない動画（詳細が無い・非公開/削除済み・ショート）は null。 */
    public function toRow(array $video): ?array
    {
        if (empty($video['id']) || empty($video['published_at']) || empty($video['details_fetched']) || !empty($video['unavailable'])) {
            return null;
        }

        $seconds = self::durationSeconds($video['duration'] ?? '');
        if (self::isShort($video, $seconds)) {
            return null;
        }

        $published = Carbon::parse($video['published_at'])->timezone(self::TIMEZONE);
        $title = trim((string) ($video['title'] ?? ''));

        return [
            'video_id' => $video['id'],
            'candidate_date' => $published->toDateString(),
            'published_at' => $published,
            'title' => mb_strlen($title) > 255 ? mb_substr($title, 0, 252) . '...' : $title,
            'video_url' => 'https://www.youtube.com/watch?v=' . $video['id'],
            'duration_seconds' => $seconds,
            // 生配信とプレミア公開は YouTube のデータで区別できないので、まとめて印を付ける
            'is_live' => !empty($video['actual_start']),
        ];
    }

    public static function isShort(array $video, ?int $seconds): bool
    {
        $title = mb_strtolower((string) ($video['title'] ?? ''));
        $description = mb_strtolower((string) ($video['description'] ?? ''));

        return str_contains($title, '#shorts')
            || str_contains($title, 'youtube shorts')
            || str_contains($description, '#shorts')
            || ($seconds !== null && $seconds <= self::SHORT_MAX_SECONDS);
    }

    public static function durationSeconds(string $iso): ?int
    {
        if (!preg_match('/^P(?:(\d+)D)?(?:T(?:(\d+)H)?(?:(\d+)M)?(?:(\d+)S)?)?$/', $iso, $m) || $iso === 'P') {
            return null;
        }

        return ((int) ($m[1] ?? 0)) * 86400 + ((int) ($m[2] ?? 0)) * 3600 + ((int) ($m[3] ?? 0)) * 60 + ((int) ($m[4] ?? 0));
    }
}
