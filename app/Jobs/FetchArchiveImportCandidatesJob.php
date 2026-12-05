<?php

namespace App\Jobs;

use App\Models\Member;
use App\Services\Archive\ArchiveImportOrchestrator;
use Carbon\Carbon;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\InteractsWithQueue;
use Illuminate\Queue\SerializesModels;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Log;
use Throwable;

/**
 * 「取得してスプシに保存」ボタンの処理本体(ArchiveImportOrchestrator::fetchAndStageForMembers)を
 * バックグラウンドで実行する。対象メンバー×対応プラットフォーム数ぶんライブAPI呼び出しが発生し、
 * Webリクエスト内の同期実行だとタイムアウトするため、他の抽出系ジョブと同様にキュー化している。
 * 結果はCacheに置き、画面側はArchiveImportController::fetchStatusをポーリングして完了を待った後、
 * admin.archive-import.reviewへ ?fetch_token= 付きで遷移する（ジョブはHTTPセッションを持たないため、
 * session()->flashではなくCache経由で結果をreview画面に引き継ぐ）。
 */
class FetchArchiveImportCandidatesJob implements ShouldQueue
{
    use Dispatchable, InteractsWithQueue, Queueable, SerializesModels;

    public int $timeout = 900;

    public int $tries = 1;

    public function __construct(
        private readonly array $memberIds,
        private readonly string $from,
        private readonly string $to,
        private readonly ?string $game,
        private readonly ?string $sectionType,
        private readonly ?string $eventDayStart,
        private readonly int $skippedWithUrlCount,
        private readonly ?int $sectionId,
        private readonly string $token,
    ) {
    }

    public static function cacheKey(string $token): string
    {
        return "archive-import-fetch:{$token}";
    }

    public function handle(ArchiveImportOrchestrator $orchestrator): void
    {
        $timezone = config('app.timezone', 'Asia/Tokyo');
        $key = self::cacheKey($this->token);

        try {
            $members = Member::whereIn('id', $this->memberIds)->get();

            $result = $orchestrator->fetchAndStageForMembers(
                $members,
                Carbon::parse($this->from, $timezone),
                Carbon::parse($this->to, $timezone),
                $this->game,
                $this->sectionType,
                $this->eventDayStart ? Carbon::parse($this->eventDayStart, $timezone) : null
            );

            $result['skipped_with_url'] = $this->skippedWithUrlCount;
            $result['section_id'] = $this->sectionId;
            $result['date'] = Carbon::parse($this->from, $timezone)->toDateString();

            Cache::put($key, array_merge(['status' => 'done'], $result), now()->addMinutes(30));
        } catch (Throwable $exception) {
            Log::error('FetchArchiveImportCandidatesJob failed', [
                'member_ids' => $this->memberIds,
                'error' => $exception->getMessage(),
            ]);

            Cache::put($key, [
                'status' => 'failed',
                'message' => '取得処理でエラーが発生しました。YouTube APIのクォータ超過等が考えられます。時間を置いて再度お試しください。',
            ], now()->addMinutes(30));
        }
    }

    public function failed(Throwable $exception): void
    {
        Cache::put(self::cacheKey($this->token), [
            'status' => 'failed',
            'message' => '取得処理でエラーが発生しました。YouTube APIのクォータ超過等が考えられます。時間を置いて再度お試しください。',
        ], now()->addMinutes(30));
    }
}
