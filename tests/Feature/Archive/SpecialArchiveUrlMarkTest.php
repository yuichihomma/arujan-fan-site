<?php

namespace Tests\Feature\Archive;

use App\Models\Admin;
use App\Models\ArchiveSection;
use App\Models\Member;
use App\Models\Onedayarchive;
use App\Services\Archive\ParticipantComputationService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/**
 * 特別回でも「配信なし」「URL有効期限切れ」「メンバー限定のためURLなし」の印を付けられる（設計書11.13）。
 */
class SpecialArchiveUrlMarkTest extends TestCase
{
    use RefreshDatabase;

    private const DATE = '2026-08-10';

    protected function setUp(): void
    {
        parent::setUp();
        $this->actingAs(new Admin(), 'admin');
    }

    private function special(array $members): ArchiveSection
    {
        $archive = Onedayarchive::create(['event_date' => self::DATE, 'official_title' => '', 'official_video_url' => '', 'thumbnail_url' => '', 'description' => '']);
        $section = ArchiveSection::create(['onedayarchive_id' => $archive->id, 'section_type' => 'special', 'section_title' => '特別回', 'game_genre' => '']);
        $section->members()->attach(collect($members)->pluck('id')->all());

        return $section;
    }

    public function test_update_saves_marks_and_clears_url(): void
    {
        $nero = Member::create(['name' => 'ねろちゃん']);
        $hata = Member::create(['name' => 'はたさこ']);
        $ponzu = Member::create(['name' => 'ポン酢野郎']);
        $section = $this->special([$nero, $hata, $ponzu]);

        $this->post(route('admin.archives.special.update', ['section' => $section->id]), [
            'members' => [
                // URLが残っていても、印を付けたら空にする。印が2つ来ても1つだけにする
                $nero->id => ['video_url' => 'https://www.twitch.tv/videos/1', 'url_expired' => '1', 'members_only' => '1'],
                $hata->id => ['no_stream' => '1'],
                $ponzu->id => ['video_url' => 'https://www.youtube.com/watch?v=aaaaaaaaaaa'],
            ],
        ])->assertSessionHasNoErrors();

        $pivots = $section->fresh()->members->keyBy('id')->map->pivot;
        $this->assertNull($pivots[$nero->id]->video_url);
        $this->assertTrue((bool) $pivots[$nero->id]->url_expired);
        $this->assertFalse((bool) $pivots[$nero->id]->members_only);
        $this->assertTrue((bool) $pivots[$hata->id]->no_stream);
        $this->assertSame('https://www.youtube.com/watch?v=aaaaaaaaaaa', $pivots[$ponzu->id]->video_url);
        $this->assertFalse((bool) $pivots[$ponzu->id]->url_expired);

        // 画面: 印のある人は「URL未入力」に数えず、チェックが入って出る
        $html = $this->get(route('admin.archives.special.index'))->assertOk()->getContent();
        $this->assertStringNotContainsString('URL未入力のメンバーが', $html);
        $this->assertMatchesRegularExpression('/name="members\[' . $nero->id . '\]\[url_expired\]" value="1"\s+data-mark="url_expired"[^>]*checked/', $html);
    }

    public function test_store_saves_mark_for_added_member(): void
    {
        $ponzu = Member::create(['name' => 'ポン酢野郎']);
        $nero = Member::create(['name' => 'ねろちゃん']);
        $section = $this->special([$ponzu]);

        $this->post(route('admin.archives.special.store'), [
            'event_date' => self::DATE,
            'members' => [$nero->id => ['selected' => '1', 'url_expired' => '1']],
        ])->assertSessionHasNoErrors();

        $this->assertTrue((bool) $section->fresh()->members->firstWhere('id', $nero->id)->pivot->url_expired);
    }

    public function test_fill_missing_urls_skips_marked_members(): void
    {
        $nero = Member::create(['name' => 'ねろちゃん']);
        $ponzu = Member::create(['name' => 'ポン酢野郎']);
        $section = $this->special([$ponzu]);
        $section->members()->attach($nero->id, ['url_expired' => true]);

        $this->mock(ParticipantComputationService::class, function ($mock) use ($ponzu) {
            $mock->shouldReceive('findMemberVideoForDate')->once()
                ->withArgs(fn ($member) => $member->id === $ponzu->id)->andReturn(null);
        });

        $this->postJson(route('admin.archives.special.fill-missing-urls', ['section' => $section->id]))
            ->assertOk()->assertJson(['filled' => 0, 'still_missing' => 1]);
    }
}
