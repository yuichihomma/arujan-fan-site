<?php

namespace Tests\Feature\Archive;

use App\Models\Admin;
use App\Models\ArchiveSection;
use App\Models\Member;
use App\Models\Onedayarchive;
use App\Services\Archive\DayEditFingerprint;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Http;
use Tests\TestCase;

/**
 * 日別編集画面: 各配信の開始・終了時刻と、枠の時間帯を出す（設計書11.22）。
 */
class DayEditVideoTimesTest extends TestCase
{
    use RefreshDatabase;

    private const DATE = '2025-04-20';

    protected function setUp(): void
    {
        parent::setUp();

        $this->actingAs(new Admin, 'admin');
        config(['services.youtube.api_key' => 'test-key', 'services.twitcasting.access_token' => 'test-token']);
        Http::preventStrayRequests();
    }

    public function test_it_shows_when_each_stream_started_and_ended_relative_to_the_day(): void
    {
        $this->fakeYoutube([
            $this->stream('aaaaaaaaaaa', '2025-04-20T13:44:50Z', '2025-04-20T20:01:10Z'),
            $this->stream('bbbbbbbbbbb', '2025-04-20T17:35:00Z', '2025-04-20T18:20:00Z'),
            $this->stream('ccccccccccc', '2025-04-19T14:50:00Z', '2025-04-19T16:50:00Z'),
            $this->stream('ddddddddddd', '2025-04-24T12:00:00Z', '2025-04-24T13:00:20Z'),
        ]);

        $this->assertSame([
            '配信 22:44〜翌5:01（6時間17分）',
            '配信 翌2:35〜翌3:20（45分）',
            '配信 前日23:50〜1:50（2時間）',
            '配信 4/24 21:00〜4/24 22:00（1時間）',
        ], $this->labels(['aaaaaaaaaaa', 'bbbbbbbbbbb', 'ccccccccccc', 'ddddddddddd']));
    }

    public function test_it_tells_apart_live_upcoming_and_uploaded_videos(): void
    {
        $this->fakeYoutube([
            ['id' => 'aaaaaaaaaaa', 'snippet' => ['liveBroadcastContent' => 'live'], 'liveStreamingDetails' => ['actualStartTime' => '2025-04-20T12:00:00Z']],
            ['id' => 'bbbbbbbbbbb', 'snippet' => ['liveBroadcastContent' => 'upcoming'], 'liveStreamingDetails' => ['scheduledStartTime' => '2025-04-20T12:00:00Z']],
            ['id' => 'ccccccccccc', 'snippet' => ['liveBroadcastContent' => 'none', 'publishedAt' => '2025-04-21T09:00:00Z']],
            // 終わっているのに終了時刻が無い動画は、長さから出す
            ['id' => 'ddddddddddd', 'snippet' => ['liveBroadcastContent' => 'none'], 'contentDetails' => ['duration' => 'PT1H30M5S'], 'liveStreamingDetails' => ['actualStartTime' => '2025-04-20T12:00:00Z']],
        ]);

        $this->assertSame([
            '配信 21:00〜（配信中）',
            '配信前（予定 21:00）',
            '生配信ではない動画（投稿 4/21 18:00）',
            '配信 21:00〜22:30（1時間30分）',
        ], $this->labels(['aaaaaaaaaaa', 'bbbbbbbbbbb', 'ccccccccccc', 'ddddddddddd']));
    }

    public function test_finished_streams_are_remembered_but_live_ones_are_asked_again(): void
    {
        $this->fakeYoutube([
            $this->stream('aaaaaaaaaaa', '2025-04-20T12:00:00Z', '2025-04-20T14:00:00Z'),
            ['id' => 'bbbbbbbbbbb', 'snippet' => ['liveBroadcastContent' => 'live'], 'liveStreamingDetails' => ['actualStartTime' => '2025-04-20T12:00:00Z']],
        ]);

        $this->labels(['aaaaaaaaaaa', 'bbbbbbbbbbb']);
        $this->labels(['aaaaaaaaaaa', 'bbbbbbbbbbb']);
        $this->labels(['aaaaaaaaaaa']);

        // 1回の問い合わせに全部まとめ、2回目は配信中の1本だけ、3回目は問い合わせない
        $this->assertSame(['aaaaaaaaaaa,bbbbbbbbbbb', 'bbbbbbbbbbb'], Http::recorded()->map(fn ($pair) => $pair[0]['id'])->all());
    }

    public function test_missing_videos_errors_and_unknown_sites_only_change_the_text(): void
    {
        $this->fakeYoutube([]);
        $this->assertSame(['時刻を取得できませんでした'], $this->labels(['aaaaaaaaaaa']));

        $url = 'https://www.openrec.tv/live/abc';
        $this->post_([$url])->assertOk()->assertExactJson(['labels' => [$url => '時刻を取得できませんでした']]);
    }

    public function test_an_api_failure_only_changes_the_text(): void
    {
        Http::fake(['www.googleapis.com/*' => Http::response('quota', 403)]);

        $this->assertSame(['時刻を取得できませんでした'], $this->labels(['aaaaaaaaaaa']));
    }

    public function test_twitcasting_times_come_from_the_start_and_the_length(): void
    {
        $ended = 'https://twitcasting.tv/c:test/movie/100';
        $live = 'https://twitcasting.tv/c:test/movie/200';
        $start = strtotime('2025-04-20T12:00:00Z');
        Http::fake([
            'apiv2.twitcasting.tv/movies/100' => Http::response(['movie' => ['created' => $start, 'duration' => 5400, 'is_live' => false]]),
            'apiv2.twitcasting.tv/movies/200' => Http::response(['movie' => ['created' => $start, 'duration' => 60, 'is_live' => true]]),
        ]);

        $expected = ['labels' => [$ended => '配信 21:00〜22:30（1時間30分）', $live => '配信 21:00〜（配信中）']];
        $this->post_([$ended, $live])->assertExactJson($expected);
        $this->post_([$ended, $live])->assertExactJson($expected);

        Http::assertSentCount(3); // 配信中の1本だけ聞き直す
    }

    public function test_twitch_times_come_from_the_start_and_the_length(): void
    {
        config(['services.twitch.client_id' => 'id', 'services.twitch.client_secret' => 'secret']);
        $this->travelTo('2025-04-20 23:35:00');
        Http::fake([
            'id.twitch.tv/*' => Http::response(['access_token' => 'token']),
            'api.twitch.tv/helix/videos?id=100' => Http::response(['data' => [['created_at' => '2025-04-20T12:00:00Z', 'duration' => '1h30m5s']]]),
            // 終わりが今から10分以内なら、まだ伸びている（配信中）とみなす
            'api.twitch.tv/helix/videos?id=200' => Http::response(['data' => [['created_at' => '2025-04-20T14:00:00Z', 'duration' => '34m0s']]]),
            'api.twitch.tv/helix/videos?id=300' => Http::response(['error' => 'Not Found'], 404),
        ]);
        $urls = array_map(fn ($id) => "https://www.twitch.tv/videos/{$id}", [100, 200, 300]);

        $this->post_($urls)->assertExactJson(['labels' => [
            $urls[0] => '配信 21:00〜22:30（1時間30分）',
            $urls[1] => '配信 23:00〜（配信中）',
            $urls[2] => '時刻を取得できませんでした',
        ]]);
    }

    public function test_the_edit_page_shows_the_time_range_of_each_slot(): void
    {
        $this->get(route('admin.archives.edit', ['date' => self::DATE]))
            ->assertOk()
            ->assertSeeInOrder(['16:00〜20:30', '21:00〜23:30', '23:30〜翌1:30', '翌1:30〜翌3:30', '翌3:30〜翌8:00']);
    }

    public function test_looking_up_times_changes_nothing_that_is_saved(): void
    {
        $member = Member::create(['name' => 'ハッチャン']);
        $archive = Onedayarchive::create(['event_date' => self::DATE, 'official_title' => '', 'official_video_url' => '', 'thumbnail_url' => '', 'description' => '']);
        $section = ArchiveSection::create(['onedayarchive_id' => $archive->id, 'section_type' => 'primary', 'section_title' => '1次会', 'game_genre' => '']);
        $section->members()->attach($member->id, ['video_url' => $this->url('aaaaaaaaaaa')]);
        $before = app(DayEditFingerprint::class)->forDate(self::DATE);
        $rows = \DB::table('archive_section_member')->get()->toJson();
        $this->fakeYoutube([$this->stream('aaaaaaaaaaa', '2025-04-20T12:00:00Z', '2025-04-20T14:00:00Z')]);

        $this->labels(['aaaaaaaaaaa']);

        $this->assertSame($before, app(DayEditFingerprint::class)->forDate(self::DATE));
        $this->assertSame($rows, \DB::table('archive_section_member')->get()->toJson());
    }

    private function fakeYoutube(array $items): void
    {
        Http::fake(['www.googleapis.com/youtube/v3/videos*' => fn ($request) => Http::response([
            'items' => array_values(array_filter($items, fn ($item) => in_array($item['id'], explode(',', $request['id']), true))),
        ])]);
    }

    private function stream(string $id, string $start, string $end): array
    {
        return ['id' => $id, 'snippet' => ['liveBroadcastContent' => 'none'], 'liveStreamingDetails' => ['actualStartTime' => $start, 'actualEndTime' => $end]];
    }

    private function url(string $id): string
    {
        return "https://www.youtube.com/watch?v={$id}";
    }

    /** 送った順の、表示する文 */
    private function labels(array $ids): array
    {
        $urls = array_map($this->url(...), $ids);
        $labels = $this->post_($urls)->assertOk()->json('labels');

        return array_map(fn (string $url) => $labels[$url], $urls);
    }

    private function post_(array $urls)
    {
        return $this->postJson(route('admin.archives.video-times', ['date' => self::DATE]), ['urls' => $urls]);
    }
}
