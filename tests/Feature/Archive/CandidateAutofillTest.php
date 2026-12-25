<?php

namespace Tests\Feature\Archive;

use App\Models\Admin;
use App\Models\ArchiveCandidate;
use App\Models\ArchiveSection;
use App\Models\Game;
use App\Models\Member;
use App\Models\Onedayarchive;
use App\Services\Archive\CandidateAutofill;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/**
 * 確かな候補は、日別編集画面を開いた時点でフォームに入れておく（設計書11.17・11.18）。
 */
class CandidateAutofillTest extends TestCase
{
    use RefreshDatabase;

    private const DATE = '2025-07-01';

    private array $members = [];

    protected function setUp(): void
    {
        parent::setUp();

        $this->actingAs(new Admin(), 'admin');
        foreach (['りょもう', 'オシオン', 'ポン酢野郎', 'ハッチャン'] as $name) {
            $this->members[$name] = Member::create(['name' => $name]);
        }

        // 1次会の区切りだけ旧DBにある（ハッチャンが登録済み）
        $archive = Onedayarchive::create(['event_date' => self::DATE, 'official_title' => '', 'official_video_url' => '', 'thumbnail_url' => '', 'description' => '']);
        $section = ArchiveSection::create(['onedayarchive_id' => $archive->id, 'section_type' => 'primary', 'section_title' => '1次会', 'game_genre' => '']);
        $section->members()->attach($this->members['ハッチャン']->id, ['video_url' => 'https://www.youtube.com/watch?v=hhhhhhhhhhh']);
    }

    private function candidate(string $videoId, string $member, array $overrides = []): ArchiveCandidate
    {
        return ArchiveCandidate::create(array_merge([
            'video_id' => $videoId,
            'event_date' => self::DATE,
            'section_type' => 'primary',
            'member_id' => $this->members[$member]->id,
            'started_at' => self::DATE . ' 21:00:00',
            'title' => 'スプラ #アルジャン',
            'video_url' => "https://www.youtube.com/watch?v={$videoId}",
            'matched_in' => 'タイトル',
            'proposal' => 'アルジャン',
            'status' => ArchiveCandidate::STATUS_PENDING,
        ], $overrides));
    }

    private function autofill(): array
    {
        return app(CandidateAutofill::class)->forDate(self::DATE);
    }

    public function test_sure_candidate_is_autofilled_with_member_and_url_only(): void
    {
        $candidate = $this->candidate('aaaaaaaaaaa', 'りょもう', ['participant_member_ids' => [$this->members['オシオン']->id]]);

        $result = $this->autofill();

        $this->assertSame(['primary'], array_keys($result));
        $this->assertCount(1, $result['primary']);
        $this->assertSame($candidate->id, $result['primary'][0]['candidate_id']);
        $this->assertSame((string) $this->members['りょもう']->id, $result['primary'][0]['id']);
        $this->assertSame('https://www.youtube.com/watch?v=aaaaaaaaaaa', $result['primary'][0]['video_url']);
    }

    public function test_candidates_not_meeting_the_conditions_are_not_autofilled(): void
    {
        // 判定案が要確認
        $this->candidate('b1', 'りょもう', ['proposal' => '要確認']);
        // タイトルに「アルジャン」が無い（概要欄だけ）
        $this->candidate('b2', 'オシオン', ['title' => 'スプラ', 'matched_in' => '概要欄']);
        // 保留
        $this->candidate('b3', 'ポン酢野郎', ['status' => ArchiveCandidate::STATUS_HELD]);
        // 本人が登録済み
        $this->candidate('b4', 'ハッチャン');
        // 区切りが無い枠（2次会）で、1人だけ
        $this->candidate('b5', 'りょもう', ['section_type' => 'secondary', 'video_id' => 'b5']);
        // 特別回・時間帯外
        $this->candidate('b6', 'オシオン', ['section_type' => 'special']);
        $this->candidate('b7', 'ポン酢野郎', ['section_type' => null]);

        $this->assertSame([], $this->autofill());
    }

    public function test_two_candidates_of_same_member_in_same_section_are_left_to_human(): void
    {
        $this->candidate('c1', 'りょもう');
        $this->candidate('c2', 'りょもう', ['proposal' => '要確認']);

        $this->assertSame([], $this->autofill());

        // 片方を却下すれば、残りの1件は入れる
        ArchiveCandidate::where('video_id', 'c2')->update(['status' => ArchiveCandidate::STATUS_REJECTED]);
        $this->assertCount(1, $this->autofill()['primary']);
    }

    public function test_edit_page_sends_autofill_without_changing_db(): void
    {
        $candidate = $this->candidate('ddddddddddd', 'りょもう');

        $this->get(route('admin.archives.edit', ['date' => self::DATE]))
            ->assertOk()
            ->assertSee('autofill-banner', false)
            ->assertSee('"autofill":{"primary":[{"candidate_id":' . $candidate->id, false);

        // 開いただけでは確定データも判定も変わらない
        $this->assertSame(ArchiveCandidate::STATUS_PENDING, $candidate->fresh()->status);
        $this->assertDatabaseMissing('archive_section_member', ['member_id' => $this->members['りょもう']->id]);
    }

    // ---- 区切りがまだ無い枠（設計書11.18） ----

    private const NEW_DATE = '2025-06-30';

    private function newDayCandidate(string $videoId, string $member, array $overrides = []): ArchiveCandidate
    {
        return $this->candidate($videoId, $member, array_merge(['event_date' => self::NEW_DATE], $overrides));
    }

    private function forNewDay(): array
    {
        return app(CandidateAutofill::class)->forDate(self::NEW_DATE);
    }

    public function test_unregistered_day_is_autofilled_only_with_two_or_more_members(): void
    {
        $this->newDayCandidate('n1', 'りょもう');
        // 要確認の人は人数に数えない
        $this->newDayCandidate('n2', 'ハッチャン', ['proposal' => '要確認']);
        $this->assertSame([], $this->forNewDay());

        $this->newDayCandidate('n3', 'オシオン');
        // 2次会は1人だけなので入れない
        $this->newDayCandidate('n4', 'りょもう', ['section_type' => 'secondary']);

        $result = $this->forNewDay();
        $this->assertSame(['primary'], array_keys($result));
        $this->assertSame(['りょもう', 'オシオン'], array_column($result['primary'], 'name'));

        // 画面を開いただけでは、日も区切りも作らない
        $this->get(route('admin.archives.edit', ['date' => self::NEW_DATE]))->assertOk();
        $this->assertDatabaseMissing('onedayarchives', ['event_date' => self::NEW_DATE]);
    }

    public function test_missing_section_on_registered_day_needs_two_members(): void
    {
        $this->candidate('m1', 'りょもう', ['section_type' => 'secondary']);
        $this->assertSame([], $this->autofill());

        $this->candidate('m2', 'オシオン', ['section_type' => 'secondary']);
        $this->assertCount(2, $this->autofill()['secondary']);
    }

    public function test_no_stream_day_is_not_autofilled(): void
    {
        $this->newDayCandidate('s1', 'りょもう');
        $this->newDayCandidate('s2', 'オシオン');
        Onedayarchive::create(['event_date' => self::NEW_DATE, 'no_stream' => true, 'official_title' => '', 'official_video_url' => '', 'thumbnail_url' => '', 'description' => '']);

        $this->assertSame([], $this->forNewDay());
    }

    public function test_day_with_registered_special_is_not_autofilled(): void
    {
        $this->newDayCandidate('p1', 'りょもう');
        $this->newDayCandidate('p2', 'オシオン');
        $archive = Onedayarchive::create(['event_date' => self::NEW_DATE, 'official_title' => '', 'official_video_url' => '', 'thumbnail_url' => '', 'description' => '']);
        $special = ArchiveSection::create(['onedayarchive_id' => $archive->id, 'section_type' => 'special', 'section_title' => '大運動会', 'game_genre' => '']);

        // 参加者がいない特別回は、登録済みとみなさない
        $this->assertCount(2, $this->forNewDay()['primary']);

        $special->members()->attach($this->members['ハッチャン']->id);
        $this->assertSame([], $this->forNewDay());
    }

    // ---- ゲームの推定（設計書11.18） ----

    private function gameFor(array $titles, array $registered = ['Among Us', 'Among Us 3D', 'VALORANT', 'just volleyball']): ?string
    {
        Game::query()->delete();
        foreach ($registered as $name) {
            Game::create(['name' => $name]);
        }

        return app(CandidateAutofill::class)->gamesFor([
            'primary' => array_map(fn (string $title) => ['title' => $title], $titles),
        ])['primary'] ?? null;
    }

    public function test_game_is_filled_when_half_or_more_titles_agree(): void
    {
        $this->assertSame('Among Us', $this->gameFor(['【AmongUs】#アルジャン', '【アモアス】アルジャン', '窓の写った僕 #アルジャン']));
        // ちょうど半分
        $this->assertSame('just volleyball', $this->gameFor(['【Just volleyball】#アルジャン', '【JUSTVOLLEYBALL】#アルジャン']));
    }

    public function test_game_is_left_empty_when_not_sure(): void
    {
        // 2026-12-19の2次会: Moon Sweepers が未登録で、1人だけ VALORANT
        $this->assertNull($this->gameFor(['Moon Sweepers #アルジャン', '【Moon Sweepers】#アルジャン', 'Moon Sweepers アルジャン', '【VALORANT】#アルジャン']));
        // 同数
        $this->assertNull($this->gameFor(['【VALORANT】#アルジャン', '【Among Us】#アルジャン']));
        // 1つのタイトルに2つのゲーム
        $this->assertNull($this->gameFor(['【アルジャン】Among Us → Just volleyball']));
        // どのタイトルからも分からない。「Among Us」を代わりに入れない
        $this->assertNull($this->gameFor(['メリージャンクリスマス #アルジャン', '#アルジャン']));
        // 別名で当たっても、ゲームに登録が無い
        $this->assertNull($this->gameFor(['【ヴァロ】#アルジャン'], ['Among Us']));
    }

    public function test_longer_game_name_wins_over_the_name_inside_it(): void
    {
        $this->assertSame('Among Us 3D', $this->gameFor(['【Among Us 3D】#アルジャン']));
        $this->assertSame('Among Us', $this->gameFor(['【Among Us】#アルジャン']));
    }

    public function test_edit_page_sends_inferred_game_and_saving_registers_day(): void
    {
        Game::create(['name' => 'Among Us']);
        $a = $this->newDayCandidate('ggggggggggg', 'りょもう', ['title' => '【AmongUs】#アルジャン']);
        $b = $this->newDayCandidate('iiiiiiiiiii', 'オシオン', ['title' => '【アモアス】#アルジャン']);
        $url = route('admin.archives.edit', ['date' => self::NEW_DATE]);

        $this->get($url)->assertOk()->assertSee('"autofillGames":{"primary":"Among Us"}', false);
        // 保存でエラーになって戻ったときは、人が空にした欄に入れ直さない
        $this->withSession(['_old_input' => ['sections' => ['primary' => ['genre' => '']]]])
            ->get($url)->assertOk()->assertSee('"autofillGames":{}', false);

        $this->post(route('admin.archives.update', ['date' => self::NEW_DATE]), [
            'sections' => ['primary' => ['genre' => 'Among Us', 'members' => [
                $a->member_id => ['selected' => 1, 'video_url' => $a->video_url],
                $b->member_id => ['selected' => 1, 'video_url' => $b->video_url],
            ]]],
            'approved_candidates' => [$a->id, $b->id],
        ])->assertRedirect()->assertSessionHasNoErrors();

        $section = Onedayarchive::where('event_date', self::NEW_DATE)->firstOrFail()->sections()->where('section_type', 'primary')->firstOrFail();
        $this->assertSame('Among Us', $section->game_genre);
        $this->assertCount(2, $section->members);
        $this->assertSame(ArchiveCandidate::STATUS_APPROVED, $a->fresh()->status);
    }
}
