<?php

namespace Tests\Feature\Archive;

use App\Models\Admin;
use App\Models\ArchiveSection;
use App\Models\Game;
use App\Models\Member;
use App\Models\Onedayarchive;
use App\Services\Archive\DayEditFingerprint;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/**
 * 日別編集画面: 開いたあとに登録が変わっていたら、古い内容で上書きしない（設計書11.20）。
 */
class DayEditStaleSaveTest extends TestCase
{
    use RefreshDatabase;

    private const DATE = '2025-05-09';

    private ArchiveSection $section;

    private Member $hacchan;

    private Member $seto;

    protected function setUp(): void
    {
        parent::setUp();

        $this->actingAs(new Admin, 'admin');
        Game::create(['name' => 'Among Us']);
        $this->hacchan = Member::create(['name' => 'ハッチャン']);
        $this->seto = Member::create(['name' => '瀬戸あさひ']);

        $archive = Onedayarchive::create(['event_date' => self::DATE, 'official_title' => '', 'official_video_url' => '', 'thumbnail_url' => '', 'description' => '']);
        $this->section = ArchiveSection::create(['onedayarchive_id' => $archive->id, 'section_type' => 'primary', 'section_title' => '1次会', 'game_genre' => 'Among Us']);
        $this->section->members()->attach($this->hacchan->id, ['video_url' => 'https://www.youtube.com/watch?v=aaaaaaaaaaa']);
    }

    public function test_the_edit_page_carries_the_current_fingerprint(): void
    {
        $this->get(route('admin.archives.edit', ['date' => self::DATE]))
            ->assertOk()
            ->assertSee('name="loaded_fingerprint" id="loaded-fingerprint-input" value="'.$this->current().'"', false);
    }

    public function test_saving_is_refused_when_the_day_changed_after_the_page_was_opened(): void
    {
        $loaded = $this->current();
        $this->section->members()->attach($this->seto->id, ['no_stream' => true]);

        $this->saveOnlyHacchan($loaded)
            ->assertRedirect(route('admin.archives.edit', ['date' => self::DATE]))
            ->assertSessionHasErrors('loaded_fingerprint');

        $this->assertEqualsCanonicalizing(['ハッチャン', '瀬戸あさひ'], $this->names());

        $this->followingRedirects();
        $this->saveOnlyHacchan($loaded)->assertSee('保存していません');
    }

    public function test_changes_to_urls_marks_and_games_are_also_noticed(): void
    {
        $before = $this->current();

        $this->section->members()->updateExistingPivot($this->hacchan->id, ['video_url' => 'https://www.youtube.com/watch?v=bbbbbbbbbbb']);
        $url = $this->current();
        $this->section->members()->updateExistingPivot($this->hacchan->id, ['url_expired' => true]);
        $mark = $this->current();
        $this->section->update(['game_genre' => 'Muck']);
        $game = $this->current();

        $this->assertCount(4, array_unique([$before, $url, $mark, $game]));
    }

    public function test_saving_works_when_nothing_changed_even_if_the_status_or_review_mark_did(): void
    {
        $loaded = $this->current();
        Onedayarchive::where('event_date', self::DATE)->update(['status' => 'tentative']);
        $this->section->members()->updateExistingPivot($this->hacchan->id, ['needs_review' => true]);

        $this->saveOnlyHacchan($loaded)->assertSessionHasNoErrors()->assertSessionHas('success', '更新しました。');
    }

    public function test_the_page_can_still_be_saved_after_using_its_own_remove_and_absent_buttons(): void
    {
        $this->section->members()->attach($this->seto->id);
        $loaded = $this->current();

        foreach (['admin.archives.remove-member', 'admin.archives.mark-absent'] as $route) {
            $this->section->members()->syncWithoutDetaching([$this->seto->id]);
            $result = $this->postJson(route($route, ['date' => self::DATE]), ['section_type' => 'primary', 'member_id' => $this->seto->id])
                ->assertOk()
                ->json('fingerprint');

            $this->assertSame($loaded, $result['before']);
            $this->assertSame($this->current(), $result['after']);
            $this->assertNotSame($result['before'], $result['after']);
        }

        $this->saveOnlyHacchan($result['after'])->assertSessionHasNoErrors();
        $this->assertSame(['ハッチャン'], $this->names());
    }

    public function test_a_page_opened_before_this_check_existed_can_only_save_an_empty_day(): void
    {
        $this->post(route('admin.archives.update', ['date' => self::DATE]), [])->assertSessionHasErrors('loaded_fingerprint');
        $this->assertSame(['ハッチャン'], $this->names());

        $this->post(route('admin.archives.update', ['date' => '2025-05-10']), ['sections' => ['primary' => ['genre' => 'Among Us']]])
            ->assertSessionHasNoErrors();
    }

    private function current(): string
    {
        return app(DayEditFingerprint::class)->forDate(self::DATE);
    }

    private function saveOnlyHacchan(string $loaded)
    {
        return $this->post(route('admin.archives.update', ['date' => self::DATE]), [
            'loaded_fingerprint' => $loaded,
            'sections' => ['primary' => ['genre' => 'Among Us', 'members' => [
                $this->hacchan->id => ['selected' => 1, 'video_url' => 'https://www.youtube.com/watch?v=aaaaaaaaaaa'],
            ]]],
        ]);
    }

    private function names(): array
    {
        return $this->section->members()->pluck('name')->all();
    }
}
