<?php

namespace App\Services;

use App\Models\Game;
use App\Services\Archive\DescriptionBoilerplateStripper;

class GameGenreInferenceService
{
    private ?array $gameKeywords = null;

    public function inferFromVideos(iterable $videos): ?string
    {
        $scores = [];

        foreach ($videos as $video) {
            $this->addScores(
                $scores,
                $video['title'] ?? '',
                $video['description'] ?? '',
                $video['tags'] ?? []
            );
        }

        if (empty($scores)) {
            return null;
        }

        arsort($scores);

        return array_key_first($scores);
    }

    public function inferFromText(string $title, string $description = '', array $tags = []): ?string
    {
        $scores = [];
        $this->addScores($scores, $title, $description, $tags);

        if (empty($scores)) {
            return null;
        }

        arsort($scores);

        return array_key_first($scores);
    }

    /**
     * タイトルに書かれているゲームが1つだけのとき、そのゲーム。無いとき・2つ以上あるときは null（設計書11.18）。
     * 「Among Us 3D」に「Among Us」が当たるように、長い名前の一部として当たっただけのゲームは数えない。
     */
    public function singleGameInTitle(string $title): ?string
    {
        $title = mb_strtolower($title);

        $hits = [];
        foreach ($this->gameKeywords() as $gameName => $keywords) {
            foreach ($keywords as $keyword) {
                $keyword = mb_strtolower($keyword);
                if ($keyword !== '' && str_contains($title, $keyword)) {
                    $hits[$gameName][] = $keyword;
                }
            }
        }

        $games = array_filter($hits, function (array $keywords, string $gameName) use ($hits) {
            $others = array_merge([], ...array_values(array_diff_key($hits, [$gameName => true])));
            foreach ($keywords as $keyword) {
                $insideLonger = array_filter($others, fn (string $other) => $other !== $keyword && str_contains($other, $keyword));
                if (!$insideLonger) {
                    return true;
                }
            }

            return false;
        }, ARRAY_FILTER_USE_BOTH);

        return count($games) === 1 ? (string) array_key_first($games) : null;
    }

    private function addScores(array &$scores, string $title, string $description, array $tags): void
    {
        $title = mb_strtolower($title);
        $description = mb_strtolower(DescriptionBoilerplateStripper::strip($description));
        $tagsText = mb_strtolower(implode(' ', $tags));

        foreach ($this->gameKeywords() as $gameName => $keywords) {
            foreach ($keywords as $keyword) {
                $keyword = mb_strtolower($keyword);

                if ($keyword === '') {
                    continue;
                }

                if (str_contains($title, $keyword)) {
                    $scores[$gameName] = ($scores[$gameName] ?? 0) + 100;
                }

                if (str_contains($tagsText, $keyword)) {
                    // タグは動画ごとの内容ではなく、チャンネルが固定で使い回しているSEO用の
                    // タグ一覧であることが多い（例: 普段「アモアス」をやる配信者が、別ゲームの
                    // 回にも過去の定型タグをそのまま使い回す）。概要欄と同様、Among Usだけは
                    // タグ一致の加点を大きく抑える。
                    $scores[$gameName] = ($scores[$gameName] ?? 0) + ($gameName === 'Among Us' ? 5 : 70);
                }

                if (str_contains($description, $keyword)) {
                    $scores[$gameName] = ($scores[$gameName] ?? 0) + ($gameName === 'Among Us' ? 5 : 25);
                }
            }
        }
    }

    private function gameKeywords(): array
    {
        if ($this->gameKeywords !== null) {
            return $this->gameKeywords;
        }

        $keywords = Game::query()
            ->pluck('name')
            ->mapWithKeys(fn (string $name) => [$name => [$name]])
            ->all();

        $aliases = [
            'Among Us' => ['Among Us', 'AmongUs', 'アモアス', 'あもあす', '宇宙人狼', '近アモ'],
            'めっちゃカメレオン' => ['めっちゃカメレオン', 'めちゃ亀', 'めちゃカメ部', 'めっちゃカメレオン部'],
            'VALORANT' => ['VALORANT', 'ヴァロラント', 'バロラント', 'ヴァロ'],
            'Project Winter' => ['Project Winter', 'プロジェクトウィンター', '雪山人狼'],
            'GeoGuessr' => ['GeoGuessr', 'ジオゲッサー'],
            'Golf It!' => ['Golf It', 'GolfIt'],
            'Overwatch' => ['Overwatch', 'オーバーウォッチ', 'OW2'],
            'マリオカート' => ['マリオカート', 'マリカ'],
            'Minecraft' => ['Minecraft', 'マインクラフト', 'マイクラ'],
            'Apex Legends' => ['Apex Legends', 'Apex', 'エーペックス'],
            'Board Game Arena' => ['Board Game Arena', 'BGA', 'ボドゲアリーナ'],
            'マーダーミステリー' => ['マーダーミステリー', 'マダミス'],
            'コードネーム' => ['コードネーム', 'Codenames'],
            'Feign' => ['Feign', 'Feignイン'],
            '桃太郎電鉄' => ['桃太郎電鉄', '桃鉄'],
            '雀魂' => ['雀魂', 'じゃんたま'],
            'R.E.P.O' => ['R.E.P.O', 'REPO'],
            'DEATH NOTE Killer Within' => ['DEATH NOTE Killer Within', 'デスノート'],
        ];

        foreach ($aliases as $gameName => $gameAliases) {
            $keywords[$gameName] = array_values(array_unique(array_merge(
                $keywords[$gameName] ?? [],
                $gameAliases
            )));
        }

        uasort($keywords, fn (array $a, array $b) => max(array_map('mb_strlen', $b)) <=> max(array_map('mb_strlen', $a)));

        return $this->gameKeywords = $keywords;
    }
}
