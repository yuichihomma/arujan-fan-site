<?php

namespace Tests\Feature\Archive;

use App\Models\Admin;
use App\Models\Game;
use App\Models\ArchiveSection;
use App\Models\Member;
use App\Models\Onedayarchive;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/**
 * 通常アーカイブ編集画面は特別回のある日付でも保存できるため、
 * 通常回を保存した後でも、既存の特別回への「参加者を追加」が拒否されないことを確認する。
 */
class SpecialArchiveAdditionalRegistrationTest extends TestCase
{
    use RefreshDatabase;

    private const DATE = '2026-08-10';

    protected function setUp(): void
    {
        parent::setUp();

        $this->actingAs(new Admin(), 'admin');
    }

    private function member(string $name): Member
    {
        return Member::create(['name' => $name]);
    }

    private function sectionWithMembers(Onedayarchive $archive, string $type, array $members): ArchiveSection
    {
        $section = ArchiveSection::create([
            'onedayarchive_id' => $archive->id,
            'section_type' => $type,
            'section_title' => $type,
            'game_genre' => '',
        ]);
        $section->members()->attach(collect($members)->pluck('id')->all());

        return $section;
    }

    private function archive(): Onedayarchive
    {
        return Onedayarchive::create([
            'event_date' => self::DATE,
            'official_title' => '',
            'official_video_url' => '',
            'thumbnail_url' => '',
            'description' => '',
        ]);
    }

    public function test_existing_special_accepts_additional_member_even_if_normal_content_exists(): void
    {
        $ponzu = $this->member('ポン酢野郎');
        $natsu = $this->member('なつぴょん');
        $guest = $this->member('オシオン');

        $archive = $this->archive();
        $special = $this->sectionWithMembers($archive, 'special', [$ponzu, $natsu]);
        $this->sectionWithMembers($archive, 'primary', [$ponzu, $natsu]);
        Game::create(['name' => 'Among Us']); // ゲーム欄は登録済みのゲームだけ保存できる（設計書11.6）

        $response = $this->post(route('admin.archives.special.store'), [
            'event_date' => self::DATE,
            'game_genre' => 'Among Us',
            'tournament_name' => 'アルジャン大運動会',
            'members' => [$guest->id => ['selected' => '1', 'video_url' => '']],
        ]);

        $response->assertSessionHasNoErrors();
        $this->assertTrue($special->fresh()->members->contains($guest));
        $this->assertCount(3, $special->fresh()->members);
    }

    public function test_new_special_is_still_rejected_on_a_normal_only_day(): void
    {
        $ponzu = $this->member('ポン酢野郎');
        $natsu = $this->member('なつぴょん');

        $archive = $this->archive();
        $this->sectionWithMembers($archive, 'primary', [$ponzu, $natsu]);

        $response = $this->post(route('admin.archives.special.store'), [
            'event_date' => self::DATE,
            'members' => [
                $ponzu->id => ['selected' => '1'],
                $natsu->id => ['selected' => '1'],
            ],
        ]);

        $response->assertSessionHasErrors('event_date');
        $this->assertFalse($archive->sections()->where('section_type', 'special')->exists());
    }
}
