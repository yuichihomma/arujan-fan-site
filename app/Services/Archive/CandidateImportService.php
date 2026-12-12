<?php

namespace App\Services\Archive;

use App\Models\ArchiveCandidate;
use App\Models\Member;
use RuntimeException;

/**
 * 判定案CSV（Goの収集ツール＋判定案スクリプトの出力）を archive_candidates に取り込む（設計書11.1）。
 * 同じ動画IDは中身を更新し、人の判定（status・decided_at）は消さない。
 */
class CandidateImportService
{
    private const SECTION_TYPES = [
        '0次会' => 'pre',
        '1次会' => 'primary',
        '2次会' => 'secondary',
        '3次会' => 'third',
        '4次会' => 'fourth',
        '特別回' => 'special',
    ];

    private const REQUIRED_COLUMNS = ['推定配信日', '開始(JST)', 'メンバー', 'タイトル', 'URL', '判定案', '推定配信枠', '推定参加者'];

    /**
     * @return array{created:int, updated:int, skipped_unknown_member:array<string,int>, unknown_participants:array<string,int>}
     */
    public function import(string $path, bool $dryRun = false): array
    {
        $handle = @fopen($path, 'r');
        if ($handle === false) {
            throw new RuntimeException("ファイルを開けません: {$path}");
        }

        try {
            $header = fgetcsv($handle, escape: '');
            if ($header === false) {
                throw new RuntimeException('CSVが空です');
            }
            $header[0] = preg_replace('/^\xEF\xBB\xBF/', '', $header[0]);
            $col = array_flip($header);
            foreach (self::REQUIRED_COLUMNS as $name) {
                if (!isset($col[$name])) {
                    throw new RuntimeException("CSVに「{$name}」列がありません");
                }
            }

            $memberIds = Member::pluck('id', 'name')->all();
            $result = ['created' => 0, 'updated' => 0, 'skipped_unknown_member' => [], 'unknown_participants' => []];

            while (($row = fgetcsv($handle, escape: '')) !== false) {
                $get = fn (string $name) => trim((string) ($row[$col[$name] ?? -1] ?? ''));

                $videoId = $this->videoId($get('URL'));
                if ($videoId === null) {
                    continue;
                }

                $memberName = $get('メンバー');
                if (!isset($memberIds[$memberName])) {
                    $result['skipped_unknown_member'][$memberName] = ($result['skipped_unknown_member'][$memberName] ?? 0) + 1;
                    continue;
                }

                $participantIds = [];
                $unknown = [];
                foreach (preg_split('/[、,]/u', $get('推定参加者')) as $name) {
                    $name = trim($name);
                    if ($name === '') {
                        continue;
                    }
                    if (isset($memberIds[$name])) {
                        $participantIds[] = $memberIds[$name];
                    } else {
                        $unknown[] = $name;
                        $result['unknown_participants'][$name] = ($result['unknown_participants'][$name] ?? 0) + 1;
                    }
                }

                // 「外した参加者」列（判定案が別の組とみなした人）は、古いCSVには無いので無くてもよい
                $excludedIds = [];
                foreach (preg_split('/[、,]/u', isset($col['外した参加者']) ? $get('外した参加者') : '') as $name) {
                    $name = trim($name);
                    if ($name !== '' && isset($memberIds[$name])) {
                        $excludedIds[] = $memberIds[$name];
                    }
                }

                $attributes = [
                    'event_date' => $get('推定配信日'),
                    'section_type' => self::SECTION_TYPES[$get('推定配信枠')] ?? null,
                    'member_id' => $memberIds[$memberName],
                    'started_at' => $get('開始(JST)') ?: null,
                    'duration' => $get('長さ') ?: null,
                    'title' => mb_substr($get('タイトル'), 0, 512),
                    'video_url' => $get('URL'),
                    // 「サムネイル」列はツイキャスの候補だけ（設計書11.10）。古いCSVには無い
                    'thumbnail_url' => isset($col['サムネイル']) ? ($get('サムネイル') ?: null) : null,
                    'matched_in' => $get('一致箇所') ?: null,
                    'proposal' => $get('判定案') ?: null,
                    'flags' => $get('要確認の理由') ?: null,
                    'reasons' => $get('根拠') ?: null,
                    'participant_member_ids' => array_values(array_unique($participantIds)),
                    'excluded_member_ids' => array_values(array_unique(array_diff($excludedIds, $participantIds))),
                    'unknown_participants' => $unknown ? implode('、', $unknown) : null,
                ];

                $candidate = ArchiveCandidate::firstOrNew(['video_id' => $videoId]);
                $exists = $candidate->exists;
                $candidate->fill($attributes);
                if (!$dryRun) {
                    $candidate->save();
                }
                $result[$exists ? 'updated' : 'created']++;
            }

            return $result;
        } finally {
            fclose($handle);
        }
    }

    /**
     * YouTubeは動画ID、ツイキャスは「tc:」を付けた録画ID（設計書11.10。YouTubeのIDと重ならないように）。
     */
    public static function videoIdFromUrl(string $url): ?string
    {
        if (preg_match('#twitcasting\.tv/[^/]+/movie/(\d+)#', $url, $m)) {
            return 'tc:' . $m[1];
        }

        return self::youtubeVideoId($url);
    }

    private function videoId(string $url): ?string
    {
        return self::videoIdFromUrl($url);
    }

    private static function youtubeVideoId(string $url): ?string
    {
        $query = parse_url($url, PHP_URL_QUERY);
        if (!is_string($query)) {
            return null;
        }
        parse_str($query, $params);
        $id = $params['v'] ?? null;

        return is_string($id) && preg_match('/^[A-Za-z0-9_-]{6,32}$/', $id) ? $id : null;
    }
}
