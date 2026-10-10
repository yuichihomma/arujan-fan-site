<?php

namespace Tests\Feature\Archive;

use App\Models\ArchiveSection;
use App\Models\Member;
use App\Models\Onedayarchive;
use App\Services\Archive\Contracts\PlatformArchiveFetcher;
use App\Services\Archive\DesignSheetImportService;
use App\Services\Archive\ParticipantComputationService;
use App\Services\Archive\ParticipantNameExtractor;
use App\Services\GameGenreInferenceService;
use App\Services\YoutubeMemberArchiveSyncService;
use Carbon\Carbon;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Http;
use Tests\TestCase;

class ParticipantComputationServiceMainMemberFastPathTest extends TestCase
{
    use RefreshDatabase;

    /**
     * @return array{service: ParticipantComputationService, calledMemberIds: Collection}
     */
    private function makeService(Collection $videosByMemberId): array
    {
        $calledMemberIds = collect();

        $fetcher = new class($videosByMemberId, $calledMemberIds) implements PlatformArchiveFetcher {
            public function __construct(
                private readonly Collection $videosByMemberId,
                private readonly Collection $calledMemberIds,
            ) {
            }

            public function platform(): string
            {
                return 'youtube';
            }

            public function supports(Member $member): bool
            {
                return true;
            }

            public function fetchCandidates(Member $member, Carbon $from, Carbon $to, bool $requireArujanTag = true): Collection
            {
                $this->calledMemberIds->push($member->id);

                return collect($this->videosByMemberId->get($member->id, []))
                    ->map(fn (array $video) => array_merge($video, [
                        'platform' => 'youtube',
                        'member_id' => $member->id,
                        'member_name' => $member->name,
                    ]))
                    ->values();
            }
        };

        $service = new ParticipantComputationService(
            [$fetcher],
            new ParticipantNameExtractor(),
            new GameGenreInferenceService(),
            new YoutubeMemberArchiveSyncService(),
        );

        return ['service' => $service, 'calledMemberIds' => $calledMemberIds];
    }

    public function test_main_member_with_saved_url_skips_api_search_and_bypasses_solo_exclusion(): void
    {
        config(['services.youtube.api_key' => 'test-key']);

        $mainMemberName = DesignSheetImportService::MAIN_MEMBER_NAMES[0];
        $mainMember = Member::create(['name' => $mainMemberName, 'youtube_channel_id' => 'UC_main']);

        $eventDayStart = Carbon::parse('2026-07-15 00:00:00');
        $publishedAt = $eventDayStart->copy()->setTime(22, 0);

        $archive = Onedayarchive::create(['event_date' => $eventDayStart->toDateString()]);
        $section = ArchiveSection::create(['onedayarchive_id' => $archive->id, 'section_type' => 'primary']);
        $section->members()->attach($mainMember->id, [
            'video_url' => 'https://www.youtube.com/watch?v=main123',
        ]);

        Http::fake([
            'https://www.googleapis.com/youtube/v3/videos*' => Http::response([
                'items' => [[
                    'id' => 'main123',
                    'snippet' => [
                        'title' => 'アルジャンひとり雑談',
                        'description' => '誰の名前も出てこない雑談です',
                        'channelId' => 'UC_main',
                        'publishedAt' => $publishedAt->copy()->setTimezone('UTC')->toIso8601String(),
                    ],
                    'liveStreamingDetails' => [
                        'actualStartTime' => $publishedAt->copy()->setTimezone('UTC')->toIso8601String(),
                    ],
                    'contentDetails' => ['duration' => 'PT1H'],
                ]],
            ]),
        ]);

        ['service' => $service, 'calledMemberIds' => $calledMemberIds] = $this->makeService(collect());

        $result = $service->computeForDate($eventDayStart);

        // ソロ配信（他メンバーの名前も記載なし）でも、設計書保存済みのメインメンバーは除外されない。
        $this->assertSame([$mainMemberName], collect($result['primary']['members'])->pluck('name')->all());
        $this->assertStringContainsString('設計書インポート済み', $this->reasonFor($result, $mainMemberName));

        // メインメンバー本人のAPI横断探索（fetchCandidates）は一度も呼ばれていない。
        $this->assertFalse($calledMemberIds->contains($mainMember->id));
    }

    public function test_main_member_without_saved_url_falls_back_to_api_search(): void
    {
        config(['services.youtube.api_key' => 'test-key']);

        $mainMemberName = DesignSheetImportService::MAIN_MEMBER_NAMES[1];
        $mainMember = Member::create(['name' => $mainMemberName, 'youtube_channel_id' => 'UC_main2']);

        $eventDayStart = Carbon::parse('2026-07-15 00:00:00');
        $publishedAt = $eventDayStart->copy()->setTime(22, 0);

        // この日はDBに保存済みURLが無いため、通常のAPI横断探索（fetchCandidates）にフォールバックする。
        ['service' => $service, 'calledMemberIds' => $calledMemberIds] = $this->makeService(collect([
            $mainMember->id => [[
                'video_id' => 'fallback1',
                'url' => 'https://youtu.be/fallback1',
                'title' => 'アルジャン',
                'description' => '雑談配信です',
                'published_at' => $publishedAt,
                'is_live_archive' => true,
                'date' => $publishedAt->toDateString(),
            ]],
        ]));

        $result = $service->computeForDate($eventDayStart);

        // 保存済みURLが無いソロ配信なので、従来通りソロ除外ルールの対象になり参加者には含まれない。
        $this->assertSame([], $result['primary']['members']);
        $this->assertTrue($calledMemberIds->contains($mainMember->id));
    }

    /**
     * メインメンバーが一人も関与せず、かつ誰の動画にも名前の記載が無い日は、
     * 他メンバーの検索対象（membersToSearch）が空になるため、ゲスト同士の独立投稿による
     * 合同セッション（従来のco_posted判定）は検出されなくなる。これは検索対象を絞る変更で
     * 意図的に許容したトレードオフであり、将来ここが無自覚に直っていないかを保証する。
     */
    public function test_guest_only_co_posting_without_any_mention_is_no_longer_detected(): void
    {
        $guestA = Member::create(['name' => 'ゲストA', 'youtube_channel_id' => 'UC_guest_a']);
        $guestB = Member::create(['name' => 'ゲストB', 'youtube_channel_id' => 'UC_guest_b']);

        $eventDayStart = Carbon::parse('2026-07-15 00:00:00');
        $publishedAt = $eventDayStart->copy()->setTime(22, 0);

        ['service' => $service, 'calledMemberIds' => $calledMemberIds] = $this->makeService(collect([
            $guestA->id => [[
                'video_id' => 'guest_a1',
                'url' => 'https://youtu.be/guest_a1',
                'title' => 'アルジャン Among Us',
                'description' => '',
                'published_at' => $publishedAt,
                'is_live_archive' => true,
                'date' => $publishedAt->toDateString(),
            ]],
            $guestB->id => [[
                'video_id' => 'guest_b1',
                'url' => 'https://youtu.be/guest_b1',
                'title' => 'アルジャン Among Us',
                'description' => '',
                'published_at' => $publishedAt->copy()->addMinutes(5),
                'is_live_archive' => true,
                'date' => $publishedAt->toDateString(),
            ]],
        ]));

        $result = $service->computeForDate($eventDayStart);

        $this->assertSame([], $result['primary']['members']);
        $this->assertFalse($calledMemberIds->contains($guestA->id));
        $this->assertFalse($calledMemberIds->contains($guestB->id));
    }

    private function reasonFor(array $result, string $memberName): string
    {
        $member = collect($result['primary']['members'])->firstWhere('name', $memberName);

        return $member['reason'] ?? '';
    }
}
