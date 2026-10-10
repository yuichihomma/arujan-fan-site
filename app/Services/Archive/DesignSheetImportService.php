<?php

namespace App\Services\Archive;

use Carbon\Carbon;
use Google\Client as GoogleClient;
use Google\Service\Sheets as GoogleSheets;
use Illuminate\Support\Collection;
use RuntimeException;

/**
 * 「アルジャン設計書」スプレッドシート（メンバーごとのタブに配信履歴と
 * 「アルジャン」判定を手動でまとめたもの）を読み込み、DB登録用の行データに変換する。
 * GoogleSheetsStagingServiceが使う archive_staging シートとは別のスプレッドシート・別フォーマット。
 */
class DesignSheetImportService
{
    /**
     * 「アルジャン設計書」スプレッドシートにタブを持つレギュラー（メイン）メンバー名。
     * archives:import-design-sheetのデフォルト対象であると同時に、ParticipantComputationService側でも
     * 「DB保存済みURLをAPI抜きでそのまま信頼できるメンバー」の判定に使う。
     */
    public const MAIN_MEMBER_NAMES = ['ポン酢野郎', '瀬戸あさひ', 'なつぴょん', 'バブルケーキ', 'はてな', 'みさとらん'];

    /**
     * タブの配信枠※列（カンマ区切り、例: "1次会, 2次会"）→ ArchiveSection.section_type の対応。
     */
    private const SECTION_TOKEN_MAP = [
        '0次会' => 'pre',
        '1次会' => 'primary',
        '2次会' => 'secondary',
        '3次会' => 'third',
        '4次会' => 'fourth',
    ];

    private const DATA_RANGE = 'A6:I5000';

    private ?GoogleSheets $sheetsService = null;

    /**
     * 指定タブから「アルジャン判定」が「アルジャン」の行だけを抽出し、
     * event_date・video_url・section_types（配信枠を変換したもの）に整形して返す。
     * 配信枠が空/未知のトークンを含む行、日付・URLが欠けている行はskippedに理由付きで積む。
     *
     * @return array{rows: Collection, skipped: array}
     */
    public function fetchArujanRows(string $spreadsheetId, string $tabName): array
    {
        $timezone = config('app.timezone', 'Asia/Tokyo');
        $values = $this->service()->spreadsheets_values->get(
            $spreadsheetId,
            "'{$tabName}'!" . self::DATA_RANGE
        )->getValues() ?? [];

        $rows = collect();
        $skipped = [];

        foreach ($values as $index => $row) {
            $sheetRow = $index + 6; // データはA6から開始

            $judge = trim($row[7] ?? '');

            if ($judge !== 'アルジャン') {
                continue;
            }

            $url = trim($row[2] ?? '');
            $dateRaw = trim($row[3] ?? '');
            $sectionRaw = trim($row[6] ?? '');

            if ($url === '') {
                $skipped[] = ['row' => $sheetRow, 'reason' => '動画URLが空'];
                continue;
            }

            if ($sectionRaw === '') {
                $skipped[] = ['row' => $sheetRow, 'reason' => '配信枠が未設定'];
                continue;
            }

            try {
                $date = Carbon::createFromFormat('Y/n/j', $dateRaw, $timezone)->startOfDay();
            } catch (\Throwable) {
                $skipped[] = ['row' => $sheetRow, 'reason' => "配信日のパースに失敗: '{$dateRaw}'"];
                continue;
            }

            $sectionTypes = collect(explode(',', $sectionRaw))
                ->map(fn (string $token) => trim($token))
                ->filter()
                ->map(function (string $token) use ($sheetRow, &$skipped) {
                    if (!isset(self::SECTION_TOKEN_MAP[$token])) {
                        $skipped[] = ['row' => $sheetRow, 'reason' => "未知の配信枠トークン: '{$token}'"];

                        return null;
                    }

                    return self::SECTION_TOKEN_MAP[$token];
                })
                ->filter()
                ->unique()
                ->values();

            if ($sectionTypes->isEmpty()) {
                continue;
            }

            $rows->push([
                'row' => $sheetRow,
                'title' => $row[1] ?? '',
                'url' => $url,
                'event_date' => $date->toDateString(),
                'section_types' => $sectionTypes->all(),
            ]);
        }

        return ['rows' => $rows, 'skipped' => $skipped];
    }

    private function service(): GoogleSheets
    {
        if ($this->sheetsService === null) {
            $this->sheetsService = new GoogleSheets($this->buildClient());
        }

        return $this->sheetsService;
    }

    private function buildClient(): GoogleClient
    {
        $credentialsPath = $this->credentialsPath();

        if (!$credentialsPath || !is_file($credentialsPath)) {
            throw new RuntimeException(
                'Google Sheets連携が未設定です（GOOGLE_SHEETS_CREDENTIALS_PATH）。'
            );
        }

        $client = new GoogleClient();
        $client->setAuthConfig($credentialsPath);
        $client->addScope(GoogleSheets::SPREADSHEETS_READONLY);

        return $client;
    }

    private function credentialsPath(): ?string
    {
        $path = config('services.google_sheets.credentials_path');

        if (!$path) {
            return null;
        }

        return str_starts_with($path, '/') ? $path : base_path($path);
    }
}
