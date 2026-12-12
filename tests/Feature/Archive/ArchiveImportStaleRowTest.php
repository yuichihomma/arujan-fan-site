<?php

namespace Tests\Feature\Archive;

use App\Models\Admin;
use App\Models\ArchiveSection;
use App\Models\Member;
use App\Models\Onedayarchive;
use App\Services\Archive\GoogleSheetsStagingService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Collection;
use Tests\TestCase;

/**
 * 旧の取り込み確認画面で、古い画面の行の番号を送っても別の行を保存・削除しない（設計書11.8）。
 */
class ArchiveImportStaleRowTest extends TestCase
{
    use RefreshDatabase;

    private FakeStaging $staging;
    private ArchiveSection $section;
    private array $members = [];

    protected function setUp(): void
    {
        parent::setUp();
        $this->actingAs(new Admin(), 'admin');

        foreach (['A', 'B', 'C'] as $name) {
            $this->members[$name] = Member::create(['name' => $name]);
        }
        $archive = Onedayarchive::create(['event_date' => '2026-12-06', 'official_title' => '', 'official_video_url' => '', 'thumbnail_url' => '', 'description' => '']);
        $this->section = ArchiveSection::create(['onedayarchive_id' => $archive->id, 'section_type' => 'primary', 'section_title' => '1次会']);

        $this->staging = new FakeStaging([
            ['member_id' => $this->members['A']->id, 'url' => 'https://www.youtube.com/watch?v=aaaaaaaaaaa'],
            ['member_id' => $this->members['B']->id, 'url' => 'https://www.youtube.com/watch?v=bbbbbbbbbbb'],
            ['member_id' => $this->members['C']->id, 'url' => 'https://www.youtube.com/watch?v=ccccccccccc'],
        ]);
        $this->app->instance(GoogleSheetsStagingService::class, $this->staging);
    }

    private function savedUrl(string $name): ?string
    {
        return $this->section->members()->where('members.id', $this->members[$name]->id)->first()?->pivot->video_url;
    }

    public function test_review_offers_ways_back_when_nothing_was_found(): void
    {
        $this->app->instance(GoogleSheetsStagingService::class, new FakeStaging([]));
        $put = fn (array $extra) => \Illuminate\Support\Facades\Cache::put(\App\Jobs\FetchArchiveImportCandidatesJob::cacheKey('t'),
            $extra + ['status' => 'done', 'staged' => 0, 'fetched' => 0, 'errors' => [], 'message' => 'ok', 'section_id' => $this->section->id, 'date' => '2026-12-06'], 60);
        $review = fn () => $this->get(route('admin.archive-import.review', ['fetch_token' => 't']))->assertOk();

        $put([]);
        $html = $review()->assertSee('新しい動画は見つかりませんでした')->getContent();
        // 上の見出しの横と、0件の表示の下の2か所
        $this->assertSame(2, substr_count($html, route('admin.archive-import.index', ['restore' => 1])));
        $this->assertSame(2, substr_count($html, '12月6日の編集画面へ'));

        $put(['errors' => [['member' => 'A', 'platform' => 'youtube', 'message' => 'quota']]]);
        $review()->assertSee('動画を取得できませんでした')->assertSee('quota')->assertDontSee('新しい動画は見つかりませんでした');
    }

    public function test_stale_row_number_saves_the_row_with_the_same_url(): void
    {
        // 画面ではBが3行目、Cが4行目。先にBを保存すると、Cが3行目に繰り上がる。
        $this->post(route('admin.archive-import.commit'), [
            'sheet_row' => 3, 'url' => 'https://www.youtube.com/watch?v=bbbbbbbbbbb',
            'member_id' => $this->members['B']->id, 'section_id' => $this->section->id,
        ])->assertRedirect(route('admin.archive-import.review'));

        // 古い画面のまま、A（2行目のまま）ではなくC（画面では4行目）を保存する。
        $this->post(route('admin.archive-import.commit'), [
            'sheet_row' => 4, 'url' => 'https://www.youtube.com/watch?v=ccccccccccc',
            'member_id' => $this->members['C']->id, 'section_id' => $this->section->id,
        ])->assertSessionHas('success');

        $this->assertSame('https://www.youtube.com/watch?v=bbbbbbbbbbb', $this->savedUrl('B'));
        $this->assertSame('https://www.youtube.com/watch?v=ccccccccccc', $this->savedUrl('C'));
        $this->assertSame(['https://www.youtube.com/watch?v=aaaaaaaaaaa'], $this->staging->urls());
    }

    public function test_pressing_save_twice_does_not_save_the_next_row(): void
    {
        $payload = [
            'sheet_row' => 2, 'url' => 'https://www.youtube.com/watch?v=aaaaaaaaaaa',
            'member_id' => $this->members['A']->id, 'section_id' => $this->section->id,
        ];
        $this->post(route('admin.archive-import.commit'), $payload);
        // 2回目: 2行目には今Bがいる。番号だけで指すと、BのURLをAに保存してしまっていた。
        $this->post(route('admin.archive-import.commit'), $payload)
            ->assertRedirect(route('admin.archive-import.review'))
            ->assertSessionHas('error');

        $this->assertSame('https://www.youtube.com/watch?v=aaaaaaaaaaa', $this->savedUrl('A'));
        $this->assertNull($this->savedUrl('B'));
        $this->assertCount(2, $this->staging->urls());
    }

    public function test_stale_discard_does_not_delete_another_row(): void
    {
        $payload = ['sheet_row' => 2, 'url' => 'https://www.youtube.com/watch?v=aaaaaaaaaaa'];
        $this->post(route('admin.archive-import.discard'), $payload)->assertSessionHas('success');
        $this->post(route('admin.archive-import.discard'), $payload)->assertSessionHas('error');

        $this->assertSame([
            'https://www.youtube.com/watch?v=bbbbbbbbbbb',
            'https://www.youtube.com/watch?v=ccccccccccc',
        ], $this->staging->urls());
    }

    public function test_bulk_commit_uses_current_rows_and_counts_missing(): void
    {
        $this->post(route('admin.archive-import.discard'), ['sheet_row' => 2, 'url' => 'https://www.youtube.com/watch?v=aaaaaaaaaaa']);

        // 古い画面の番号（Bは3、Cは4）と、もう無いA。
        $this->post(route('admin.archive-import.bulk-commit'), [
            'section_id' => $this->section->id,
            'rows' => [
                ['sheet_row' => 2, 'url' => 'https://www.youtube.com/watch?v=aaaaaaaaaaa'],
                ['sheet_row' => 3, 'url' => 'https://www.youtube.com/watch?v=bbbbbbbbbbb'],
                ['sheet_row' => 4, 'url' => 'https://www.youtube.com/watch?v=ccccccccccc'],
            ],
        ])->assertSessionHas('success', '2件をDBに保存しました。 (1件はもう保存か削除されていました)');

        $this->assertNull($this->savedUrl('A'));
        $this->assertSame('https://www.youtube.com/watch?v=bbbbbbbbbbb', $this->savedUrl('B'));
        $this->assertSame('https://www.youtube.com/watch?v=ccccccccccc', $this->savedUrl('C'));
        $this->assertSame([], $this->staging->urls());
    }
}

/** スプシの代わり。行を消すと下の行が繰り上がる。 */
class FakeStaging extends GoogleSheetsStagingService
{
    public function __construct(private array $rows)
    {
    }

    public function isConfigured(): bool
    {
        return true;
    }

    public function fetchStagedRows(): Collection
    {
        return collect(array_values($this->rows))
            ->map(fn (array $row, int $i) => $row + ['sheet_row' => $i + 2]);
    }

    public function deleteRow(int $sheetRow): void
    {
        array_splice($this->rows, $sheetRow - 2, 1);
    }

    public function urls(): array
    {
        return array_column($this->rows, 'url');
    }
}
