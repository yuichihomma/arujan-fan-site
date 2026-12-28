<?php

namespace App\Services\Archive;

use App\Models\OfficialVideoCandidate;
use App\Models\Onedayarchive;
use Carbon\Carbon;
use Illuminate\Support\Facades\DB;
use RuntimeException;
use Throwable;

/**
 * Goの収集ツールが保存した公式チャンネルの動画（data-official/raw/<チャンネルID>.json）を、
 * 公式編集動画の候補（official_video_candidates）に取り込む（設計書11.9）。YouTube APIは呼ばない。
 */
class OfficialCandidateImportService
{
    private const TIMEZONE = 'Asia/Tokyo';
    private const SHORT_MAX_SECONDS = 180; // 旧の isShortsVideo() と同じ
    private const PREMIERE_TOLERANCE_SECONDS = 120; // プレミア公開は、投稿日時が開始とほぼ同じになる

    /** 公式の欄（onedayarchives の列名の前半）と、画面での呼び名 */
    private const FIELD_EDITED = 'official_edited';
    private const FIELD_LIVE = 'official';
    public const FIELD_LABELS = [self::FIELD_EDITED => '公式編集動画', self::FIELD_LIVE => '公式配信'];

    /**
     * $dryRun のときも同じ処理をしてから全部取り消すので、件数は本番と同じになる。
     *
     * @return array{created:int, updated:int, skipped:int, auto_approved:int, auto_filled:list<array{date:string, field:string, title:string}>}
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

        DB::beginTransaction();
        try {
            $result = $this->importVideos($archive['videos'], $from);
        } catch (Throwable $exception) {
            DB::rollBack();
            throw $exception;
        }
        $dryRun ? DB::rollBack() : DB::commit();

        return $result;
    }

    private function importVideos(array $videos, ?string $from): array
    {
        $result = ['created' => 0, 'updated' => 0, 'skipped' => 0, 'auto_approved' => 0, 'auto_filled' => []];
        $targets = [];     // 動画ID => 入れ先。その日の本数を数えるので、$from より前の動画も入れておく
        $importedIds = [];

        foreach ($videos as $video) {
            $row = $this->toRow($video);
            if ($row !== null) {
                $targets[$row['video_id']] = self::targetFor($video, $row['candidate_date']);
            }
            if ($row === null || ($from !== null && $row['candidate_date'] < $from)) {
                $result['skipped']++;
                continue;
            }

            // 同じ動画は中身を更新するが、判定（status・decided_at）は消さない（fillable に入れていない）
            $candidate = OfficialVideoCandidate::firstOrNew(['video_id' => $row['video_id']]);
            $result[$candidate->exists ? 'updated' : 'created']++;
            $candidate->fill($row)->save();
            $importedIds[] = $row['video_id'];
        }

        $result['auto_approved'] = self::approveAlreadyFilled();
        $result['auto_filled'] = $this->fillEmptyFields($importedIds, $targets);

        return $result;
    }

    /**
     * 未判定の候補を、空いている公式の欄に入れて承認にする（設計書11.9「毎日の取り込みで、空いている公式の欄に自動で入れる」）。
     * その日の公式の動画が2本以上ある日・欄が埋まっている日・まだ終わっていない日の候補は、未判定のまま残す。
     *
     * @param  list<string>  $videoIds  今回取り込んだ動画ID
     * @param  array<string, array{date:string, field:?string}>  $targets
     * @return list<array{date:string, field:string, title:string}>
     */
    private function fillEmptyFields(array $videoIds, array $targets): array
    {
        $rejected = OfficialVideoCandidate::where('status', OfficialVideoCandidate::STATUS_REJECTED)->pluck('video_id')->all();
        $countByDate = array_count_values(array_column(array_diff_key($targets, array_flip($rejected)), 'date'));
        $today = now(self::TIMEZONE)->toDateString();

        $filled = [];
        $candidates = OfficialVideoCandidate::where('status', OfficialVideoCandidate::STATUS_PENDING)
            ->whereIn('video_id', $videoIds)
            ->orderBy('published_at')
            ->get();
        foreach ($candidates as $candidate) {
            ['date' => $date, 'field' => $field] = $targets[$candidate->video_id];
            if ($field === null || $date >= $today || $countByDate[$date] !== 1) {
                continue;
            }

            $archive = Onedayarchive::whereDate('event_date', $date)->first() ?? new Onedayarchive([
                // 日別編集画面で新しい日を開いたときと同じ初期値
                'event_date' => $date, 'official_title' => '', 'official_video_url' => '', 'thumbnail_url' => '', 'description' => '',
            ]);
            // 「なし」は、日別編集画面の保存で空の欄に入る文字（人が書いたものではない）
            if (filled($archive->{"{$field}_video_url"}) || !in_array(trim((string) $archive->{"{$field}_title"}), ['', 'なし'], true)) {
                continue;
            }

            $archive->{"{$field}_title"} = $candidate->title;
            $archive->{"{$field}_video_url"} = $candidate->video_url;
            $archive->save();

            $candidate->status = OfficialVideoCandidate::STATUS_APPROVED;
            $candidate->decided_at = now();
            $candidate->save();
            $filled[] = ['date' => $date, 'field' => self::FIELD_LABELS[$field], 'title' => $candidate->title];
        }

        return $filled;
    }

    /**
     * 動画の入れ先。編集動画・プレミア公開は投稿された日の公式編集動画、生配信は始めた日の公式配信。
     * 生配信は終わった後に投稿日時が付き、プレミア公開は始まりに付く。どちらとも言えないもの・終わっていないものは field を null にする。
     *
     * @return array{date:string, field:?string}
     */
    public static function targetFor(array $video, string $publishedDate): array
    {
        $unknown = ['date' => $publishedDate, 'field' => null];
        if (empty($video['actual_start'])) {
            return empty($video['scheduled_start']) ? ['date' => $publishedDate, 'field' => self::FIELD_EDITED] : $unknown;
        }
        if (empty($video['actual_end'])) {
            return $unknown;
        }

        $published = Carbon::parse($video['published_at']);
        $start = Carbon::parse($video['actual_start']);
        if ($published->greaterThanOrEqualTo(Carbon::parse($video['actual_end']))) {
            return ['date' => $start->timezone(self::TIMEZONE)->toDateString(), 'field' => self::FIELD_LIVE];
        }
        if (abs($published->getTimestamp() - $start->getTimestamp()) <= self::PREMIERE_TOLERANCE_SECONDS) {
            return ['date' => $publishedDate, 'field' => self::FIELD_EDITED];
        }

        return $unknown;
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
            // 生配信とプレミア公開の両方に付く印（見分けるのは targetFor()）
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
