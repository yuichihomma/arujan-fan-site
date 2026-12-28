<?php

namespace Tests\Unit;

use App\Models\Member;
use App\Services\Archive\ParticipantNameExtractor;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

class ParticipantNameExtractorTest extends TestCase
{
    private const MEMBERS = ['おらんじ〜な', 'アベレージ', 'ハッチャン', 'れれい', 'ライト', '結', 'Is', '桃+'];

    #[DataProvider('longMarks')]
    public function test_名前の中の波線と長音はどれでも一致する(string $written): void
    {
        $this->assertSame(['おらんじ〜な', 'れれい'], $this->extract("れれい\n{$written}\n"));
    }

    public static function longMarks(): array
    {
        return [
            'メンバー表と同じ（U+301C）' => ['おらんじ〜な'],
            '全角の波線（U+FF5E）' => ['おらんじ～な'],
            '長音' => ['おらんじーな'],
            '半角の波線' => ['おらんじ~な'],
        ];
    }

    public function test_飾りの波線がついた名前は今までどおり見つかる(): void
    {
        $this->assertSame(['アベレージ', 'ハッチャン'], $this->extract('〜ハッチャン〜 ／ ～アベレージ～'));
    }

    public function test_別の言葉の一部は今までどおり一致しない(): void
    {
        $this->assertSame([], $this->extract('この結果 / this is it / ライトニング / おらんじーなさま / スーパーアベレージ'));
    }

    public function test_波線の無い書き方は一致しない(): void
    {
        $this->assertSame([], $this->extract("おらんじな\nおらんじ な\nアベレジ"));
    }

    public function test_記号や英数字の名前の結果は変わらない(): void
    {
        $this->assertSame(['Is', '桃+'], $this->extract("Is\n桃+\n"));
    }

    /** @return string[] メンバー表の並び順 */
    private function extract(string $text): array
    {
        $members = collect(self::MEMBERS)->map(fn (string $name) => (new Member())->forceFill(['name' => $name]));

        return (new ParticipantNameExtractor())->extract($text, $members)->pluck('name')->all();
    }
}
