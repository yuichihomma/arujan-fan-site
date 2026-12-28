<?php

namespace Tests\Feature\Archive;

use App\Models\Admin;
use App\Models\ArchiveSection;
use App\Models\Game;
use App\Models\Onedayarchive;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/**
 * ゲーム欄: 検索して選ぶ・無ければその場で登録（設計書11.6）。
 */
class GamePickerTest extends TestCase
{
    use RefreshDatabase;

    private const DATE = '2026-12-05';

    protected function setUp(): void
    {
        parent::setUp();

        $this->actingAs(new Admin(), 'admin');
        Game::create(['name' => 'スプラトゥーン3']);
        Game::create(['name' => 'Among Us']);
    }

    public function test_normalize_ignores_width_case_and_spaces(): void
    {
        $this->assertSame(Game::normalizeName('スプラトゥーン3'), Game::normalizeName(' スプラトゥーン３ '));
        $this->assertSame(Game::normalizeName('Among Us'), Game::normalizeName('ａｍｏｎｇ　ｕｓ'));
        $this->assertSame(Game::normalizeName('Among Us'), Game::normalizeName('AMONGUS'));
        $this->assertNotSame(Game::normalizeName('スプラトゥーン3'), Game::normalizeName('スプラトゥーン2'));
    }

    public function test_register_returns_existing_game_for_same_name_with_different_notation(): void
    {
        $this->postJson(route('admin.games.store'), ['name' => 'スプラトゥーン３'])
            ->assertOk()
            ->assertJson(['name' => 'スプラトゥーン3', 'created' => false]);

        $this->postJson(route('admin.games.store'), ['name' => ' 心臓人狼 '])
            ->assertOk()
            ->assertJson(['name' => '心臓人狼', 'created' => true]);

        $this->assertSame(3, Game::count());
    }

    public function test_day_edit_rejects_unregistered_game_but_keeps_unchanged_old_name(): void
    {
        $archive = Onedayarchive::create(['event_date' => self::DATE, 'official_title' => '', 'official_video_url' => '', 'thumbnail_url' => '', 'description' => '']);
        // 旧DBに、ゲームに無い名前が残っている区切り
        ArchiveSection::create(['onedayarchive_id' => $archive->id, 'section_type' => 'secondary', 'section_title' => '2次会', 'game_genre' => 'GeoGuesser']);

        $url = route('admin.archives.update', ['date' => self::DATE]);

        $this->post($url, ['loaded_fingerprint' => app(\App\Services\Archive\DayEditFingerprint::class)->forDate(self::DATE), 'sections' => ['primary' => ['genre' => 'スプラ3']]])
            ->assertSessionHasErrors('sections.primary.genre');

        $this->post($url, ['loaded_fingerprint' => app(\App\Services\Archive\DayEditFingerprint::class)->forDate(self::DATE), 'sections' => [
            'primary' => ['genre' => 'スプラトゥーン3'],
            'secondary' => ['genre' => 'GeoGuesser'], // 変えていないので保存できる
            'third' => ['genre' => ''],
        ]])->assertSessionHasNoErrors();

        $this->assertSame('スプラトゥーン3', $archive->sections()->where('section_type', 'primary')->value('game_genre'));
        $this->assertSame('GeoGuesser', $archive->sections()->where('section_type', 'secondary')->value('game_genre'));
    }

    public function test_special_update_rejects_unregistered_game(): void
    {
        $archive = Onedayarchive::create(['event_date' => self::DATE, 'official_title' => '', 'official_video_url' => '', 'thumbnail_url' => '', 'description' => '']);
        $special = ArchiveSection::create(['onedayarchive_id' => $archive->id, 'section_type' => 'special', 'section_title' => '特別回', 'game_genre' => 'アルジャン大運動会']);
        $url = route('admin.archives.special.update', ['section' => $special->id]);

        $this->post($url, ['game_genre' => '知らないゲーム'])->assertSessionHasErrors('game_genre');
        $this->post($url, ['game_genre' => 'アルジャン大運動会'])->assertSessionHasNoErrors();
        $this->post($url, ['game_genre' => 'Among Us'])->assertSessionHasNoErrors();

        $this->assertSame('Among Us', $special->fresh()->game_genre);
    }

    public function test_pages_show_the_game_picker(): void
    {
        $this->get(route('admin.archives.edit', ['date' => self::DATE]))
            ->assertOk()
            ->assertSee('id="primary-genre-select"', false)
            ->assertSee('game-picker-data', false)
            ->assertSee('Among Us', false);

        $this->get(route('admin.archives.special.index'))
            ->assertOk()
            ->assertSee('id="new-special-game-genre"', false);
    }
}
