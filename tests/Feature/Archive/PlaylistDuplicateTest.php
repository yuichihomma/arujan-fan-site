<?php

namespace Tests\Feature\Archive;

use App\Models\Member;
use App\Services\Archive\ParticipantComputationService;
use Carbon\Carbon;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;
use Tests\TestCase;

/**
 * チャンネルの動画一覧に同じ動画が2回入っても、「1件だけ」の確認で弾かれない（設計書11.16）。
 */
class PlaylistDuplicateTest extends TestCase
{
    use RefreshDatabase;

    private const CHANNEL = 'UCdupdupdupdupdupdupdupd';

    private const PLAYLIST = 'UUdupdupdupdupdupdupdupd';

    protected function setUp(): void
    {
        parent::setUp();
        config(['services.youtube.api_key' => 'test-key']);
        Cache::flush();
    }

    private function item(string $id, string $publishedAt): array
    {
        return ['contentDetails' => ['videoId' => $id, 'videoPublishedAt' => $publishedAt]];
    }

    /** ページの境目がずれて、1ページ目の最後の動画が2ページ目の最初にもう一度出る */
    private function fakeYoutube(): void
    {
        $details = [
            'target12345' => ['2025-08-03T11:00:00Z', '【がみ視点】クイズ大会', "参加者\n【アルジャン】\nハッチャン"],
            'newer123456' => ['2025-08-10T11:00:00Z', '別の日の配信', ''],
            'older123456' => ['2025-07-20T11:00:00Z', '前の配信', ''],
        ];

        Http::fake(function (Request $request) use ($details) {
            parse_str((string) parse_url($request->url(), PHP_URL_QUERY), $query);

            if (str_contains($request->url(), '/playlistItems')) {
                if (empty($query['pageToken'])) {
                    return Http::response(['items' => [
                        $this->item('newer123456', '2025-08-10T11:00:00Z'),
                        $this->item('target12345', '2025-08-03T11:00:00Z'),
                    ], 'nextPageToken' => 'page2']);
                }

                return Http::response(['items' => [
                    $this->item('target12345', '2025-08-03T11:00:00Z'),
                    $this->item('older123456', '2025-07-20T11:00:00Z'),
                ]]);
            }

            if (str_contains($request->url(), '/videos')) {
                return Http::response(['items' => collect(explode(',', $query['id']))
                    ->filter(fn ($id) => isset($details[$id]))
                    ->map(fn ($id) => [
                        'id' => $id,
                        'snippet' => ['title' => $details[$id][1], 'description' => $details[$id][2], 'channelId' => self::CHANNEL],
                        'contentDetails' => ['duration' => 'PT5H'],
                        'liveStreamingDetails' => ['actualStartTime' => $details[$id][0]],
                    ])->values()->all()]);
            }

            return Http::response([], 404);
        });
    }

    public function test_video_listed_twice_is_still_found_as_the_only_one(): void
    {
        $this->fakeYoutube();
        $member = Member::create(['name' => 'がみ', 'youtube_channel_id' => self::CHANNEL]);

        $video = app(ParticipantComputationService::class)
            ->findMemberVideoForDate($member, Carbon::parse('2025-08-03', 'Asia/Tokyo')->startOfDay());

        $this->assertSame('https://www.youtube.com/watch?v=target12345', $video['url'] ?? null);
        $ids = collect(Cache::get('youtube_playlist_walk:' . self::PLAYLIST)['items'])->pluck('video_id');
        $this->assertSame($ids->unique()->count(), $ids->count());
    }

    public function test_duplicates_already_kept_in_the_walk_cache_are_ignored(): void
    {
        $this->fakeYoutube();
        // 直す前に取っておいた途中結果（同じ動画が2回入っている）
        Cache::put('youtube_playlist_walk:' . self::PLAYLIST, [
            'items' => [
                ['video_id' => 'target12345', 'url' => 'https://www.youtube.com/watch?v=target12345', 'playlist_published_at' => Carbon::parse('2025-08-03T11:00:00Z')->getTimestamp()],
                ['video_id' => 'target12345', 'url' => 'https://www.youtube.com/watch?v=target12345', 'playlist_published_at' => Carbon::parse('2025-08-03T11:00:00Z')->getTimestamp()],
            ],
            'pageToken' => 'page2',
            'exhausted' => false,
        ], now()->addHour());
        $member = Member::create(['name' => 'がみ', 'youtube_channel_id' => self::CHANNEL]);

        $video = app(ParticipantComputationService::class)
            ->findMemberVideoForDate($member, Carbon::parse('2025-08-03', 'Asia/Tokyo')->startOfDay());

        $this->assertSame('https://www.youtube.com/watch?v=target12345', $video['url'] ?? null);
    }
}
