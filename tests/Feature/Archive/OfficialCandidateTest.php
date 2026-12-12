<?php

namespace Tests\Feature\Archive;

use App\Models\Admin;
use App\Models\OfficialVideoCandidate;
use App\Models\Onedayarchive;
use App\Services\Archive\OfficialCandidateImportService;
use App\Services\YoutubeMemberArchiveSyncService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/**
 * 公式チャンネルの動画を、公式編集動画の候補にする（設計書11.9）。
 */
class OfficialCandidateTest extends TestCase
{
    use RefreshDatabase;

    private string $path;

    protected function setUp(): void
    {
        parent::setUp();
        $this->actingAs(new Admin(), 'admin');

        $video = fn (string $id, string $title, string $publishedAt, string $duration, array $extra = []) => $extra + [
            'id' => $id, 'title' => $title, 'description' => '', 'published_at' => $publishedAt,
            'duration' => $duration, 'details_fetched' => true,
        ];
        $this->path = tempnam(sys_get_temp_dir(), 'official');
        file_put_contents($this->path, json_encode(['channel_id' => 'UCofficial', 'videos' => [
            // 日本時間 2026-12-06 19:00 投稿の編集動画
            $video('edited00001', '【人狼】編集動画', '2026-12-06T10:00:00Z', 'PT15M20S'),
            // 日本時間 2026-12-07 00:30 投稿（UTCでは前日）。投稿日は日本時間で数える
            $video('edited00002', '【マイクラ】編集動画', '2026-12-06T15:30:00Z', 'PT12M'),
            $video('short000001', 'ショート #shorts', '2026-12-06T11:00:00Z', 'PT50S'),
            $video('short000002', '3分以下は旧の決まりでショート', '2026-12-06T12:00:00Z', 'PT2M59S'),
            $video('premiere001', '【ドッキリ】プレミア公開', '2026-12-05T11:00:00Z', 'PT20M', ['actual_start' => '2026-12-05T11:00:00Z']),
            $video('private0001', '非公開', '2026-12-05T12:00:00Z', 'PT20M', ['unavailable' => true]),
            $video('nodetail001', '詳細なし', '2026-12-05T12:00:00Z', '', ['details_fetched' => false]),
        ]]));
    }

    protected function tearDown(): void
    {
        @unlink($this->path);
        parent::tearDown();
    }

    private function import(?string $from = null): array
    {
        return app(OfficialCandidateImportService::class)->import($this->path, $from);
    }

    public function test_import_skips_shorts_and_unavailable_and_marks_live(): void
    {
        $this->assertSame(['created' => 3, 'updated' => 0, 'skipped' => 4, 'auto_approved' => 0], $this->import());

        $this->assertSame('2026-12-06', OfficialVideoCandidate::where('video_id', 'edited00001')->first()->candidate_date->toDateString());
        $this->assertSame('2026-12-07', OfficialVideoCandidate::where('video_id', 'edited00002')->first()->candidate_date->toDateString());
        $this->assertTrue(OfficialVideoCandidate::where('video_id', 'premiere001')->first()->is_live);
        $this->assertSame(920, OfficialVideoCandidate::where('video_id', 'edited00001')->first()->duration_seconds);
    }

    public function test_reimport_keeps_decisions_and_from_limits_range(): void
    {
        $this->import();
        $c = OfficialVideoCandidate::where('video_id', 'edited00001')->first();
        $c->status = OfficialVideoCandidate::STATUS_REJECTED;
        $c->save();

        $this->assertSame(['created' => 0, 'updated' => 2, 'skipped' => 5, 'auto_approved' => 0], $this->import('2026-12-06'));
        $this->assertSame(OfficialVideoCandidate::STATUS_REJECTED, $c->fresh()->status);
    }

    public function test_day_edit_shows_candidates_and_saving_approves_only_the_saved_video(): void
    {
        $this->import();
        config(['services.youtube.channel_id' => 'UCofficial']);
        $this->mock(YoutubeMemberArchiveSyncService::class, function ($mock) {
            $mock->shouldReceive('fetchVideosByUrls')->andReturn(collect([['channel_id' => 'UCofficial']]));
        });
        $candidate = OfficialVideoCandidate::where('video_id', 'edited00001')->first();

        $this->get(route('admin.archives.edit', ['date' => '2026-12-06']))
            ->assertOk()
            ->assertSee('official-candidates-btn', false)
            ->assertSee('edited00001');

        // 候補を選んだ後に、別のURLに書き換えて保存したら承認しない
        $this->post(route('admin.archives.update', ['date' => '2026-12-06']), [
            'official_edited_title' => '別の動画',
            'official_edited_video_url' => 'https://www.youtube.com/watch?v=otherother1',
            'approved_official_candidate' => $candidate->id,
        ])->assertRedirect();
        $this->assertSame(OfficialVideoCandidate::STATUS_PENDING, $candidate->fresh()->status);

        $this->post(route('admin.archives.update', ['date' => '2026-12-06']), [
            'official_edited_title' => $candidate->title,
            'official_edited_video_url' => $candidate->video_url,
            'approved_official_candidate' => $candidate->id,
        ])->assertRedirect();
        $this->assertSame(OfficialVideoCandidate::STATUS_APPROVED, $candidate->fresh()->status);
    }

    public function test_import_auto_approves_only_when_field_already_has_same_video(): void
    {
        $day = fn (string $date, string $url) => Onedayarchive::create(['event_date' => $date, 'official_title' => '', 'official_video_url' => '',
            'thumbnail_url' => '', 'description' => '', 'official_edited_title' => '入っている', 'official_edited_video_url' => $url]);
        // 12/6 は同じ動画（URLの形が違ってもIDで見る）、12/7 は別の動画、12/5 は同じ動画だが人が却下済み
        $day('2026-12-06', 'https://youtu.be/edited00001?si=abc');
        $day('2026-12-07', 'https://www.youtube.com/watch?v=otherother1');
        $day('2026-12-05', 'https://www.youtube.com/watch?v=premiere001');

        $this->import();
        $premiere = OfficialVideoCandidate::where('video_id', 'premiere001')->first();
        $premiere->status = OfficialVideoCandidate::STATUS_REJECTED;
        $premiere->save();
        OfficialVideoCandidate::where('video_id', 'edited00001')->update(['status' => OfficialVideoCandidate::STATUS_PENDING]);

        $this->assertSame(1, $this->import()['auto_approved']);
        $this->assertSame(OfficialVideoCandidate::STATUS_APPROVED, OfficialVideoCandidate::where('video_id', 'edited00001')->first()->status);
        $this->assertSame(OfficialVideoCandidate::STATUS_PENDING, OfficialVideoCandidate::where('video_id', 'edited00002')->first()->status);
        $this->assertSame(OfficialVideoCandidate::STATUS_REJECTED, $premiere->fresh()->status);
    }

    public function test_saving_day_edit_approves_same_video_without_choosing_it_in_popup(): void
    {
        $this->import();
        config(['services.youtube.channel_id' => 'UCofficial']);
        $this->mock(YoutubeMemberArchiveSyncService::class, function ($mock) {
            $mock->shouldReceive('fetchVideosByUrls')->andReturn(collect([['channel_id' => 'UCofficial']]));
        });

        $this->post(route('admin.archives.update', ['date' => '2026-12-06']), [
            'official_edited_title' => '手で入れた',
            'official_edited_video_url' => 'https://www.youtube.com/watch?v=edited00001',
        ])->assertRedirect();
        $this->assertSame(OfficialVideoCandidate::STATUS_APPROVED, OfficialVideoCandidate::where('video_id', 'edited00001')->first()->status);
    }

    public function test_calendar_shows_official_badge_only_on_days_with_empty_field(): void
    {
        $this->import();
        // 12/7 は欄が埋まっている日（未判定の候補はあるが、しるしは出さない）
        Onedayarchive::create(['event_date' => '2026-12-07', 'official_title' => '', 'official_video_url' => '', 'thumbnail_url' => '', 'description' => '',
            'official_edited_title' => '入っている', 'official_edited_video_url' => 'https://www.youtube.com/watch?v=edited00002']);
        // 12/5 のプレミア公開は却下済み
        $premiere = OfficialVideoCandidate::where('video_id', 'premiere001')->first();
        $premiere->status = OfficialVideoCandidate::STATUS_REJECTED;
        $premiere->save();

        $html = $this->get(route('admin.archives.index', ['month' => '2026-12']))->assertOk()->getContent();

        $this->assertSame(1, substr_count($html, '公式 1'));
        $this->assertMatchesRegularExpression('/2026-12-06.*?公式 1/s', $html);
    }

    public function test_reject_and_undo(): void
    {
        $this->import();
        $candidate = OfficialVideoCandidate::where('video_id', 'edited00001')->first();

        $this->postJson(route('admin.archives.official-candidates.status', ['candidate' => $candidate->id]), ['status' => 'rejected'])
            ->assertJson(['status' => 'rejected']);
        $this->assertNotNull($candidate->fresh()->decided_at);

        $this->postJson(route('admin.archives.official-candidates.status', ['candidate' => $candidate->id]), ['status' => 'approved'])
            ->assertStatus(422);

        $this->postJson(route('admin.archives.official-candidates.status', ['candidate' => $candidate->id]), ['status' => 'pending'])
            ->assertJson(['status' => 'pending']);
        $this->assertNull($candidate->fresh()->decided_at);
    }

    public function test_list_shows_only_empty_days_and_bulk_approve_fills_only_single_non_live_days(): void
    {
        $this->import();
        // 12/7 は欄が埋まっている日
        Onedayarchive::create(['event_date' => '2026-12-07', 'official_title' => '', 'official_video_url' => '', 'thumbnail_url' => '', 'description' => '',
            'official_edited_title' => '入っている', 'official_edited_video_url' => 'https://www.youtube.com/watch?v=edited00002']);

        $single = OfficialVideoCandidate::where('video_id', 'edited00001')->first();   // 12/6: まとめて入れられる
        $premiere = OfficialVideoCandidate::where('video_id', 'premiere001')->first(); // 12/5: 生配信・プレミアなので1日ずつ
        $filled = OfficialVideoCandidate::where('video_id', 'edited00002')->first();   // 12/7: 欄が埋まっている

        $this->get(route('admin.archives.official-candidates.index'))
            ->assertOk()
            ->assertSee('【人狼】編集動画')
            ->assertSee('【ドッキリ】プレミア公開')
            ->assertDontSee('【マイクラ】編集動画')
            ->assertSee('value="' . $single->id . '"', false)
            ->assertDontSee('value="' . $premiere->id . '"', false);

        $this->post(route('admin.archives.official-candidates.approve'), [
            'candidate_ids' => [$single->id, $premiere->id, $filled->id],
        ])->assertSessionHas('success', '1日分の公式編集動画を入れました。（2件は、欄が埋まったか候補が変わったので入れませんでした）');

        $day = Onedayarchive::where('event_date', '2026-12-06')->first();
        $this->assertSame($single->video_url, $day->official_edited_video_url);
        $this->assertSame('【人狼】編集動画', $day->official_edited_title);
        $this->assertSame(OfficialVideoCandidate::STATUS_APPROVED, $single->fresh()->status);
        $this->assertSame(OfficialVideoCandidate::STATUS_PENDING, $premiere->fresh()->status);
        $this->assertNull(Onedayarchive::where('event_date', '2026-12-05')->first());
        $this->assertSame('https://www.youtube.com/watch?v=edited00002', Onedayarchive::where('event_date', '2026-12-07')->first()->official_edited_video_url);
    }
}
