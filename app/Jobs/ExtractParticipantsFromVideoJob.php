<?php

namespace App\Jobs;

use App\Services\Archive\ParticipantComputationService;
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
 * 「この動画から参加者を抽出する」ボタンの処理本体（ParticipantComputationService::extractParticipantsFromVideoUrl）を
 * バックグラウンドで実行する。概要欄から検出した候補人数 × 対応プラットフォーム数ぶんライブAPI呼び出しが
 * 発生し、Webリクエスト内の同期実行だとタイムアウトするため、ComputeArchiveParticipantsJobと同様にキュー化している。
 * 結果はCacheに置き、画面側はAdminArchiveController::extractParticipantsFromVideoStatusをポーリングして取得する。
 */
class ExtractParticipantsFromVideoJob implements ShouldQueue
{
    use Dispatchable, InteractsWithQueue, Queueable, SerializesModels;

    public int $timeout = 900;

    public int $tries = 1;

    public function __construct(
        private readonly string $videoUrl,
        private readonly string $sectionType,
        private readonly string $date,
        private readonly int $sourceMemberId,
        private readonly array $excludeMemberIds,
        private readonly string $token,
    ) {
    }

    public static function cacheKey(string $date, string $token): string
    {
        return "extract-participants-from-video:{$date}:{$token}";
    }

    public function handle(ParticipantComputationService $service): void
    {
        $timezone = config('app.timezone', 'Asia/Tokyo');
        $eventDayStart = Carbon::parse($this->date, $timezone)->startOfDay();
        $key = self::cacheKey($this->date, $this->token);

        try {
            $result = $service->extractParticipantsFromVideoUrl(
                $this->videoUrl,
                $this->sectionType,
                $eventDayStart,
                $this->sourceMemberId,
                $this->excludeMemberIds
            );

            if (isset($result['error'])) {
                Cache::put($key, [
                    'status' => 'failed',
                    'message' => $result['message'],
                ], now()->addMinutes(30));

                return;
            }

            Cache::put($key, array_merge(['status' => 'done'], $result), now()->addMinutes(30));
        } catch (Throwable $exception) {
            Log::error('ExtractParticipantsFromVideoJob failed', [
                'date' => $this->date,
                'video_url' => $this->videoUrl,
                'error' => $exception->getMessage(),
            ]);

            Cache::put($key, [
                'status' => 'failed',
                'message' => '抽出処理でエラーが発生しました。YouTube APIのクォータ超過等が考えられます。時間を置いて再度お試しください。',
            ], now()->addMinutes(30));
        }
    }

    public function failed(Throwable $exception): void
    {
        Cache::put(self::cacheKey($this->date, $this->token), [
            'status' => 'failed',
            'message' => '抽出処理でエラーが発生しました。YouTube APIのクォータ超過等が考えられます。時間を置いて再度お試しください。',
        ], now()->addMinutes(30));
    }
}
