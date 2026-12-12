<?php

namespace Tests\Feature\Archive;

use App\Models\Admin;
use App\Models\ArchiveSection;
use App\Models\Member;
use App\Models\Onedayarchive;
use App\Models\SpecialSeries;
use App\Services\Site\SiteExportService;
use App\Services\YoutubeMemberArchiveSyncService;
use Carbon\Carbon;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\File;
use Tests\TestCase;

/**
 * 日付をまたぐ特別回（まとめ）（設計書11.11）。
 */
class SpecialSeriesTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();

        $this->actingAs(new Admin(), 'admin');
    }

    /**
     * YouTubeの動画ID => 配信開始日時（日本時間）を返すようにする。videos.list は呼ばない。
     */
    private function fakeYoutube(array $startedAt): void
    {
        $this->partialMock(YoutubeMemberArchiveSyncService::class, function ($mock) use ($startedAt) {
            $mock->shouldReceive('fetchVideosByUrls')->andReturnUsing(function (array $urls) use ($startedAt) {
                return collect($urls)
                    ->map(fn ($url) => app(YoutubeMemberArchiveSyncService::class)->extractYouTubeVideoId($url))
                    ->filter(fn ($id) => isset($startedAt[$id]))
                    ->map(fn ($id) => ['video_id' => $id, 'published_at' => Carbon::parse($startedAt[$id], 'Asia/Tokyo')])
                    ->values();
            });
        });
    }

    private function archive(string $date): Onedayarchive
    {
        return Onedayarchive::create([
            'event_date' => $date,
            'official_title' => '',
            'official_video_url' => '',
            'thumbnail_url' => '',
            'description' => '',
        ]);
    }

    private function seriesSection(SpecialSeries $series, string $date): ?ArchiveSection
    {
        return $series->sections()->with('members')->get()
            ->first(fn (ArchiveSection $s) => Carbon::parse($s->onedayarchive->event_date)->toDateString() === $date);
    }

    public function test_entries_go_to_their_own_stream_dates_even_solo_and_on_normal_archive_days(): void
    {
        $this->fakeYoutube(['aaaaaaaaaaa' => '2026-09-02 03:00:00', 'bbbbbbbbbbb' => '2026-09-05 21:00:00']);
        $ponzu = Member::create(['name' => 'ポン酢野郎']);
        $natsu = Member::create(['name' => 'なつぴょん']);
        $noristry = Member::create(['name' => 'NORISTRY']);

        // 9/5 には通常アーカイブがある（まとめなら登録できる）
        $normalDay = $this->archive('2026-09-05');
        ArchiveSection::create(['onedayarchive_id' => $normalDay->id, 'section_type' => 'primary', 'section_title' => '1次会', 'game_genre' => ''])
            ->members()->attach([$ponzu->id, $natsu->id]);

        $series = SpecialSeries::create(['name' => 'アルジャンフェス振り返り雑談', 'game_genre' => '']);

        $this->post(route('admin.archives.special-series.entries', $series), [
            'entries' => [
                // 9/2 3:00 開始 → 9:00より前なので 9/1
                ['member_id' => $ponzu->id, 'video_url' => 'https://www.youtube.com/watch?v=aaaaaaaaaaa', 'date' => ''],
                ['member_id' => $natsu->id, 'video_url' => 'https://youtu.be/bbbbbbbbbbb', 'date' => ''],
                // YouTube以外は日付を手で入れる
                ['member_id' => $noristry->id, 'video_url' => 'https://twitcasting.tv/c:noristrycas/movie/1', 'date' => '2026-09-10'],
                ['member_id' => '', 'video_url' => '', 'date' => ''], // 空の行は無視
            ],
        ])->assertSessionHasNoErrors()->assertRedirect();

        $this->assertSame(['ポン酢野郎'], $this->seriesSection($series, '2026-09-01')->members->pluck('name')->all());
        $this->assertSame(['なつぴょん'], $this->seriesSection($series, '2026-09-05')->members->pluck('name')->all());
        $this->assertSame(['NORISTRY'], $this->seriesSection($series, '2026-09-10')->members->pluck('name')->all());

        $section = $this->seriesSection($series, '2026-09-05');
        $this->assertSame('special', $section->section_type);
        $this->assertSame('アルジャンフェス振り返り雑談', $section->tournament_name);
        // 通常アーカイブの日は、同じ開催日に区切りが足されるだけ
        $this->assertSame($normalDay->id, $section->onedayarchive_id);
        $this->assertCount(2, $normalDay->sections()->get());
    }

    public function test_entry_without_resolvable_date_is_rejected(): void
    {
        $this->fakeYoutube([]);
        $member = Member::create(['name' => 'NORISTRY']);
        $series = SpecialSeries::create(['name' => '振り返り', 'game_genre' => '']);

        $this->post(route('admin.archives.special-series.entries', $series), [
            'entries' => [['member_id' => $member->id, 'video_url' => 'https://twitcasting.tv/c:noristrycas/movie/1', 'date' => '']],
        ])->assertSessionHasErrors('entries.0.date');

        $this->assertSame(0, $series->sections()->count());
    }

    public function test_one_day_special_is_split_by_stream_date_when_moved_to_series(): void
    {
        $this->fakeYoutube(['ccccccccccc' => '2026-09-02 21:00:00', 'ddddddddddd' => '2026-08-31 22:00:00']);
        $ponzu = Member::create(['name' => 'ポン酢野郎']);
        $natsu = Member::create(['name' => 'なつぴょん']);
        $hacchan = Member::create(['name' => 'ハッチャン']);

        // 代表日（8/31）に全員分を入れた1日だけの特別回
        $archive = $this->archive('2026-08-31');
        $section = ArchiveSection::create([
            'onedayarchive_id' => $archive->id, 'section_type' => 'special', 'section_title' => '特別回',
            'game_genre' => '', 'tournament_name' => 'アルジャンフェス振り返り雑談',
        ]);
        $section->members()->attach([
            $ponzu->id => ['video_url' => 'https://www.youtube.com/watch?v=ccccccccccc'],
            $natsu->id => ['video_url' => 'https://www.youtube.com/watch?v=ddddddddddd'],
            $hacchan->id => ['video_url' => null], // 配信日が分からない → 元の日に残る
        ]);

        $this->post(route('admin.archives.special.attach-series', $section), [
            'series_id' => '',
            'new_series_name' => 'アルジャンフェス振り返り雑談',
        ])->assertSessionHasNoErrors()->assertRedirect();

        $series = SpecialSeries::sole();
        $this->assertSame($series->id, $section->fresh()->special_series_id);
        $this->assertEqualsCanonicalizing(['なつぴょん', 'ハッチャン'], $this->seriesSection($series, '2026-08-31')->members->pluck('name')->all());
        $moved = $this->seriesSection($series, '2026-09-02');
        $this->assertSame(['ポン酢野郎'], $moved->members->pluck('name')->all());
        $this->assertSame('https://www.youtube.com/watch?v=ccccccccccc', $moved->members->first()->pivot->video_url);
    }

    public function test_series_sections_are_kept_apart_from_one_day_specials(): void
    {
        $ponzu = Member::create(['name' => 'NORISTRY']);
        $natsu = Member::create(['name' => '町山マチカ']);
        $series = SpecialSeries::create(['name' => '振り返り', 'game_genre' => '']);
        $archive = $this->archive('2026-09-01');
        $seriesSection = ArchiveSection::create([
            'onedayarchive_id' => $archive->id, 'section_type' => 'special', 'special_series_id' => $series->id,
            'section_title' => '特別回', 'game_genre' => '', 'tournament_name' => '振り返り',
        ]);
        $seriesSection->members()->attach($ponzu->id);

        // 特別回の管理画面の一覧には出さない
        $this->get(route('admin.archives.special.index'))
            ->assertOk()
            ->assertViewHas('sections', fn ($sections) => $sections->isEmpty());

        // 同じ日に1日だけの特別回を登録しても、まとめの区切りには入らない
        $this->post(route('admin.archives.special.store'), [
            'event_date' => '2026-09-01',
            'game_genre' => '',
            'tournament_name' => '別の企画',
            'members' => [$ponzu->id => ['selected' => '1'], $natsu->id => ['selected' => '1']],
        ]);

        $this->assertCount(1, $seriesSection->fresh()->members);
        $this->assertSame('振り返り', $seriesSection->fresh()->tournament_name);
    }

    public function test_site_export_links_series_dates(): void
    {
        $member = Member::create(['name' => 'ポン酢野郎']);
        $series = SpecialSeries::create(['name' => '振り返り', 'game_genre' => '']);
        foreach (['2026-09-01', '2026-10-03'] as $date) {
            ArchiveSection::create([
                'onedayarchive_id' => $this->archive($date)->id, 'section_type' => 'special', 'special_series_id' => $series->id,
                'section_title' => '特別回', 'game_genre' => '', 'tournament_name' => '振り返り',
            ])->members()->attach($member->id);
        }

        $dir = sys_get_temp_dir() . '/series-export-' . uniqid();
        try {
            app(SiteExportService::class)->export($dir);
            $month = json_decode(File::get("{$dir}/archives/2026-09.json"), true);
        } finally {
            File::deleteDirectory($dir);
        }

        $this->assertSame(
            ['id' => $series->id, 'name' => '振り返り', 'dates' => ['2026-09-01', '2026-10-03']],
            $month['days'][0]['sections'][0]['series']
        );
    }
    public function test_admin_pages_render(): void
    {
        $member = Member::create(['name' => 'ポン酢野郎']);
        $series = SpecialSeries::create(['name' => 'アルジャンフェス振り返り雑談', 'game_genre' => '']);
        $section = ArchiveSection::create([
            'onedayarchive_id' => $this->archive('2026-09-01')->id, 'section_type' => 'special', 'special_series_id' => $series->id,
            'section_title' => '特別回', 'game_genre' => '', 'tournament_name' => 'アルジャンフェス振り返り雑談',
        ]);
        $section->members()->attach($member->id, ['video_url' => 'https://www.youtube.com/watch?v=aaaaaaaaaaa']);

        $this->get(route('admin.archives.special-series.index'))->assertOk()->assertSee('アルジャンフェス振り返り雑談')->assertSee('1日・1人');
        $this->get(route('admin.archives.special-series.show', $series))->assertOk()->assertSee('2026年9月1日')->assertSee('ポン酢野郎');
        // 1日だけの特別回には「まとめに移す」が出る
        ArchiveSection::create([
            'onedayarchive_id' => $this->archive('2026-08-31')->id, 'section_type' => 'special',
            'section_title' => '特別回', 'game_genre' => '', 'tournament_name' => '代表日',
        ])->members()->attach($member->id);
        $this->get(route('admin.archives.special.index'))->assertOk()->assertSee('まとめに移す')->assertSee('<option value="' . $series->id . '">', false);

        $this->get(route('admin.archives.edit', ['date' => '2026-09-01']))->assertOk()
            ->assertSee(route('admin.archives.special-series.show', ['series' => $series->id]), false);
    }
}
