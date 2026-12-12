<?php

namespace App\Services\Archive;

use App\Models\Member;
use Carbon\Carbon;
use RuntimeException;

/**
 * ツイキャスの録画を、YouTubeの候補と同じ判定案（propose.py）に通せる形で書き出す（設計書11.10）。
 * - <dir>/raw/tc-<メンバーID>.json: Goの収集ツールの保存ファイルと同じ形。「アルジャン」が無い録画も含む（判定案の材料）
 * - <dir>/candidates.csv: 「アルジャン」を含む録画だけ。Goの候補CSVと同じ列＋「サムネイル」
 */
class TwitcastingCandidateExportService
{
    public function __construct(private readonly TwitcastingArchiveFetcher $fetcher)
    {
    }

    /**
     * @return array{members:int, recordings:int, candidates:int}
     */
    public function export(string $dir, Carbon $from): array
    {
        $rawDir = $dir . '/raw';
        if (!is_dir($rawDir) && !mkdir($rawDir, 0777, true) && !is_dir($rawDir)) {
            throw new RuntimeException("フォルダを作れません: {$rawDir}");
        }
        foreach (glob($rawDir . '/tc-*.json') ?: [] as $old) {
            unlink($old);
        }

        $members = Member::orderBy('id')->get()->filter(fn (Member $m) => $this->fetcher->supports($m));
        $rows = [];
        $recordings = 0;
        $to = Carbon::now(config('app.timezone', 'Asia/Tokyo'));

        foreach ($members as $member) {
            // 「アルジャン」の有無に関係なく全部取る（無い録画も、他の人の参加者欄から候補に足すため）
            $videos = $this->fetcher->fetchCandidates($member, $from, $to, requireArujanTag: false);
            $recordings += $videos->count();

            $raw = [
                'channel_id' => 'tc-' . $member->id,
                'member_name' => $member->name,
                'videos' => $videos->map(function (array $v) {
                    $start = $v['published_at']->copy()->utc()->format('Y-m-d\TH:i:s\Z');

                    return [
                        'id' => 'tc:' . $v['video_id'],
                        'url' => $v['url'],
                        'title' => $v['title'],
                        // ツイキャスはタイトルに参加者の名前を並べることが多いので、タイトルも「概要欄」に含める
                        'description' => trim($v['title'] . "\n" . $v['description']),
                        'published_at' => $start,
                        'actual_start' => $start,
                        'duration' => 'PT' . (int) ($v['duration_seconds'] ?? 0) . 'S',
                        'details_fetched' => true,
                        'thumbnail' => $v['thumbnail'] ?? '',
                    ];
                })->values()->all(),
            ];
            file_put_contents($rawDir . '/tc-' . $member->id . '.json', json_encode($raw, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_PRETTY_PRINT));

            foreach ($videos as $v) {
                $matched = $this->matchedIn($v);
                if ($matched === null) {
                    continue;
                }
                $start = $v['published_at']->copy()->timezone('Asia/Tokyo');
                $eventDate = ($start->hour < 8 ? $start->copy()->subDay() : $start)->toDateString();
                if ($eventDate < $from->toDateString()) {
                    continue;
                }
                $seconds = (int) ($v['duration_seconds'] ?? 0);
                $rows[] = [
                    $eventDate,
                    $start->format('Y-m-d H:i'),
                    $member->name,
                    $matched,
                    '配信',
                    $seconds > 0 ? sprintf('%d:%02d:%02d', intdiv($seconds, 3600), intdiv($seconds % 3600, 60), $seconds % 60) : '',
                    $v['title'],
                    $v['url'],
                    '',
                    '',
                    $v['thumbnail'] ?? '',
                ];
            }
        }

        $handle = fopen($dir . '/candidates.csv', 'w');
        fwrite($handle, "\xEF\xBB\xBF");
        fputcsv($handle, ['推定配信日', '開始(JST)', 'メンバー', '一致箇所', '種別', '長さ', 'タイトル', 'URL', '判定', '配信枠', 'サムネイル'], escape: '');
        foreach ($rows as $row) {
            fputcsv($handle, $row, escape: '');
        }
        fclose($handle);

        return ['members' => $members->count(), 'recordings' => $recordings, 'candidates' => count($rows)];
    }

    /** 今の「配信アーカイブ取得」と同じ決まり（定型文を除いて「アルジャン」を探す）。無ければ null。 */
    private function matchedIn(array $v): ?string
    {
        if (str_contains($v['title'] ?? '', 'アルジャン')) {
            return 'タイトル';
        }

        return str_contains(DescriptionBoilerplateStripper::strip($v['description'] ?? ''), 'アルジャン') ? '概要欄' : null;
    }
}
