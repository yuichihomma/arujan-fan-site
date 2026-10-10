<?php

namespace Tests\Unit;

use App\Services\GameGenreInferenceService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class GameGenreInferenceServiceTest extends TestCase
{
    use RefreshDatabase;


    /**
     * チャンネルが固定で使い回しているタグ（毎回アルジャン配信に付けているSEO用タグ一覧）に
     * 「アモアス」が含まれているだけで、タイトルに書かれた実際のゲーム（VALORANT）が
     * Among Usより低く判定されてしまわないことを確認する。
     * タグのAmong Us加点は概要欄と同様に抑制されているため、タイトル一致（+100）が
     * タグ一致（+5）を上回る。
     */
    public function test_title_genre_wins_over_stale_among_us_tag(): void
    {
        $service = app(GameGenreInferenceService::class);

        $result = $service->inferFromText(
            '【VALORANT】今日は久々のヴァロラント配信！',
            '雑談しながらやります',
            ['個人勢Vtuber', 'アルジャン', 'AmongUs', 'アモアス', 'なつぴょん']
        );

        $this->assertSame('VALORANT', $result);
    }

    /**
     * タイトル・概要欄のどちらにもゲームを特定できる情報が無く、タグだけに
     * 「アモアス」が残っている場合は、他に対抗する情報が無いため従来通りAmong Usと判定してよい
     * （タグのAmong Us加点を完全にゼロにしたわけではなく、抑制しているだけであることの確認）。
     */
    public function test_among_us_tag_alone_still_wins_when_nothing_else_matches(): void
    {
        $service = app(GameGenreInferenceService::class);

        $result = $service->inferFromText(
            '本日の配信',
            '雑談しながらやります',
            ['個人勢Vtuber', 'アルジャン', 'AmongUs', 'アモアス']
        );

        $this->assertSame('Among Us', $result);
    }
}
