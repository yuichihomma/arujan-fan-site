<?php

namespace App\Http\Controllers\Admin;

use App\Http\Controllers\Controller;
use App\Models\ArchiveCandidate;
use App\Models\ArchiveSection;
use App\Models\Game;
use App\Models\Member;
use App\Models\Onedayarchive;
use App\Models\SpecialSeries;
use App\Services\Archive\CandidatePresenter;
use App\Services\Archive\ParticipantComputationService;
use Carbon\Carbon;
use Illuminate\Http\Request;
use Illuminate\Validation\ValidationException;

class AdminSpecialArchiveController extends Controller
{
    public function index()
    {
        $sections = ArchiveSection::query()
            ->where('section_type', 'special')
            ->whereNull('special_series_id') // まとめの区切りは「日付をまたぐ特別回」の画面で扱う（設計書11.11）
            ->whereHas('members')
            ->with(['onedayarchive', 'members'])
            ->get()
            ->sortByDesc(fn (ArchiveSection $section) => $section->onedayarchive?->event_date)
            ->values();

        $members = Member::orderBy('name')->get();
        $games = Game::orderBy('name')->get();
        $registeredGameNamesForJs = $games->pluck('name')->values();

        $allMembersForJs = $members->map(fn ($member) => [
            'id' => $member->id,
            'name' => $member->name,
        ])->values();

        // 登録済みの特別回の「メンバー追加」に出す、その日の候補の数（却下は数えない。設計書11.5）
        $sectionDates = $sections
            ->map(fn (ArchiveSection $section) => $section->onedayarchive?->event_date)
            ->filter()
            ->map(fn ($date) => Carbon::parse($date)->format('Y-m-d'))
            ->values();
        $candidateCounts = ArchiveCandidate::query()
            ->whereIn('event_date', $sectionDates)
            ->where('status', '!=', ArchiveCandidate::STATUS_REJECTED)
            ->get(['event_date', 'status'])
            ->groupBy(fn (ArchiveCandidate $candidate) => $candidate->event_date->format('Y-m-d'))
            ->map(fn ($list) => ['active' => $list->count(), 'pending' => $list->where('status', ArchiveCandidate::STATUS_PENDING)->count()]);

        // 「まとめに移す」の選択肢（設計書11.11）
        $seriesList = SpecialSeries::orderByDesc('id')->get(['id', 'name']);

        // 参加者の印（設計書11.13）。文言は日別編集画面と同じ
        $specialMarkLabels = [
            'no_stream' => ['text' => '配信なしで参加（URL未登録ではなく確認済み）', 'placeholder' => '配信なし'],
            'url_expired' => ['text' => '配信はしたがURL有効期限切れでアーカイブなし（Twitch等）', 'placeholder' => 'URL有効期限切れ'],
            'members_only' => ['text' => '配信したがメンバー限定のためURLなし（確認済み）', 'placeholder' => 'メンバー限定のためURLなし'],
        ];

        return view('admin.archives.special', compact('sections', 'members', 'games', 'allMembersForJs', 'registeredGameNamesForJs', 'candidateCounts', 'seriesList', 'specialMarkLabels'));
    }

    /**
     * その日の候補（全部の枠）。特別回の管理画面のポップアップ用（設計書11.5）。
     */
    public function candidates(Request $request, CandidatePresenter $presenter)
    {
        $validated = $request->validate([
            'date' => ['required', 'date_format:Y-m-d'],
        ]);

        return response()->json(['candidates' => $presenter->forDate($validated['date'])]);
    }

    public function store(Request $request)
    {
        $validated = $request->validate([
            'event_date' => ['required', 'date'],
            'game_genre' => ['nullable', 'string', 'max:255'],
            'tournament_name' => ['nullable', 'string', 'max:255'],
            'members' => ['nullable', 'array'],
            'members.*.selected' => ['nullable'],
            'members.*.video_url' => ['nullable', 'string', 'max:2048'],
            'members.*.no_stream' => ['nullable'],
            'members.*.url_expired' => ['nullable'],
            'members.*.members_only' => ['nullable'],
            'approved_candidates' => ['nullable', 'array'],
            'approved_candidates.*' => ['integer'],
        ]);

        $date = $validated['event_date'];
        $archive = Onedayarchive::where('event_date', $date)->first();

        // 既にこの日付に特別回（参加者あり）が存在する場合、この画面は「追加登録」として使われる。
        $existingSpecialSection = $archive
            ?->sections()
            ->where('section_type', 'special')
            ->whereNull('special_series_id')
            ->whereHas('members')
            ->first();

        // 通常アーカイブしか無い日付に特別回を新しく立てることは引き続き拒否する。
        // ただし通常アーカイブ編集画面は特別回のある日付でも保存できるため、既存の特別回への
        // 追加登録まで拒否すると、通常回を保存した後は特別回に参加者を足せなくなってしまう。
        if (!$existingSpecialSection && $archive && $archive->hasNonSpecialContent()) {
            throw ValidationException::withMessages([
                'event_date' => "{$date} は通常アーカイブとして既に登録されているため、特別回として登録できません。",
            ]);
        }

        // ゲーム欄は、登録済みのゲームか未設定だけ保存できる（設計書11.6）。今の値から変えていないものは通す
        $currentSpecial = $archive?->sections()->where('section_type', 'special')->whereNull('special_series_id')->first();
        if (!Game::isSelectableName($validated['game_genre'] ?? '', $currentSpecial?->game_genre)) {
            throw ValidationException::withMessages([
                'game_genre' => "ゲーム「{$validated['game_genre']}」は登録されていません。一覧から選ぶか、新しいゲームとして登録してください。",
            ]);
        }

        $selectedIds = collect($validated['members'] ?? [])
            ->filter(fn (array $data) => !empty($data['selected']))
            ->keys();

        // 登録済みの特別回に、登録済みの人の候補だけを入れて保存するとき（URLを入れるだけ）は、足す人がいなくてもよい（設計書11.5）
        if ($selectedIds->isEmpty() && !($existingSpecialSection && !empty($validated['approved_candidates']))) {
            throw ValidationException::withMessages([
                'members' => '参加メンバーを選択してください。',
            ]);
        }

        // メインメンバー2人以上の制約は、新規に特別回を立てる誤登録を防ぐためのもの。
        // 追加登録の場合は1人だけの追加もできるように、この制約を適用しない。
        if (!$existingSpecialSection && !Member::hasEnoughMainMembers($selectedIds)) {
            throw ValidationException::withMessages([
                'members' => 'アルジャンのメインメンバーが2人以上いないと登録できません。',
            ]);
        }

        if (!$archive) {
            $archive = Onedayarchive::create([
                'event_date' => $date,
                'official_title' => '',
                'official_video_url' => '',
                'thumbnail_url' => '',
                'description' => '',
            ]);
        }

        $section = ArchiveSection::firstOrCreate(
            ['onedayarchive_id' => $archive->id, 'section_type' => 'special', 'special_series_id' => null],
            ['section_title' => '特別回', 'game_genre' => '', 'tournament_name' => '']
        );

        $section->update([
            'game_genre' => $validated['game_genre'] ?? '',
            'tournament_name' => $validated['tournament_name'] ?? '',
        ]);

        $memberData = collect($validated['members'] ?? [])
            ->filter(fn (array $data) => !empty($data['selected']))
            ->mapWithKeys(fn (array $data, $memberId) => [
                $memberId => self::memberPivot($data),
            ])
            ->all();

        // 既存の参加者を消さないよう、追加・更新のみ行う（sync()は使わない）
        $section->members()->syncWithoutDetaching($memberData);

        // ポップアップから「フォームに入れた」候補は、保存できたときだけ承認にする（設計書11.5）
        if (!empty($validated['approved_candidates'])) {
            ArchiveCandidate::whereIn('id', $validated['approved_candidates'])
                ->where('event_date', $date)
                ->update(['status' => ArchiveCandidate::STATUS_APPROVED, 'decided_at' => now()]);

            // 本人がすでにURLなしで入っていた（「参加者を追加」では足されない）ときも、URLを入れる
            // （each() は false が返ると途中で止まるので使わない。fillEmptyUrlIn() は入力済みの人に false を返す）
            $approved = ArchiveCandidate::whereIn('id', $validated['approved_candidates'])
                ->where('event_date', $date)
                ->get();
            foreach ($approved as $candidate) {
                $candidate->fillEmptyUrlIn($section);
            }
        }

        return redirect()
            ->route('admin.archives.special.index')
            ->with('success', "{$date} の特別回を登録しました。");
    }

    public function update(Request $request, ArchiveSection $section)
    {
        if ($section->section_type !== 'special') {
            abort(404);
        }

        $validated = $request->validate([
            'game_genre' => ['nullable', 'string', 'max:255'],
            'tournament_name' => ['nullable', 'string', 'max:255'],
            'members' => ['nullable', 'array'],
            'members.*.video_url' => ['nullable', 'string', 'max:2048'],
            'members.*.no_stream' => ['nullable'],
            'members.*.url_expired' => ['nullable'],
            'members.*.members_only' => ['nullable'],
            'approved_candidates' => ['nullable', 'array'],
            'approved_candidates.*' => ['integer'],
        ]);

        if (!Game::isSelectableName($validated['game_genre'] ?? '', $section->game_genre)) {
            throw ValidationException::withMessages([
                'game_genre' => "ゲーム「{$validated['game_genre']}」は登録されていません。一覧から選ぶか、新しいゲームとして登録してください。",
            ]);
        }

        $section->update([
            'game_genre' => $validated['game_genre'] ?? '',
            'tournament_name' => $validated['tournament_name'] ?? '',
        ]);

        foreach ($validated['members'] ?? [] as $memberId => $data) {
            $section->members()->updateExistingPivot($memberId, self::memberPivot($data));
        }

        // 候補からURL欄に入れた分は、保存した本人のURLが候補と同じ動画のときだけ承認にする（設計書11.5）
        if (!empty($validated['approved_candidates'])) {
            $savedUrls = $section->members()->get()->mapWithKeys(fn (Member $member) => [$member->id => (string) $member->pivot->video_url]);
            ArchiveCandidate::whereIn('id', $validated['approved_candidates'])
                ->where('event_date', $section->onedayarchive->event_date)
                ->get()
                ->filter(fn (ArchiveCandidate $candidate) => $candidate->video_url && ($savedUrls[$candidate->member_id] ?? '') === $candidate->video_url)
                ->each(fn (ArchiveCandidate $candidate) => $candidate->forceFill(['status' => ArchiveCandidate::STATUS_APPROVED, 'decided_at' => now()])->save());
        }

        return redirect()
            ->route('admin.archives.special.index')
            ->with('success', '特別回を更新しました。');
    }

    /**
     * 参加者1人分の保存内容。「配信なし」「URL有効期限切れ」「メンバー限定のためURLなし」は
     * 日別編集画面と同じく1つだけ立て、立てたらURLは空にする（設計書11.13）。
     */
    private static function memberPivot(array $data): array
    {
        $noStream = !empty($data['no_stream']);
        $urlExpired = !$noStream && !empty($data['url_expired']);
        $membersOnly = !$noStream && !$urlExpired && !empty($data['members_only']);
        $url = trim((string) ($data['video_url'] ?? ''));

        return [
            'video_url' => ($noStream || $urlExpired || $membersOnly || $url === '') ? null : $url,
            'no_stream' => $noStream,
            'url_expired' => $urlExpired,
            'members_only' => $membersOnly,
            // 管理画面から保存した時点で確認済みとみなす
            'needs_review' => false,
            'review_reason' => null,
        ];
    }

    /**
     * 「この特別回を削除」ボタン用。archive_section_memberは外部キーonDelete('cascade')
     * 済みのため、セクション削除だけで参加者の紐付けも自動的に消える。この日付に他の
     * セクションが一切残っていなければ、Onedayarchive自体も削除して完全に未登録へ戻す。
     */
    public function destroy(ArchiveSection $section)
    {
        if ($section->section_type !== 'special') {
            abort(404);
        }

        $archive = $section->onedayarchive;
        $section->delete();

        if ($archive && $archive->sections()->doesntExist()) {
            $archive->delete();
        }

        return redirect()
            ->route('admin.archives.special.index')
            ->with('success', '特別回を削除しました。');
    }

    /**
     * 「削除」ボタン用。誤って追加された参加者をその場でDBからも外す
     * （通常アーカイブ編集画面のAdminArchiveController::removeMemberと同じ考え方）。
     */
    public function removeMember(Request $request, ArchiveSection $section)
    {
        if ($section->section_type !== 'special') {
            abort(404);
        }

        $validated = $request->validate([
            'member_id' => ['required', 'integer', 'exists:members,id'],
        ]);

        $section->members()->detach($validated['member_id']);

        return response()->json(['ok' => true]);
    }

    /**
     * 新規登録フォーム（まだDB未保存）用の「この動画から参加者を抽出する」。
     * 保存済みArchiveSectionが無いため、日付＋ゲームジャンルだけで本人確認する点は
     * extractParticipantsFromVideo()と同じだが、こちらはDBへの保存は一切行わず、
     * 確認済み候補（members）のみを画面側の未保存フォーム状態に返す
     * （通常アーカイブ編集画面のextractParticipantsFromVideoと同じ「保存前の候補提示」の考え方）。
     */
    public function extractParticipantsForNewRegistration(Request $request, ParticipantComputationService $service)
    {
        $validated = $request->validate([
            'event_date' => ['required', 'date'],
            'member_id' => ['required', 'integer', 'exists:members,id'],
            'video_url' => ['required', 'string', 'max:2048'],
            'game_genre' => ['nullable', 'string', 'max:255'],
            'existing_member_ids' => ['nullable', 'array'],
            'existing_member_ids.*' => ['integer'],
        ]);

        $timezone = config('app.timezone', 'Asia/Tokyo');
        $eventDayStart = Carbon::parse($validated['event_date'], $timezone)->startOfDay();

        $result = $service->extractParticipantsFromVideoUrl(
            $validated['video_url'],
            'special',
            $eventDayStart,
            (int) $validated['member_id'],
            array_map('intval', $validated['existing_member_ids'] ?? []),
            $validated['game_genre'] ?? null
        );

        if (isset($result['error'])) {
            return response()->json(['message' => $result['message']], 422);
        }

        return response()->json($result);
    }

    /**
     * 「未入力メンバーの動画をチャンネルから探す」ボタン用。他メンバーの動画URLを起点にせず、
     * このセクションに参加者として選択済みだがvideo_urlが未入力のメンバーについて、
     * 本人のチャンネルをその日1日分の範囲で直接検索しURLを埋める（見つかれば確定扱い）。
     */
    public function fillMissingUrls(ArchiveSection $section, ParticipantComputationService $service)
    {
        if ($section->section_type !== 'special') {
            abort(404);
        }

        $timezone = config('app.timezone', 'Asia/Tokyo');
        $eventDayStart = Carbon::parse($section->onedayarchive->event_date, $timezone)->startOfDay();

        $filled = 0;
        $stillMissing = 0;

        foreach ($section->members as $member) {
            if (!empty($member->pivot->video_url) || $member->pivot->no_stream || $member->pivot->url_expired || $member->pivot->members_only) {
                continue;
            }

            $video = $service->findMemberVideoForDate($member, $eventDayStart);

            if ($video) {
                $section->members()->updateExistingPivot($member->id, [
                    'video_url' => $video['url'],
                    'needs_review' => false,
                    'review_reason' => null,
                ]);
                $filled++;
            } else {
                $stillMissing++;
            }
        }

        return response()->json(['filled' => $filled, 'still_missing' => $stillMissing]);
    }

    /**
     * 「この動画から参加者を抽出する」ボタン用。特別回は時間帯の定義が無いため、通常アーカイブ
     * 編集画面の同機能（時間帯重なりで本人確認）とは異なり、日付＋ゲームジャンル一致で本人確認する
     * （ParticipantComputationService::extractParticipantsFromVideoUrlの$gameGenre引数）。
     * 確認済み・要確認どちらの候補も、既存メンバーを消さずその場でDBへ追加する
     * （store()と同じsyncWithoutDetachingパターン）。
     */
    public function extractParticipantsFromVideo(Request $request, ArchiveSection $section, ParticipantComputationService $service)
    {
        if ($section->section_type !== 'special') {
            abort(404);
        }

        $validated = $request->validate([
            'member_id' => ['required', 'integer', 'exists:members,id'],
            'video_url' => ['required', 'string', 'max:2048'],
            'game_genre' => ['nullable', 'string', 'max:255'],
        ]);

        $timezone = config('app.timezone', 'Asia/Tokyo');
        $eventDayStart = Carbon::parse($section->onedayarchive->event_date, $timezone)->startOfDay();

        // 除外するのは既にURLが確定済みのメンバーだけにする。「要確認」でURL未確定のまま
        // 登録済みのメンバーまで除外すると、この動画から再照合してURLを見つけるチャンスが
        // 永久に無くなってしまう（syncWithoutDetachingは既存行のpivotも更新するため、
        // 再照合できればneeds_reviewの解消・URL補完がそのまま反映される）。
        $existingMemberIds = $section->members
            ->filter(fn (Member $member) => !empty($member->pivot->video_url))
            ->pluck('id')
            ->all();

        $result = $service->extractParticipantsFromVideoUrl(
            $validated['video_url'],
            $section->section_type,
            $eventDayStart,
            (int) $validated['member_id'],
            $existingMemberIds,
            $validated['game_genre'] ?? null
        );

        if (isset($result['error'])) {
            return response()->json(['message' => $result['message']], 422);
        }

        $reviewReason = '動画概要欄で検出されましたが、ゲームジャンル一致による本人確認ができませんでした。手動でURLを確認してください。';

        $memberData = collect($result['members'])->mapWithKeys(fn (array $member) => [
            $member['id'] => ['video_url' => $member['video_url'], 'needs_review' => false, 'review_reason' => null],
        ])->all();

        $memberData += collect($result['unverified_names'])->mapWithKeys(fn (array $member) => [
            $member['id'] => ['video_url' => null, 'needs_review' => true, 'review_reason' => $reviewReason],
        ])->all();

        if (!empty($memberData)) {
            $section->members()->syncWithoutDetaching($memberData);
        }

        return response()->json([
            'added' => count($result['members']),
            'needs_review' => count($result['unverified_names']),
        ]);
    }
}
