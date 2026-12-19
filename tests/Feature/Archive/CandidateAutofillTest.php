<?php

namespace Tests\Feature\Archive;

use App\Models\Admin;
use App\Models\ArchiveCandidate;
use App\Models\ArchiveSection;
use App\Models\Member;
use App\Models\Onedayarchive;
use App\Services\Archive\CandidateAutofill;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/**
 * 確かな候補は、日別編集画面を開いた時点でフォームに入れておく（設計書11.17）。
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
        // 区切りが無い枠（2次会）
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

    public function test_day_without_archive_has_no_autofill(): void
    {
        $this->candidate('eeeeeeeeeee', 'りょもう', ['event_date' => '2025-06-30']);

        $this->assertSame([], app(CandidateAutofill::class)->forDate('2025-06-30'));
    }
}
