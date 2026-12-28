<?php

namespace App\Services\Archive;

use App\Services\YoutubeMemberArchiveSyncService;
use Carbon\Carbon;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;
use RuntimeException;
use Throwable;

/**
 * 動画URLから配信の開始・終了時刻を調べ、日別編集画面に出す文にする（設計書11.22）。
 * 見るためだけの情報で、DBには保存しない。取れなくても例外は出さず、取れなかったという文を返す。
 */
class VideoTimeLookup
{
    public const NOT_FOUND_LABEL = '時刻を取得できませんでした';

    private const CACHE_DAYS = 30;

    public function __construct(
        private readonly YoutubeMemberArchiveSyncService $youtube,
        private readonly TwitcastingArchiveFetcher $twitcasting,
        private readonly TwitchArchiveFetcher $twitch,
    ) {
    }

    /**
     * @param  string[]  $urls
     * @return array<string, string> URL => 表示する文
     */
    public function labels(array $urls, string $date): array
    {
        $day = Carbon::parse($date, config('app.timezone'))->startOfDay();
        $urls = array_values(array_unique($urls));

        $youtubeIds = [];
        foreach ($urls as $url) {
            $videoId = $this->youtube->extractYouTubeVideoId($url);
            if ($videoId !== null && preg_match('/^[\w-]{11}$/', $videoId)) {
                $youtubeIds[$url] = $videoId;
            }
        }
        $youtubeTimes = $this->youtubeTimes(array_values(array_unique($youtubeIds)));

        $labels = [];
        foreach ($urls as $url) {
            $times = isset($youtubeIds[$url]) ? ($youtubeTimes[$youtubeIds[$url]] ?? null) : $this->otherTimes($url);
            $labels[$url] = $times ? $this->label($times, $day) : self::NOT_FOUND_LABEL;
        }

        return $labels;
    }

    /**
     * videos.list は50本まで1ユニット。search.list は使わない。
     *
     * @param  string[]  $videoIds
     * @return array<string, array{kind: string, start: string, end: ?string}>
     */
    private function youtubeTimes(array $videoIds): array
    {
        $times = [];
        foreach ($videoIds as $videoId) {
            if ($cached = Cache::get($this->cacheKey('youtube', $videoId))) {
                $times[$videoId] = $cached;
            }
        }

        foreach (array_chunk(array_values(array_diff($videoIds, array_keys($times))), 50) as $chunk) {
            try {
                // YoutubeMemberArchiveSyncService の問い合わせは結果を24時間覚えるので、
                // 配信中の動画が「配信中」のまま残る。ここでは覚えるかどうかを自分で決めるため直接呼ぶ。
                $response = Http::timeout(10)->get('https://www.googleapis.com/youtube/v3/videos', [
                    'key' => config('services.youtube.api_key'),
                    'id' => implode(',', $chunk),
                    'part' => 'snippet,liveStreamingDetails,contentDetails',
                    'maxResults' => 50,
                ]);
                if (!$response->successful()) {
                    throw new RuntimeException("HTTP {$response->status()}");
                }

                foreach ($response->json('items', []) as $item) {
                    $times[$item['id']] = $this->remember('youtube', $item['id'], $this->youtubeItemTimes($item));
                }
            } catch (Throwable $e) {
                $this->logFailure('youtube', $e);
            }
        }

        return $times;
    }

    private function youtubeItemTimes(array $item): array
    {
        $live = $item['liveStreamingDetails'] ?? [];
        $state = data_get($item, 'snippet.liveBroadcastContent', 'none');

        if (empty($live['actualStartTime'])) {
            return $state === 'upcoming' && !empty($live['scheduledStartTime'])
                ? $this->times('upcoming', Carbon::parse($live['scheduledStartTime']))
                : $this->times('upload', Carbon::parse(data_get($item, 'snippet.publishedAt')));
        }

        $start = Carbon::parse($live['actualStartTime']);
        if (!empty($live['actualEndTime'])) {
            return $this->times('stream', $start, Carbon::parse($live['actualEndTime']));
        }

        // 終わっているのに終了時刻が無い動画は、動画の長さから出す
        return $state === 'live'
            ? $this->times('live', $start)
            : $this->times('stream', $start, $start->copy()->add(new \DateInterval(data_get($item, 'contentDetails.duration', 'PT0S'))));
    }

    /** ツイキャスとTwitch。それ以外のサービスは調べない */
    private function otherTimes(string $url): ?array
    {
        foreach ([$this->twitcasting, $this->twitch] as $fetcher) {
            if (!$fetcher->supportsUrl($url)) {
                continue;
            }

            if ($cached = Cache::get($this->cacheKey($fetcher->platform(), $url))) {
                return $cached;
            }

            try {
                $found = $fetcher->fetchVideoTimes($url);
            } catch (Throwable $e) {
                $this->logFailure($fetcher->platform(), $e);

                return null;
            }

            return $found ? $this->remember(
                $fetcher->platform(),
                $url,
                $this->times($found['ended_at'] ? 'stream' : 'live', $found['started_at'], $found['ended_at'])
            ) : null;
        }

        return null;
    }

    private function times(string $kind, Carbon $start, ?Carbon $end = null): array
    {
        return ['kind' => $kind, 'start' => $start->toIso8601String(), 'end' => $end?->toIso8601String()];
    }

    /** もう変わらないもの（終わった配信・投稿された動画）だけ覚える */
    private function remember(string $platform, string $id, array $times): array
    {
        if (in_array($times['kind'], ['stream', 'upload'], true)) {
            Cache::put($this->cacheKey($platform, $id), $times, now()->addDays(self::CACHE_DAYS));
        }

        return $times;
    }

    private function cacheKey(string $platform, string $id): string
    {
        return "video_times:{$platform}:" . md5($id);
    }

    private function label(array $times, Carbon $day): string
    {
        $start = Carbon::parse($times['start'])->setTimezone($day->timezone);
        $clock = SectionTimeWindows::clockLabel($day, $start);

        return match ($times['kind']) {
            'upload' => "生配信ではない動画（投稿 {$start->format('n/j G:i')}）",
            'upcoming' => "配信前（予定 {$clock}）",
            'live' => "配信 {$clock}〜（配信中）",
            default => $this->streamLabel($day, $start, Carbon::parse($times['end'])->setTimezone($day->timezone)),
        };
    }

    private function streamLabel(Carbon $day, Carbon $start, Carbon $end): string
    {
        // 画面に出す時刻（秒は切り捨て）どうしの差にして、見た目の計算と合わせる
        $minutes = max(0, intdiv($end->getTimestamp(), 60) - intdiv($start->getTimestamp(), 60));
        $length = ($minutes >= 60 ? intdiv($minutes, 60) . '時間' : '') . ($minutes % 60 ? $minutes % 60 . '分' : '');

        return '配信 ' . SectionTimeWindows::clockLabel($day, $start) . '〜' . SectionTimeWindows::clockLabel($day, $end)
            . '（' . ($length ?: '1分未満') . '）';
    }

    /** 通信の失敗の文にはAPIキー入りのURLが含まれることがあるので、種類と状態だけを残す */
    private function logFailure(string $platform, Throwable $e): void
    {
        Log::warning('配信の時刻を取得できませんでした', [
            'platform' => $platform,
            'error' => $e::class,
            'status' => preg_match('/^HTTP \d+$/', $e->getMessage()) ? $e->getMessage() : null,
        ]);
    }
}
