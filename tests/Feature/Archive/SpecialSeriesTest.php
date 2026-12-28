<?php

namespace Tests\Feature\Archive;

use App\Models\Admin;
use App\Models\ArchiveSection;
use App\Models\Game;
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

    // ---- 企画ごとの区切り（設計書11.23） ----

    private function addEntries(SpecialSeries $series, array $entries, array $program = [])
    {
        return $this->post(route('admin.archives.special-series.entries', $series), ['entries' => $entries] + $program);
    }

    /** @return array<string, ArchiveSection> 企画名（無ければ「特別回」）=> 区切り */
    private function programsOn(SpecialSeries $series, string $date): array
    {
        return $series->sections()->with(['members', 'onedayarchive'])->orderBy('id')->get()
            ->filter(fn (ArchiveSection $s) => Carbon::parse($s->onedayarchive->event_date)->toDateString() === $date)
            ->keyBy('section_title')->all();
    }

    public function test_programs_of_the_same_day_are_kept_apart_and_a_member_can_join_several(): void
    {
        $this->fakeYoutube([
            'aaaaaaaaaaa' => '2025-01-04 18:00:00', 'bbbbbbbbbbb' => '2025-01-05 02:00:00',
            'ccccccccccc' => '2025-01-05 08:30:00', 'ddddddddddd' => '2025-01-05 09:10:00',
        ]);
        Game::create(['name' => '雀魂']);
        [$ponzu, $natsu, $nero] = collect(['ポン酢野郎', 'なつぴょん', 'ねろちゃん'])->map(fn ($n) => Member::create(['name' => $n]))->all();
        $series = SpecialSeries::create(['name' => '24時間配信リレー2025', 'game_genre' => '']);
        $url = fn (string $id) => "https://www.youtube.com/watch?v={$id}";

        // 動画の無い人（印あり）にも、日付を入れなくてよい
        $this->addEntries($series, [
            ['member_id' => $ponzu->id, 'video_url' => $url('aaaaaaaaaaa')],
            ['member_id' => $nero->id, 'video_url' => '', 'mark' => 'url_expired'],
        ], ['program_name' => ' 麻雀役満選手権 ', 'program_game' => '雀魂'])->assertSessionHasNoErrors();
        $this->addEntries($series, [['member_id' => $ponzu->id, 'video_url' => $url('bbbbbbbbbbb')]], ['program_name' => 'バトル'])
            ->assertSessionHasNoErrors();
        // 「ハ」と「バ」のように、DBでは同じとみなされうる名前も分ける
        $this->addEntries($series, [['member_id' => $natsu->id, 'video_url' => $url('bbbbbbbbbbb')]], ['program_name' => 'ハトル'])
            ->assertSessionHasNoErrors();
        // 9:00をまたぐ企画は、全員を一番早い動画の日に入れる
        $this->addEntries($series, [
            ['member_id' => $ponzu->id, 'video_url' => $url('ddddddddddd')],
            ['member_id' => $natsu->id, 'video_url' => $url('ccccccccccc')],
        ], ['program_name' => '朝の企画'])->assertSessionHasNoErrors();
        // 登録済みの企画に足すときは、その企画の日に入る。企画のゲームは変えない
        $this->addEntries($series, [['member_id' => $natsu->id, 'video_url' => $url('ddddddddddd')]], ['program_name' => '麻雀役満選手権'])
            ->assertSessionHasNoErrors();

        $programs = $this->programsOn($series, '2025-01-04');
        $this->assertSame(['麻雀役満選手権', 'バトル', 'ハトル', '朝の企画'], array_keys($programs));
        $this->assertSame([4, 4], [$series->sections()->count(), $series->sections()->where('tournament_name', '24時間配信リレー2025')->count()]);
        $this->assertSame('雀魂', $programs['麻雀役満選手権']->game_genre);
        $this->assertEqualsCanonicalizing(['ポン酢野郎', 'ねろちゃん', 'なつぴょん'], $programs['麻雀役満選手権']->members->pluck('name')->all());
        $this->assertCount(2, $programs['朝の企画']->members);
        $this->assertSame(
            [$url('aaaaaaaaaaa'), $url('bbbbbbbbbbb')],
            [$programs['麻雀役満選手権']->members->find($ponzu->id)->pivot->video_url, $programs['バトル']->members->find($ponzu->id)->pivot->video_url]
        );
        $pivot = $programs['麻雀役満選手権']->members->find($nero->id)->pivot;
        $this->assertTrue((bool) $pivot->url_expired);
        $this->assertNull($pivot->video_url);

        // 企画名が空なら、企画とは別の「特別回」の区切りに入る
        $this->addEntries($series, [['member_id' => $nero->id, 'video_url' => '', 'date' => '2025-01-04']])->assertSessionHasNoErrors();
        $programs = $this->programsOn($series, '2025-01-04');
        $this->assertSame(['ねろちゃん'], $programs['特別回']->members->pluck('name')->all());
        $this->assertCount(3, $programs['麻雀役満選手権']->members);

        // まとめのゲームは企画に反映しない。名前（大会名）は反映する
        $this->post(route('admin.archives.special-series.update', $series), ['name' => 'リレー2025', 'game_genre' => '雀魂'])->assertSessionHasNoErrors();
        $programs = $this->programsOn($series, '2025-01-04');
        $this->assertSame(['雀魂', '', '雀魂'], [$programs['特別回']->game_genre, $programs['バトル']->game_genre, $programs['麻雀役満選手権']->game_genre]);
        $this->assertSame(['リレー2025'], $series->sections()->distinct()->pluck('tournament_name')->all());
    }

    public function test_marks_clear_the_url_and_a_url_clears_the_mark(): void
    {
        $this->fakeYoutube([]);
        $member = Member::create(['name' => 'ポン酢野郎']);
        $series = SpecialSeries::create(['name' => '振り返り', 'game_genre' => '']);
        $url = 'https://www.youtube.com/watch?v=aaaaaaaaaaa';
        $save = function (array $row) use ($series, $member) {
            $this->addEntries($series, [['member_id' => $member->id, 'date' => '2026-09-01'] + $row])->assertSessionHasNoErrors();
            $pivot = $this->seriesSection($series, '2026-09-01')->members->sole()->pivot;

            return [$pivot->video_url, (bool) $pivot->no_stream, (bool) $pivot->url_expired, (bool) $pivot->members_only];
        };

        $this->assertSame([null, true, false, false], $save(['video_url' => $url, 'mark' => 'no_stream']));
        $this->assertSame([null, false, false, true], $save(['video_url' => '', 'mark' => 'members_only']));
        $this->assertSame([$url, false, false, false], $save(['video_url' => $url]));
        $this->addEntries($series, [['member_id' => $member->id, 'date' => '2026-09-01', 'mark' => 'needs_review']])
            ->assertSessionHasErrors('entries.0.mark');
    }

    public function test_program_entries_that_cannot_be_saved_as_entered_are_rejected(): void
    {
        $this->fakeYoutube([]);
        $member = Member::create(['name' => 'ポン酢野郎']);
        $other = Member::create(['name' => 'なつぴょん']);
        $series = SpecialSeries::create(['name' => 'リレー', 'game_genre' => '']);
        $row = fn (Member $m, string $date = '') => ['member_id' => $m->id, 'video_url' => '', 'date' => $date];

        // 日付が分からない・2つある・同じ人が2行ある
        $this->addEntries($series, [$row($member)], ['program_name' => '企画'])->assertSessionHasErrors('program_name');
        $this->addEntries($series, [$row($member, '2025-01-04'), $row($other, '2025-01-05')], ['program_name' => '企画'])->assertSessionHasErrors('program_name');
        $this->addEntries($series, [$row($member, '2025-01-04'), $row($member)], ['program_name' => '企画'])->assertSessionHasErrors('program_name');
        // 企画名の無いゲーム・登録されていないゲーム
        Game::create(['name' => '雀魂']);
        $this->addEntries($series, [$row($member, '2025-01-04')], ['program_game' => '雀魂'])->assertSessionHasErrors('program_name');
        $this->addEntries($series, [$row($member, '2025-01-04')], ['program_name' => '企画', 'program_game' => '無いゲーム'])->assertSessionHasErrors('program_game');
        $this->assertSame(0, $series->sections()->count());

        // 日付は1行に入っていれば足りる
        $this->addEntries($series, [$row($member), $row($other, '2025-01-04')], ['program_name' => '企画'])->assertSessionHasNoErrors();
        $this->assertCount(2, $this->programsOn($series, '2025-01-04')['企画']->members);
    }

    public function test_program_name_and_game_can_be_changed_later(): void
    {
        $this->fakeYoutube([]);
        Game::create(['name' => '雀魂']);
        $member = Member::create(['name' => 'ポン酢野郎']);
        $series = SpecialSeries::create(['name' => 'リレー', 'game_genre' => '']);
        foreach (['企画A', '企画B', ''] as $name) {
            $this->addEntries($series, [['member_id' => $member->id, 'date' => '2025-01-04']], ['program_name' => $name])->assertSessionHasNoErrors();
        }
        $programs = $this->programsOn($series, '2025-01-04');
        $save = fn (ArchiveSection $section, string $name, string $game = '', ?SpecialSeries $in = null) => $this->post(
            route('admin.archives.special-series.sections.update', ['series' => $in ?? $series, 'section' => $section]),
            ['section_id' => $section->id, 'program_name' => $name, 'program_game' => $game]
        );

        $save($programs['企画A'], '麻雀', '雀魂')->assertSessionHasNoErrors();
        $this->assertSame(['麻雀', '雀魂'], [$programs['企画A']->fresh()->section_title, $programs['企画A']->fresh()->game_genre]);

        // 同じ日に同じ名前は作れない（企画名なしも1つだけ）。別のまとめからは直せない
        $save($programs['企画B'], '麻雀')->assertSessionHasErrors('program_name');
        $save($programs['企画B'], '')->assertSessionHasErrors('program_name');
        $save($programs['特別回'], '', '雀魂')->assertSessionHasErrors('program_name');
        $save($programs['企画B'], '別', '', SpecialSeries::create(['name' => '別', 'game_genre' => '']))->assertNotFound();
        $this->assertSame('企画B', $programs['企画B']->fresh()->section_title);

        // 企画名を空にすると、企画名の無い区切りに戻る（ゲームはまとめと同じ）
        $programs['特別回']->delete();
        $save($programs['企画A'], '')->assertSessionHasNoErrors();
        $this->assertSame(['特別回', ''], [$programs['企画A']->fresh()->section_title, $programs['企画A']->fresh()->game_genre]);
    }

    public function test_programs_show_up_on_admin_pages_and_in_the_site_export(): void
    {
        $this->fakeYoutube([]);
        $member = Member::create(['name' => 'ポン酢野郎']);
        $series = SpecialSeries::create(['name' => '24時間リレー', 'game_genre' => '']);
        foreach (['開会式', 'クイズ'] as $name) {
            $this->addEntries($series, [['member_id' => $member->id, 'date' => '2025-01-04', 'mark' => 'no_stream']], ['program_name' => $name]);
        }
        ['開会式' => $opening, 'クイズ' => $quiz] = $this->programsOn($series, '2025-01-04');
        // ゲーム欄が空の、1日だけの特別回
        ArchiveSection::create([
            'onedayarchive_id' => $this->archive('2025-01-10')->id, 'section_type' => 'special',
            'section_title' => '特別回', 'game_genre' => '', 'tournament_name' => '歌枠リレー',
        ])->members()->attach($member->id);

        $this->get(route('admin.archives.special-series.index'))->assertOk()->assertSee('1日・2企画・のべ2人');
        $this->get(route('admin.archives.special-series.show', $series))->assertOk()
            ->assertSeeInOrder(['配信日ごとの参加者', '開会式', '配信なし', 'クイズ']);
        $this->get(route('admin.archives.index', ['month' => '2025-01']))->assertOk()
            ->assertSee('24時間リレー（2企画）')->assertSee('歌枠リレー');
        $this->get(route('admin.archives.edit', ['date' => '2025-01-04']))->assertOk()
            ->assertSee('24時間リレー／開会式（1人）', false)->assertSee('24時間リレー／クイズ（1人）', false)
            ->assertSee("#series-section-{$quiz->id}", false)
            ->assertViewHas('specialTargetsForJs', fn (array $targets) => array_column($targets, 'key') === [
                "section-{$opening->id}", "section-{$quiz->id}", "series-{$series->id}",
            ] && (array) $targets[2]['members'] === []);

        $dir = sys_get_temp_dir() . '/series-export-' . uniqid();
        try {
            app(SiteExportService::class)->export($dir);
            $month = json_decode(File::get("{$dir}/archives/2025-01.json"), true);
        } finally {
            File::deleteDirectory($dir);
        }
        $this->assertSame(['開会式', 'クイズ'], array_column($month['days'][0]['sections'], 'title'));
        $this->assertSame(['24時間リレー', '24時間リレー'], array_column($month['days'][0]['sections'], 'tournament'));
        $this->assertSame(['2025-01-04'], $month['days'][0]['sections'][0]['series']['dates']);
    }
}
