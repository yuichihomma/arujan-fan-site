<?php

namespace Tests\Feature\Site;

use App\Models\Member;
use App\Services\Site\SiteExportService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\File;
use Tests\TestCase;

/**
 * 公開サイト用JSONの書き出し（設計書13.4・13.5）。
 */
class SiteExportTest extends TestCase
{
    use RefreshDatabase;

    private string $dir;

    protected function setUp(): void
    {
        parent::setUp();
        $this->dir = sys_get_temp_dir() . '/site-export-' . uniqid();
    }

    protected function tearDown(): void
    {
        File::deleteDirectory($this->dir);
        parent::tearDown();
    }

    private function readJson(string $path): array
    {
        return json_decode(File::get($this->dir . '/' . $path), true, flags: JSON_THROW_ON_ERROR);
    }

    private function seedDay(): array
    {
        $ryomo = Member::create([
            'name' => 'りょもう',
            'avatar' => 'https://yt3.ggpht.com/a',
            'description' => '紹介文',
            'youtube_url' => 'https://www.youtube.com/@ryomo',
            'x_url' => ' ',
            'other_platform' => 'ツイキャス',
            'other_url' => 'https://twitcasting.tv/ryomo',
        ]);
        $osion = Member::create(['name' => 'オシオン']);

        $dayId = DB::table('onedayarchives')->insertGetId([
            'event_date' => '2026-12-03', 'no_stream' => false, 'status' => 'tentative',
            'official_title' => '公式', 'official_video_url' => 'https://www.youtube.com/watch?v=official0001',
            'created_at' => now(), 'updated_at' => now(),
        ]);
        DB::table('onedayarchives')->insert([
            ['event_date' => '2026-11-30', 'no_stream' => true, 'status' => null, 'official_title' => null, 'created_at' => now(), 'updated_at' => now()],
            ['event_date' => '2026-12-01', 'no_stream' => false, 'status' => null, 'official_title' => 'なし', 'created_at' => now(), 'updated_at' => now()],
        ]);

        $section = fn (string $type, ?string $game, string $title) => DB::table('archive_sections')->insertGetId([
            'onedayarchive_id' => $dayId, 'section_type' => $type, 'game_genre' => $game,
            'section_title' => $title, 'created_at' => now(), 'updated_at' => now(),
        ]);
        $secondary = $section('secondary', 'スプラトゥーン3', '2次会');
        $primary = $section('primary', 'Among Us', '1次会');
        $section('third', '', '3次会'); // 参加者もゲーム名も無い → 出さない
        $fourth = $section('fourth', null, '4次会'); // ゲーム名は空だが参加者がいる → 出す

        $join = fn (int $sectionId, Member $m, array $extra = []) => DB::table('archive_section_member')->insert(array_merge([
            'archive_section_id' => $sectionId, 'member_id' => $m->id, 'video_url' => null,
            'needs_review' => true, 'review_reason' => '管理用のメモ', 'created_at' => now(), 'updated_at' => now(),
        ], $extra));
        $join($primary, $osion, ['video_url' => 'https://www.youtube.com/watch?v=RkcjMKtsL1Q']);
        $join($primary, $ryomo, ['video_url' => 'https://www.youtube.com/watch?v=e66CuW6weV8', 'members_only' => true]);
        $join($secondary, $ryomo, ['no_stream' => true]);
        $join($fourth, $osion);

        return [$ryomo, $osion];
    }

    public function test_exports_members_and_monthly_archives_without_admin_fields(): void
    {
        [$ryomo, $osion] = $this->seedDay();

        $result = app(SiteExportService::class)->export($this->dir);

        $this->assertSame(['members' => 2, 'months' => 2, 'days' => 3, 'sections' => 3, 'participations' => 4], $result);

        $members = $this->readJson('members.json');
        $this->assertSame([
            'id' => $ryomo->id,
            'name' => 'りょもう',
            'avatar' => 'https://yt3.ggpht.com/a',
            'links' => [
                ['label' => 'YouTube', 'url' => 'https://www.youtube.com/@ryomo'],
                ['label' => 'ツイキャス', 'url' => 'https://twitcasting.tv/ryomo'],
            ],
        ], $members[0]);

        $dec = $this->readJson('archives/2026-12.json');
        $this->assertSame('2026-12', $dec['month']);
        $this->assertSame(['2026-12-01', '2026-12-03'], array_column($dec['days'], 'date'));

        $day = $dec['days'][1];
        $this->assertSame(['title' => '公式', 'url' => 'https://www.youtube.com/watch?v=official0001'], $day['official']);
        $this->assertNull($day['official_edited']);
        $this->assertNull($dec['days'][0]['official'], 'タイトル「なし」だけの公式配信は出さない');
        // 区切りは決まった順。空の3次会は出ず、ゲーム名が空の4次会は出る
        $this->assertSame(['primary', 'secondary', 'fourth'], array_column($day['sections'], 'type'));
        $this->assertNull($day['sections'][2]['game']);
        $this->assertNull($day['sections'][0]['title']);

        // 参加者はメンバーID順。印はそのまま出す
        $this->assertSame([$ryomo->id, $osion->id], array_column($day['sections'][0]['members'], 'id'));
        $this->assertTrue($day['sections'][0]['members'][0]['members_only']);
        $this->assertTrue($day['sections'][1]['members'][0]['no_stream']);

        $this->assertTrue($this->readJson('archives/2026-11.json')['days'][0]['no_stream']);

        // 管理用の項目は出さない
        $all = File::get($this->dir . '/members.json') . File::get($this->dir . '/archives/2026-12.json');
        foreach (['status', 'tentative', 'needs_review', 'review_reason', '管理用のメモ', '紹介文', 'description'] as $secret) {
            $this->assertStringNotContainsString($secret, $all);
        }
    }

    public function test_output_is_stable_and_stale_months_are_removed(): void
    {
        $this->seedDay();
        $service = app(SiteExportService::class);

        File::ensureDirectoryExists($this->dir . '/archives');
        File::put($this->dir . '/archives/2020-01.json', '{}');

        $service->export($this->dir);
        $first = File::get($this->dir . '/archives/2026-12.json');
        $service->export($this->dir);

        $this->assertSame($first, File::get($this->dir . '/archives/2026-12.json'));
        $this->assertFileDoesNotExist($this->dir . '/archives/2020-01.json');
        $this->assertStringEndsWith("}\n", $first);
    }

    public function test_command_writes_to_given_path(): void
    {
        $this->seedDay();

        $this->artisan('site:export', ['--path' => $this->dir])
            ->expectsOutputToContain('メンバー 2人 / 2か月 / 開催日 3日')
            ->assertSuccessful();

        $this->assertFileExists($this->dir . '/archives/2026-12.json');
    }
}
