<?php

namespace Tests\Feature\Archive;

use App\Models\Admin;
use App\Models\ArchiveCandidate;
use App\Models\ArchiveSection;
use App\Models\ArchiveSectionAbsentMember;
use App\Models\Game;
use App\Models\Member;
use App\Models\Onedayarchive;
use App\Services\Archive\CandidateAutofill;
use App\Services\Archive\Contracts\PlatformArchiveFetcher;
use App\Services\Archive\DayEditFingerprint;
use App\Services\Archive\DesignSheetImportService;
use App\Services\Archive\ParticipantComputationService;
use App\Services\Archive\ParticipantNameExtractor;
use App\Services\GameGenreInferenceService;
use App\Services\Site\SiteExportService;
use App\Services\YoutubeMemberArchiveSyncService;
use Carbon\Carbon;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Http;
use Mockery;
use Tests\TestCase;

/**
 * 同じ日の2次会を、別のゲームをした組ごとに分ける（設計書11.24）。
 */
class SplitSecondaryTest extends TestCase
{
    use RefreshDatabase;

    private const DATE = '2025-04-22';

    private Onedayarchive $archive;

    private ArchiveSection $first;

    /** @var array<string, int> */
    private array $ids = [];

    protected function setUp(): void
    {
        parent::setUp();

        $this->actingAs(new Admin, 'admin');
        foreach (['neighbors', 'マリオカート', 'Among Us'] as $game) {
            Game::create(['name' => $game]);
        }
        foreach (['ハッチャン', '瀬戸あさひ', 'なつぴょん', 'GEN'] as $name) {
            $this->ids[$name] = Member::create(['name' => $name])->id;
        }

        $this->archive = Onedayarchive::create(['event_date' => self::DATE, 'official_title' => '', 'official_video_url' => '', 'thumbnail_url' => '', 'description' => '']);
        $this->first = $this->section('secondary', 'neighbors', ['ハッチャン' => 'aaaaaaaaaaa', '瀬戸あさひ' => 'bbbbbbbbbbb']);
    }

    public function test_a_second_group_is_saved_next_to_the_first_and_a_member_can_be_in_both(): void
    {
        $this->save(['secondary' => $this->input($this->first), 'secondary-new' => $this->group('マリオカート', ['なつぴょん' => 'ccccccccccc', '瀬戸あさひ' => 'bbbbbbbbbbb'])])
            ->assertSessionHasNoErrors();

        $this->assertSame([
            ['neighbors', ['ハッチャン' => $this->url('aaaaaaaaaaa'), '瀬戸あさひ' => $this->url('bbbbbbbbbbb')]],
            ['マリオカート', ['瀬戸あさひ' => $this->url('bbbbbbbbbbb'), 'なつぴょん' => $this->url('ccccccccccc')]],
        ], $this->registered());
        $this->assertSame($this->first->id, $this->archive->fresh()->groupsOf('secondary')->first()->id);

        // 登録済みの2組目を直しても、枠は増えず、1組目も変わらない
        $second = $this->second();
        $this->save(['secondary' => $this->input($this->first), "secondary-{$second->id}" => $this->group('マリオカート', ['GEN' => 'ddddddddddd'])])
            ->assertSessionHasNoErrors();

        $this->assertSame([
            ['neighbors', ['ハッチャン' => $this->url('aaaaaaaaaaa'), '瀬戸あさひ' => $this->url('bbbbbbbbbbb')]],
            ['マリオカート', ['GEN' => $this->url('ddddddddddd')]],
        ], $this->registered());
        $this->assertSame($second->id, $this->second()->id);
    }

    public function test_an_unused_new_group_and_a_group_that_was_not_sent_change_nothing(): void
    {
        // 「もう1組足す」を押していない画面からも、空の secondary-new は送られてくる
        $this->save(['secondary' => $this->input($this->first), 'secondary-new' => ['genre' => '']])->assertSessionHasNoErrors();
        $this->assertCount(1, $this->registered());

        $this->section('secondary', 'マリオカート', ['なつぴょん' => 'ccccccccccc']);
        $this->save(['secondary' => $this->input($this->first)])->assertSessionHasNoErrors();
        $this->assertSame(['neighbors', 'マリオカート'], array_column($this->registered(), 0));
        $this->assertSame(['なつぴょん'], array_keys($this->registered()[1][1]));
    }

    public function test_the_first_group_is_created_before_the_second_on_an_empty_day(): void
    {
        $this->post(route('admin.archives.update', ['date' => '2025-04-23']), ['sections' => [
            'secondary-new' => $this->group('マリオカート', ['なつぴょん' => 'ccccccccccc']),
            'secondary' => $this->group('neighbors', ['ハッチャン' => 'aaaaaaaaaaa']),
        ]])->assertSessionHasNoErrors();

        $this->assertSame(['neighbors', 'マリオカート'], Onedayarchive::whereDate('event_date', '2025-04-23')->sole()->groupsOf('secondary')->pluck('game_genre')->all());
    }

    public function test_remove_and_absent_only_touch_the_group_that_was_pressed(): void
    {
        $second = $this->section('secondary', 'マリオカート', ['瀬戸あさひ' => 'bbbbbbbbbbb', 'なつぴょん' => 'ccccccccccc', 'GEN' => 'ddddddddddd']);
        $press = fn (string $route, string $name, ?string $key) => $this->postJson(route("admin.archives.{$route}", ['date' => self::DATE]), [
            'section_type' => 'secondary', 'member_id' => $this->ids[$name], 'section_key' => $key,
        ]);

        // まだ保存していない組と、見つからない組では、登録済みの人を外さない
        $press('mark-absent', '瀬戸あさひ', 'secondary-new')->assertOk();
        $press('remove-member', '瀬戸あさひ', 'secondary-99999')->assertNotFound();
        $this->assertSame([2, 3], array_map(fn ($g) => count($g[1]), $this->registered()));

        $press('remove-member', '瀬戸あさひ', "secondary-{$second->id}")->assertOk();
        $this->assertSame(['ハッチャン', '瀬戸あさひ'], array_keys($this->registered()[0][1]));
        $this->assertSame(['なつぴょん', 'GEN'], array_keys($this->registered()[1][1]));

        $press('mark-absent', 'GEN', "secondary-{$second->id}")->assertOk();
        $this->assertSame(['なつぴょん'], array_keys($this->registered()[1][1]));
        $this->assertTrue(ArchiveSectionAbsentMember::where('section_type', 'secondary')->where('member_id', $this->ids['GEN'])->exists());

        $press('remove-member', 'ハッチャン', 'secondary')->assertOk();
        $this->assertSame(['瀬戸あさひ'], array_keys($this->registered()[0][1]));
        $this->assertSame(['なつぴょん'], array_keys($this->registered()[1][1]));
    }

    public function test_saving_is_refused_when_only_the_other_group_changed(): void
    {
        $alone = $this->fingerprint();
        $second = $this->section('secondary', 'マリオカート', ['なつぴょん' => 'ccccccccccc']);
        $loaded = $this->fingerprint();
        $this->assertNotSame($alone, $loaded);

        $second->members()->attach($this->ids['GEN'], ['no_stream' => true]);
        $this->save(['secondary' => $this->input($this->first), "secondary-{$second->id}" => $this->group('マリオカート', ['なつぴょん' => 'ccccccccccc'])], $loaded)
            ->assertSessionHasErrors('loaded_fingerprint');
        $this->assertSame(['なつぴょん', 'GEN'], array_keys($this->registered()[1][1]));
    }

    public function test_a_group_without_participants_disappears_but_the_first_one_stays(): void
    {
        $second = $this->section('secondary', 'マリオカート', ['なつぴょん' => 'ccccccccccc']);
        $this->save(['secondary' => ['genre' => ''], "secondary-{$second->id}" => $this->group('マリオカート', ['なつぴょん' => 'ccccccccccc'])])->assertSessionHasNoErrors();
        $this->assertSame([['', []], ['マリオカート', ['なつぴょん' => $this->url('ccccccccccc')]]], $this->registered());

        // Among Usの成績が付いている組は、成績ごと消えてしまうので止める
        DB::table('amongus_records')->insert(['archive_section_id' => $second->id, 'created_at' => now(), 'updated_at' => now()]);
        $this->save(["secondary-{$second->id}" => ['genre' => 'マリオカート']])->assertSessionHasErrors("sections.secondary-{$second->id}.genre");
        DB::table('amongus_records')->delete();

        $this->save(["secondary-{$second->id}" => ['genre' => 'マリオカート']])->assertSessionHasNoErrors();
        $this->assertSame([['', []]], $this->registered());
    }

    public function test_groups_that_cannot_be_told_apart_or_found_are_rejected(): void
    {
        $other = Onedayarchive::create(['event_date' => '2025-04-23', 'official_title' => '', 'official_video_url' => '', 'thumbnail_url' => '', 'description' => '']);
        $otherSection = ArchiveSection::create(['onedayarchive_id' => $other->id, 'section_type' => 'secondary', 'game_genre' => 'マリオカート']);
        $before = $this->registered();
        $people = ['なつぴょん' => 'ccccccccccc'];

        foreach ([
            'ゲームが無い' => ['secondary-new' => $this->group('', $people)],
            '参加者がいない' => ['secondary-new' => ['genre' => 'マリオカート']],
            '未登録のゲーム' => ['secondary-new' => $this->group('知らないゲーム', $people)],
            '1組目と同じゲーム' => ['secondary-new' => $this->group('neighbors', $people)],
            '1組目を2組目として送る' => ["secondary-{$this->first->id}" => $this->group('マリオカート', $people)],
            'ほかの日の枠' => ["secondary-{$otherSection->id}" => $this->group('マリオカート', $people)],
            '分けられない種類' => ['primary-new' => $this->group('マリオカート', $people)],
        ] as $case => $sections) {
            $response = $this->save(['secondary' => $this->input($this->first)] + $sections);
            $this->assertNotEmpty(session('errors')?->all(), $case);
            $this->assertSame($before, $this->registered(), $case);
            $response->assertRedirect();
            session()->flush();
        }

        // 送られてこなかった組と同じゲームにもできない
        $this->section('secondary', 'マリオカート', $people);
        $this->save(['secondary' => $this->input($this->first), 'secondary-new' => $this->group('マリオカート', ['GEN' => 'ddddddddddd'])])
            ->assertSessionHasErrors('sections.secondary.genre');
    }

    public function test_candidates_are_not_put_into_a_split_secondary_automatically(): void
    {
        foreach (['secondary' => 'なつぴょん', 'third' => 'GEN'] as $type => $name) {
            ArchiveCandidate::create(['video_id' => "video{$type}", 'event_date' => self::DATE, 'section_type' => $type, 'member_id' => $this->ids[$name], 'started_at' => self::DATE.' 23:40:00',
                'title' => 'マリカ #アルジャン', 'video_url' => $this->url("video{$type}"), 'matched_in' => 'タイトル', 'proposal' => 'アルジャン', 'status' => ArchiveCandidate::STATUS_PENDING]);
        }
        $this->section('third', '', []);
        $autofill = fn () => array_keys(app(CandidateAutofill::class)->forDate(self::DATE));

        $this->assertEqualsCanonicalizing(['secondary', 'third'], $autofill());
        $this->section('secondary', 'マリオカート', []);
        $this->assertSame(['third'], $autofill());
    }

    public function test_participants_are_not_extracted_for_a_split_secondary(): void
    {
        config(['services.youtube.api_key' => 'test-key']);
        Http::fake(['*' => Http::response(['items' => []])]);
        $rows = fn (string $name, string $other) => collect([[
            'video_id' => $name, 'url' => "https://youtu.be/{$name}", 'title' => 'アルジャン', 'description' => "参加者\n{$other}", 'published_at' => Carbon::parse(self::DATE.' 23:40:00'),
            'is_live_archive' => true, 'date' => self::DATE, 'platform' => 'youtube', 'member_id' => $this->ids[$name], 'member_name' => $name,
        ]]);
        $fetcher = Mockery::mock(PlatformArchiveFetcher::class);
        $fetcher->shouldReceive('platform')->andReturn('youtube');
        $fetcher->shouldReceive('supports')->andReturn(true);
        $fetcher->shouldReceive('fetchCandidates')->andReturnUsing(fn (Member $m) => match ($m->name) {
            '瀬戸あさひ' => $rows('瀬戸あさひ', 'なつぴょん'), 'なつぴょん' => $rows('なつぴょん', '瀬戸あさひ'), default => collect(),
        });
        $service = new ParticipantComputationService([$fetcher], new ParticipantNameExtractor(), new GameGenreInferenceService(), new YoutubeMemberArchiveSyncService());
        $this->first->members()->detach();
        Member::whereIn('name', ['瀬戸あさひ', 'なつぴょん'])->update(['youtube_channel_id' => 'UC_x']);
        $compute = fn () => $service->computeForDate(Carbon::parse(self::DATE)->startOfDay())['secondary'];

        $this->assertEqualsCanonicalizing(['瀬戸あさひ', 'なつぴょん'], array_column($compute()['members'], 'name'));
        $this->section('secondary', 'マリオカート', ['GEN' => 'ddddddddddd']);
        $this->assertSame(['genre' => null, 'members' => []], $compute());
    }

    public function test_design_sheet_import_skips_a_split_secondary(): void
    {
        $this->section('secondary', 'マリオカート', ['なつぴょん' => 'ccccccccccc']);
        $this->mock(DesignSheetImportService::class)->shouldReceive('fetchArujanRows')->andReturn(['skipped' => [], 'rows' => collect([
            ['event_date' => self::DATE, 'url' => $this->url('aaaaaaaaaaa'), 'section_types' => ['secondary']],
            ['event_date' => self::DATE, 'url' => $this->url('zzzzzzzzzzz'), 'section_types' => ['secondary']],
        ])]);
        $before = $this->registered();

        $this->artisan('archives:import-design-sheet', ['--member' => ['ハッチャン'], '--overwrite' => true])
            ->expectsOutputToContain('組が分かれている日なので飛ばしました')
            ->expectsOutputToContain('registered=0 already_ok=1 conflicts=1')
            ->assertSuccessful();
        $this->assertSame($before, $this->registered());
    }

    public function test_game_autofill_does_not_make_two_groups_the_same_game(): void
    {
        $this->section('secondary', 'Among Us', ['なつぴょん' => 'ccccccccccc']);
        $this->mock(YoutubeMemberArchiveSyncService::class)->shouldReceive('fetchVideosByUrls')->andReturn(collect([['title' => 'x']]));
        $this->mock(GameGenreInferenceService::class)->shouldReceive('inferFromVideos')->andReturn('neighbors');

        $this->post(route('admin.archives.autofill-games', ['date' => self::DATE]))->assertRedirect();
        $this->assertSame(['neighbors', 'Among Us'], array_column($this->registered(), 0));
    }

    public function test_admin_pages_show_every_group(): void
    {
        $page = fn () => $this->get(route('admin.archives.edit', ['date' => self::DATE]))->assertOk();
        $import = fn () => preg_replace('/\s+/u', ' ', $this->get(route('admin.archive-import.index'))->assertOk()->getContent());

        // 組が1つの日は、今までどおり「2次会」とだけ出す
        $page()->assertDontSee('2次会（1組目）')->assertSee('2次会にもう1組足す')->assertSee('id="secondary-new-section-row" class="grid grid-cols-4 border-t border-gray-300"  style="display: none"', false);
        $this->assertStringContainsString('2次会 （2人）', $import());

        $second = $this->section('secondary', 'マリオカート', ['なつぴょん' => 'ccccccccccc']);
        $page()->assertSee('2次会（1組目）')->assertSee('2次会（2組目）')->assertSee('2次会（3組目）')->assertSee("name=\"sections[secondary-{$second->id}][genre]\"", false);
        $this->get(route('admin.archives.index', ['month' => '2025-04']))->assertOk()->assertSeeInOrder(['title="neighbors"', 'title="マリオカート"'], false);
        $this->assertStringContainsString('2次会（neighbors） （2人）', $import());
        $this->assertStringContainsString('2次会（マリオカート） （1人）', $import());
    }

    public function test_site_export_contains_both_groups_in_order(): void
    {
        $this->section('secondary', 'マリオカート', ['なつぴょん' => 'ccccccccccc']);
        $dir = sys_get_temp_dir().'/split-export-'.uniqid();

        try {
            app(SiteExportService::class)->export($dir);
            $sections = json_decode(File::get("{$dir}/archives/2025-04.json"), true)['days'][0]['sections'];
        } finally {
            File::deleteDirectory($dir);
        }

        $this->assertSame([['2次会', 'neighbors', null, 2], ['2次会', 'マリオカート', null, 1]], array_map(fn ($s) => [$s['label'], $s['game'], $s['title'], count($s['members'])], $sections));
    }

    /** @param array<string, string> $people 名前 => 動画ID */
    private function section(string $type, string $game, array $people): ArchiveSection
    {
        $section = ArchiveSection::create(['onedayarchive_id' => $this->archive->id, 'section_type' => $type, 'section_title' => $type === 'secondary' ? '2次会' : '3次会', 'game_genre' => $game]);
        foreach ($people as $name => $videoId) {
            $section->members()->attach($this->ids[$name], ['video_url' => $this->url($videoId)]);
        }

        return $section;
    }

    private function group(string $game, array $people): array
    {
        return ['genre' => $game, 'members' => collect($people)->mapWithKeys(fn ($videoId, $name) => [$this->ids[$name] => ['selected' => 1, 'video_url' => $this->url($videoId)]])->all()];
    }

    /** 登録済みの内容をそのまま送る形 */
    private function input(ArchiveSection $section): array
    {
        return ['genre' => $section->game_genre, 'members' => $section->members()->get()->mapWithKeys(fn (Member $m) => [$m->id => ['selected' => 1, 'video_url' => $m->pivot->video_url]])->all()];
    }

    private function save(array $sections, ?string $loaded = null)
    {
        return $this->post(route('admin.archives.update', ['date' => self::DATE]), ['loaded_fingerprint' => $loaded ?? $this->fingerprint(), 'sections' => $sections]);
    }

    private function fingerprint(): string
    {
        return app(DayEditFingerprint::class)->forDate(self::DATE);
    }

    private function second(): ArchiveSection
    {
        return $this->archive->fresh()->groupsOf('secondary')[1];
    }

    /** 2次会の組を登録した順に [ゲーム, [名前 => 動画URL]]（名前はメンバーのID順） */
    private function registered(): array
    {
        return $this->archive->fresh()->groupsOf('secondary')
            ->map(fn (ArchiveSection $s) => [(string) $s->game_genre, $s->members->sortBy('id')->mapWithKeys(fn (Member $m) => [$m->name => $m->pivot->video_url])->all()])->all();
    }

    private function url(string $id): string
    {
        return "https://www.youtube.com/watch?v={$id}";
    }
}
