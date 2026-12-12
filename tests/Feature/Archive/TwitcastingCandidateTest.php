<?php

namespace Tests\Feature\Archive;

use App\Models\Admin;
use App\Models\ArchiveCandidate;
use App\Models\Member;
use App\Services\Archive\CandidateImportService;
use App\Services\Archive\CandidatePresenter;
use App\Services\Archive\TwitcastingArchiveFetcher;
use App\Services\Archive\TwitcastingCandidateExportService;
use Carbon\Carbon;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Http;
use Tests\TestCase;

/**
 * ツイキャスも毎日の取り込みに入れる（設計書11.10）。
 */
class TwitcastingCandidateTest extends TestCase
{
    use RefreshDatabase;

    private string $dir;

    protected function setUp(): void
    {
        parent::setUp();
        $this->actingAs(new Admin(), 'admin');
        Member::create(['name' => 'NORISTRY', 'other_url' => 'https://twitcasting.tv/c:noristrycas/archive?watchable=0']);
        Member::create(['name' => 'ハッチャン']);
        $this->dir = sys_get_temp_dir() . '/tc-test-' . uniqid();
        config(['services.twitcasting.access_token' => 'test-token']);
    }

    protected function tearDown(): void
    {
        foreach (glob($this->dir . '/raw/*') ?: [] as $f) {
            unlink($f);
        }
        @unlink($this->dir . '/candidates.csv');
        @rmdir($this->dir . '/raw');
        @rmdir($this->dir);
        parent::tearDown();
    }

    private function movie(int $id, string $title, string $jst, int $seconds, string $comment = ''): array
    {
        return [
            'id' => (string) $id, 'link' => "http://twitcasting.tv/c:noristrycas/movie/{$id}", 'title' => $title,
            'subtitle' => '初見さん常連さんお気軽に', 'last_owner_comment' => $comment, 'is_recorded' => true,
            'created' => Carbon::parse($jst, 'Asia/Tokyo')->timestamp, 'duration' => $seconds,
            'large_thumbnail' => "https://example.com/thumb-{$id}.jpg",
        ];
    }

    public function test_export_writes_all_recordings_as_material_and_only_arujan_ones_as_candidates(): void
    {
        Http::fake(['apiv2.twitcasting.tv/*' => Http::response(['movies' => [
            $this->movie(842184400, 'めっちゃバイオの映画見た。 ハッチャン', '2026-10-12 21:05', 7560, '本日 #アルジャン'),
            // 「アルジャン」が無いが、タイトルに名前を並べている（判定案の材料にだけ入る）
            $this->movie(839000000, '打首獄門会でBOMBANANA! ハッチャン', '2026-10-12 23:32', 5280),
            // 朝8時前の開始は前日のイベント
            $this->movie(838000000, '深夜の #アルジャン', '2026-10-13 01:10', 3600),
        ]])]);

        $result = app(TwitcastingCandidateExportService::class)->export($this->dir, Carbon::parse('2026-10-01', 'Asia/Tokyo'));

        $this->assertSame(['members' => 1, 'recordings' => 3, 'candidates' => 2], $result);

        $raw = json_decode(file_get_contents($this->dir . '/raw/tc-1.json'), true);
        $this->assertSame('NORISTRY', $raw['member_name']);
        $this->assertSame('tc:839000000', $raw['videos'][1]['id']);
        $this->assertStringContainsString('ハッチャン', $raw['videos'][1]['description']); // タイトルも概要欄に含める
        $this->assertSame('PT5280S', $raw['videos'][1]['duration']);
        $this->assertSame('2026-10-12T14:32:00Z', $raw['videos'][1]['actual_start']);

        $rows = array_map(fn ($l) => str_getcsv($l, escape: ''), array_filter(explode("\n", preg_replace('/^\xEF\xBB\xBF/', '', file_get_contents($this->dir . '/candidates.csv')))));
        $this->assertSame('サムネイル', $rows[0][10]);
        $this->assertSame(['2026-10-12', '2026-10-12 21:05', 'NORISTRY', '概要欄'], array_slice($rows[1], 0, 4));
        $this->assertSame('2:06:00', $rows[1][5]);
        $this->assertSame('2026-10-12', $rows[2][0]); // 10/13 01:10 開始は 10/12 のイベント
        $this->assertSame('https://example.com/thumb-838000000.jpg', $rows[2][10]);
    }

    public function test_invalid_token_stops_only_with_message(): void
    {
        Http::fake(['apiv2.twitcasting.tv/*' => Http::response(['error' => ['code' => 1000, 'message' => 'Invalid token']], 401)]);

        $this->artisan('archives:export-twitcasting-candidates', ['dir' => $this->dir, '--from' => '2026-10-01'])
            ->expectsOutputToContain('ツイキャスのトークンが無効です')
            ->assertExitCode(2);
    }

    public function test_import_uses_tc_prefixed_id_and_thumbnail_and_popup_knows_the_platform(): void
    {
        $path = tempnam(sys_get_temp_dir(), 'cand');
        file_put_contents($path, "\xEF\xBB\xBF推定配信日,開始(JST),メンバー,一致箇所,種別,長さ,タイトル,URL,サムネイル,判定案,要確認の理由,推定配信枠,推定参加者,根拠\n"
            . "2026-10-12,2026-10-12 21:05,NORISTRY,概要欄,配信,2:06:00,バイオ,http://twitcasting.tv/c:noristrycas/movie/842184400,https://example.com/t.jpg,アルジャン,,1次会,NORISTRY、ハッチャン,\n"
            . "2026-10-12,2026-10-12 21:00,ハッチャン,タイトル,配信,2:00:00,x #アルジャン,https://www.youtube.com/watch?v=aaaaaaaaaaa,,アルジャン,,1次会,ハッチャン,\n");

        $result = app(CandidateImportService::class)->import($path);
        @unlink($path);

        $this->assertSame(2, $result['created']);
        $tc = ArchiveCandidate::where('video_id', 'tc:842184400')->first();
        $this->assertSame('https://example.com/t.jpg', $tc->thumbnail_url);
        $this->assertNull(ArchiveCandidate::where('video_id', 'aaaaaaaaaaa')->first()->thumbnail_url);

        $view = collect(app(CandidatePresenter::class)->forDate('2026-10-12'))->keyBy('video_id');
        $this->assertSame('twitcasting', $view['tc:842184400']['platform']);
        $this->assertSame('youtube', $view['aaaaaaaaaaa']['platform']);
    }
}
