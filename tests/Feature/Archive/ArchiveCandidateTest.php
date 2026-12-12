<?php

namespace Tests\Feature\Archive;

use App\Models\Admin;
use App\Models\ArchiveCandidate;
use App\Models\Member;
use App\Services\Archive\CandidateImportService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/**
 * 候補ポップアップ（設計書11章）: 判定案CSVの取り込み、日別編集画面での表示、却下・保留、保存したときの承認。
 */
class ArchiveCandidateTest extends TestCase
{
    use RefreshDatabase;

    private const DATE = '2026-12-05';

    private const HEADER = '推定配信日,開始(JST),メンバー,一致箇所,種別,長さ,タイトル,URL,判定案,要確認の理由,推定配信枠,推定参加者,根拠,旧DBの同枠参加者,承認';

    protected function setUp(): void
    {
        parent::setUp();

        $this->actingAs(new Admin(), 'admin');
        foreach (['りょもう', 'オシオン', 'ポン酢野郎', 'ハッチャン'] as $name) {
            Member::create(['name' => $name]);
        }
    }

    private function csv(array $lines): string
    {
        $path = tempnam(sys_get_temp_dir(), 'cand');
        file_put_contents($path, "\xEF\xBB\xBF" . self::HEADER . "\n" . implode("\n", $lines) . "\n");

        return $path;
    }

    private function importSample(): array
    {
        return app(CandidateImportService::class)->import($this->csv([
            '2026-12-05,2026-12-05 21:01,りょもう,タイトル,配信,5:45:44,スプラ #アルジャン,https://www.youtube.com/watch?v=724VyGCdBJ8,アルジャン,,1次会,りょもう、オシオン、ポン酢野郎、月火さらダ,自分の概要欄に名前,,',
            '2026-12-05,2026-12-05 15:30,オシオン,タイトル,配信,0:20:00,歌枠 #アルジャン,https://www.youtube.com/watch?v=bbbbbbbbbbb,要確認,開始時刻が通常の時間帯外,時間帯外,オシオン,,,',
            '2026-12-05,2026-12-05 21:01,知らない人,タイトル,配信,1:00:00,x,https://www.youtube.com/watch?v=ccccccccccc,アルジャン,,1次会,知らない人,,,',
        ]));
    }

    public function test_import_creates_candidates_and_keeps_human_decisions_on_reimport(): void
    {
        $result = $this->importSample();

        $this->assertSame(2, $result['created']);
        $this->assertSame(['知らない人' => 1], $result['skipped_unknown_member']);
        $this->assertSame(1, $result['unknown_participants']['月火さらダ']);

        $candidate = ArchiveCandidate::where('video_id', '724VyGCdBJ8')->first();
        $this->assertSame('primary', $candidate->section_type);
        $this->assertCount(3, $candidate->participant_member_ids);
        $this->assertSame('月火さらダ', $candidate->unknown_participants);
        $this->assertNull(ArchiveCandidate::where('video_id', 'bbbbbbbbbbb')->first()->section_type);

        $candidate->update(['status' => ArchiveCandidate::STATUS_REJECTED, 'decided_at' => now()]);

        $again = $this->importSample();
        $this->assertSame(0, $again['created']);
        $this->assertSame(2, $again['updated']);
        $this->assertSame(ArchiveCandidate::STATUS_REJECTED, $candidate->fresh()->status);
    }

    public function test_dry_run_does_not_save(): void
    {
        $result = app(CandidateImportService::class)->import($this->csv([
            '2026-12-05,2026-12-05 21:01,りょもう,タイトル,配信,5:45:44,x,https://www.youtube.com/watch?v=724VyGCdBJ8,アルジャン,,1次会,りょもう,,,',
        ]), dryRun: true);

        $this->assertSame(1, $result['created']);
        $this->assertSame(0, ArchiveCandidate::count());
    }

    public function test_edit_page_shows_candidate_buttons(): void
    {
        $this->importSample();

        $this->get(route('admin.archives.edit', ['date' => self::DATE]))
            ->assertOk()
            ->assertSee('data-group="primary"', false)
            ->assertSee('候補 1件', false)
            ->assertSee('枠外の候補 1件', false)
            ->assertSee('724VyGCdBJ8', false);
    }

    public function test_rejected_candidates_are_not_counted_and_buttons_hide_when_all_rejected(): void
    {
        $this->importSample();
        ArchiveCandidate::where('video_id', '724VyGCdBJ8')->update(['status' => ArchiveCandidate::STATUS_REJECTED]);

        // 1次会の候補は全部却下 → ボタンを出さない。却下したものもポップアップの「却下した候補」用にデータには残す
        $this->get(route('admin.archives.edit', ['date' => self::DATE]))
            ->assertOk()
            ->assertDontSee('data-group="primary"', false)
            ->assertSee('枠外の候補 1件', false)
            ->assertSee('724VyGCdBJ8', false);
    }

    public function test_reject_and_hold_are_saved_immediately_but_approve_is_not_accepted(): void
    {
        $this->importSample();
        $candidate = ArchiveCandidate::where('video_id', '724VyGCdBJ8')->first();
        $url = route('admin.archives.candidates.status', ['date' => self::DATE, 'candidate' => $candidate->id]);

        $this->postJson($url, ['status' => 'rejected'])->assertOk()->assertJson(['label' => '却下']);
        $this->assertSame(ArchiveCandidate::STATUS_REJECTED, $candidate->fresh()->status);
        $this->assertNotNull($candidate->fresh()->decided_at);

        $this->postJson($url, ['status' => 'pending'])->assertOk();
        $this->assertNull($candidate->fresh()->decided_at);

        // 承認はフォームの保存でだけ付く
        $this->postJson($url, ['status' => 'approved'])->assertStatus(422);

        // 日付が違うURLからは触れない
        $this->postJson(route('admin.archives.candidates.status', ['date' => '2026-12-04', 'candidate' => $candidate->id]), ['status' => 'held'])
            ->assertNotFound();
    }

    public function test_saving_the_form_approves_candidates_put_into_it(): void
    {
        $this->importSample();
        $candidate = ArchiveCandidate::where('video_id', 'bbbbbbbbbbb')->first();
        $other = ArchiveCandidate::where('video_id', '724VyGCdBJ8')->first();
        $hacchan = Member::where('name', 'ハッチャン')->first();
        $osion = Member::where('name', 'オシオン')->first();

        $this->post(route('admin.archives.update', ['date' => self::DATE]), [
            'sections' => [
                'pre' => ['genre' => '', 'members' => [
                    $hacchan->id => ['selected' => '1', 'video_url' => ''],
                    $osion->id => ['selected' => '1', 'video_url' => 'https://www.youtube.com/watch?v=bbbbbbbbbbb'],
                ]],
            ],
            'approved_candidates' => [$candidate->id],
        ])->assertRedirect();

        $this->assertSame(ArchiveCandidate::STATUS_APPROVED, $candidate->fresh()->status);
        $this->assertSame(ArchiveCandidate::STATUS_PENDING, $other->fresh()->status);
        $this->assertDatabaseHas('archive_section_member', [
            'member_id' => $osion->id,
            'video_url' => 'https://www.youtube.com/watch?v=bbbbbbbbbbb',
        ]);
    }

    public function test_special_page_lists_all_candidates_of_the_day(): void
    {
        $this->importSample();

        // 特別回の画面からは、枠で絞らずその日の全部の候補を出す（設計書11.5）
        $json = $this->getJson(route('admin.archives.special.candidates', ['date' => self::DATE]))
            ->assertOk()
            ->json('candidates');
        $this->assertEqualsCanonicalizing(['724VyGCdBJ8', 'bbbbbbbbbbb'], array_column($json, 'video_id'));

        $this->getJson(route('admin.archives.special.candidates', ['date' => '12/05']))->assertStatus(422);
    }

    public function test_registering_a_special_approves_candidates_put_into_it(): void
    {
        $this->importSample();
        $candidate = ArchiveCandidate::where('video_id', '724VyGCdBJ8')->first();
        $other = ArchiveCandidate::where('video_id', 'bbbbbbbbbbb')->first();
        $ids = Member::whereIn('name', ['ポン酢野郎', 'ハッチャン'])->pluck('id');

        $this->post(route('admin.archives.special.store'), [
            'event_date' => self::DATE,
            'members' => $ids->mapWithKeys(fn ($id) => [$id => ['selected' => '1', 'video_url' => '']])->all(),
            'approved_candidates' => [$candidate->id],
        ])->assertSessionHasNoErrors()->assertRedirect();

        $this->assertSame(ArchiveCandidate::STATUS_APPROVED, $candidate->fresh()->status);
        $this->assertSame(ArchiveCandidate::STATUS_PENDING, $other->fresh()->status);

        // 登録済みの特別回には「この日の候補」ボタン（却下は数えない）
        $other->update(['status' => ArchiveCandidate::STATUS_REJECTED]);
        $this->get(route('admin.archives.special.index'))
            ->assertOk()
            ->assertSee('この日の候補 1件', false)
            ->assertDontSee('この日の候補 1件（未判定', false);
    }

    public function test_approving_fills_url_of_member_already_in_special_without_url(): void
    {
        $this->importSample();
        $candidate = ArchiveCandidate::where('video_id', '724VyGCdBJ8')->first();
        // 本人（りょもう）と、メインメンバー2人
        $ids = Member::whereIn('name', ['ポン酢野郎', 'ハッチャン'])->pluck('id')->push($candidate->member_id);

        // 先に本人を含めてURLなしで登録しておく（推定参加者として入った形）
        $this->post(route('admin.archives.special.store'), [
            'event_date' => self::DATE,
            'members' => $ids->mapWithKeys(fn ($id) => [$id => ['selected' => '1', 'video_url' => '']])->all(),
        ])->assertSessionHasNoErrors();
        $section = \App\Models\ArchiveSection::where('section_type', 'special')->first();
        $other = $ids->first();
        $section->members()->updateExistingPivot($other, ['url_expired' => true]);

        // 「参加者を追加」から、本人の候補だけを入れて保存する（本人は登録済みなので足されない）
        $this->post(route('admin.archives.special.store'), [
            'event_date' => self::DATE,
            'members' => [],
            'approved_candidates' => [$candidate->id],
        ]);

        $pivots = $section->fresh()->members->keyBy('id')->map->pivot;
        $this->assertSame(ArchiveCandidate::STATUS_APPROVED, $candidate->fresh()->status);
        $this->assertSame($candidate->video_url, $pivots[$candidate->member_id]->video_url);

        // 入力済みのURLは上書きしない
        $section->members()->updateExistingPivot($candidate->member_id, ['video_url' => 'https://www.youtube.com/watch?v=keepkeepkee']);
        $candidate->fillEmptyUrlIn($section->fresh());
        $this->assertSame('https://www.youtube.com/watch?v=keepkeepkee', $section->fresh()->members->firstWhere('id', $candidate->member_id)->pivot->video_url);
    }

    public function test_registering_a_special_that_fails_does_not_approve(): void
    {
        $this->importSample();
        $candidate = ArchiveCandidate::where('video_id', '724VyGCdBJ8')->first();

        // メインメンバーが2人いないので登録できない → 承認にもならない
        $this->post(route('admin.archives.special.store'), [
            'event_date' => self::DATE,
            'members' => [Member::where('name', 'りょもう')->value('id') => ['selected' => '1', 'video_url' => '']],
            'approved_candidates' => [$candidate->id],
        ])->assertSessionHasErrors('members');

        $this->assertSame(ArchiveCandidate::STATUS_PENDING, $candidate->fresh()->status);
    }

    public function test_calendar_shows_pending_candidate_count(): void
    {
        $this->importSample();

        $this->get(route('admin.archives.index', ['month' => '2026-12']))
            ->assertOk()
            ->assertSee('候補 2', false);
    }

    public function test_primary_section_can_be_saved_without_two_main_members(): void
    {
        // 2026-12-05 1次会（メインはポン酢野郎だけ）。人数ルールを外したので保存できる（設計書11.2）
        $ids = Member::whereIn('name', ['りょもう', 'オシオン', 'ポン酢野郎'])->pluck('id');

        $this->post(route('admin.archives.update', ['date' => self::DATE]), [
            'sections' => [
                'primary' => ['genre' => '', 'members' => $ids->mapWithKeys(fn ($id) => [$id => ['selected' => '1', 'video_url' => '']])->all()],
            ],
        ])->assertSessionHasNoErrors()->assertRedirect();

        $this->assertSame(3, \DB::table('archive_section_member')->count());
    }

    public function test_excluded_participants_are_imported_and_sent_to_the_popup(): void
    {
        // 2026-12-03 2次会: りょもうの概要欄にあったハッチャンは、別の組（心臓人狼）として判定案が外した
        $path = tempnam(sys_get_temp_dir(), 'cand');
        file_put_contents($path, "\xEF\xBB\xBF" . self::HEADER . ",外した参加者\n"
            . "2026-12-05,2026-12-05 23:31,りょもう,タイトル,配信,3:27:45,スプラ #アルジャン,https://www.youtube.com/watch?v=o9RgODRmko8,アルジャン,,2次会,りょもう、オシオン,,,,ハッチャン\n");
        app(CandidateImportService::class)->import($path);

        $hacchan = Member::where('name', 'ハッチャン')->first();
        $candidate = ArchiveCandidate::where('video_id', 'o9RgODRmko8')->first();
        $this->assertSame([$hacchan->id], $candidate->excluded_member_ids);

        $this->get(route('admin.archives.edit', ['date' => self::DATE]))
            ->assertOk()
            ->assertSee('"excluded":[{"id":' . $hacchan->id, false);
    }
}
