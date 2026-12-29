<?php

namespace App\Http\Controllers\Admin;

use App\Http\Controllers\Controller;
use App\Jobs\ComputeArchiveParticipantsJob;
use App\Jobs\ExtractParticipantsFromVideoJob;
use App\Models\ArchiveCandidate;
use App\Services\Archive\CandidateAutofill;
use App\Services\Archive\CandidatePresenter;
use App\Services\Archive\DayEditFingerprint;
use App\Models\ArchiveSectionAbsentMember;
use App\Models\Onedayarchive;
use App\Models\OfficialVideoCandidate;
use App\Services\Archive\OfficialCandidateImportService;
use App\Services\Archive\SpecialSeriesService;
use App\Services\Archive\VideoTimeLookup;
use App\Models\ArchiveSection;
use App\Models\Member;
use App\Models\Game;
use App\Models\SpecialSeries;
use App\Rules\OfficialYoutubeChannelUrl;
use App\Services\GameGenreInferenceService;
use App\Services\YoutubeMemberArchiveSyncService;
use Carbon\Carbon;
use Illuminate\Http\Request;
use Illuminate\Validation\ValidationException;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

class AdminArchiveController extends Controller
{
    private const SECTION_CONFIGS = [
        'pre' => '0次会',
        'primary' => '1次会',
        'secondary' => '2次会',
        'third' => '3次会',
        'fourth' => '4次会',
    ];

    public function index(Request $request)
    {
        if ($request->filled('year') && $request->filled('monthOnly')) {
            $month = sprintf('%04d-%02d', (int) $request->input('year'), (int) $request->input('monthOnly'));
        } else {
            $month = $request->input('month', now()->format('Y-m'));
        }

        $currentMonth = Carbon::parse($month . '-01');
        $startOfMonth = $currentMonth->copy()->startOfMonth();
        $endOfMonth = $currentMonth->copy()->endOfMonth();
        $daysInMonth = $startOfMonth->daysInMonth;
        $startWeekday = $startOfMonth->dayOfWeek; // 0:日曜, 1:月曜 ...

        $archives = Onedayarchive::with(['sections.members' => function ($query) {
        $query->withPivot('needs_review');
    }])
    ->get()
    ->keyBy('event_date');

$registeredGameNames = Game::pluck('name');

$earliestDate = Onedayarchive::min('event_date');
$latestDate = Onedayarchive::max('event_date');

$minYear = min((int) $currentMonth->format('Y'), $earliestDate ? (int) Carbon::parse($earliestDate)->format('Y') : (int) $currentMonth->format('Y'));
$maxYear = max((int) $currentMonth->format('Y'), $latestDate ? (int) Carbon::parse($latestDate)->format('Y') : (int) $currentMonth->format('Y'));

// 未判定の候補がある日に件数を出す（設計書11.3）
$pendingCandidateCounts = ArchiveCandidate::where('status', ArchiveCandidate::STATUS_PENDING)
    ->whereBetween('event_date', [$startOfMonth->format('Y-m-d'), $endOfMonth->format('Y-m-d')])
    ->selectRaw('event_date, COUNT(*) as aggregate')
    ->groupBy('event_date')
    ->pluck('aggregate', 'event_date')
    ->mapWithKeys(fn ($count, $date) => [Carbon::parse($date)->format('Y-m-d') => (int) $count]);

// 公式編集動画の欄が空の日に、未判定の公式の候補の件数を出す（設計書11.3・11.9）
$pendingOfficialCounts = OfficialVideoCandidate::where('status', OfficialVideoCandidate::STATUS_PENDING)
    ->whereBetween('candidate_date', [$startOfMonth->format('Y-m-d'), $endOfMonth->format('Y-m-d')])
    ->selectRaw('candidate_date, COUNT(*) as aggregate')
    ->groupBy('candidate_date')
    ->pluck('aggregate', 'candidate_date')
    ->mapWithKeys(fn ($count, $date) => [Carbon::parse($date)->format('Y-m-d') => (int) $count]);

$calendarDays = [];

for ($day = 1; $day <= $daysInMonth; $day++) {
    $date = $currentMonth->copy()->day($day)->format('Y-m-d');

    $archive = $archives->get($date);

    $calendarDays[] = [
        'day' => $day,
        'date' => $date,
        'archive' => $archive,
        'pending_candidates' => $pendingCandidateCounts->get($date, 0),
        'pending_official_candidates' => trim((string) $archive?->official_edited_video_url) === ''
            ? $pendingOfficialCounts->get($date, 0)
            : 0,
    ];
}
        

        return view('admin.archives.index', compact('month', 'currentMonth', 'calendarDays', 'daysInMonth', 'startWeekday', 'minYear', 'maxYear', 'registeredGameNames'));
    }

    /**
     * カレンダー一覧から「配信なしにする」「取り消す」で、その日の確認状態を切り替える。
     * 「未登録（未確認）」と「配信なし（確認済み）」を区別するために使う。
     */
    public function markNoStream(Request $request, string $date)
    {
        $validated = $request->validate([
            'no_stream' => ['required', 'boolean'],
            'month' => ['nullable', 'string'],
        ]);

        if ($validated['no_stream']) {
            Onedayarchive::updateOrCreate(
                ['event_date' => $date],
                ['no_stream' => true]
            );
        } else {
            $archive = Onedayarchive::where('event_date', $date)->first();

            // セクションに実データが無ければレコードごと削除し、完全に「未登録」へ戻す。
            // 公式の欄は毎日の取り込みでも入るので（設計書11.9）、URLがある日はレコードを残す。
            if ($archive
                && $archive->sections()->whereHas('members')->doesntExist()
                && blank($archive->official_video_url)
                && blank($archive->official_edited_video_url)) {
                $archive->delete();
            } elseif ($archive) {
                $archive->update(['no_stream' => false]);
            }
        }

        return redirect()
            ->route('admin.archives.index', array_filter(['month' => $validated['month'] ?? null]));
    }

    /**
     * 「仮完了にする」「完了にする」ボタン用。未着手→仮完了→完了の3段階を手動で切り替える。
     * 既に同じステータスが付いている状態でもう一度押すと未着手に戻す（トグル）。
     * 保存(update)処理では変更しないため、内容を編集してもステータスは維持される。
     */
    public function markStatus(Request $request, string $date)
    {
        $validated = $request->validate([
            'status' => ['required', 'string', 'in:tentative,done'],
        ]);

        $archive = Onedayarchive::where('event_date', $date)->first();
        $newStatus = ($archive && $archive->status === $validated['status']) ? null : $validated['status'];

        Onedayarchive::updateOrCreate(
            ['event_date' => $date],
            ['status' => $newStatus]
        );

        return redirect()->route('admin.archives.edit', ['date' => $date]);
    }

    public function edit(string $date)
{
    $archive = Onedayarchive::with(['sections.members'])
        ->where('event_date', $date)
        ->first();

    // 特別回の情報が登録済みの場合、通常アーカイブ編集画面の4次会の下に
    // 特別回編集画面へのボタンを出す（自動遷移はせず、通常の編集もできるようにする）。
    // 企画ごとの区切り（設計書11.23）など、同じ日にいくつもあれば全部出す。
    $specialSections = ($archive?->sections ?? collect())
        ->filter(fn (ArchiveSection $section) => $section->section_type === 'special' && $section->members->isNotEmpty())
        ->sortBy('id')
        ->values();

    if (!$archive) {
        $archive = new Onedayarchive();
        $archive->event_date = $date;
        $archive->official_title = '';
        $archive->official_video_url = '';
        $archive->official_edited_title = '';
        $archive->official_edited_video_url = '';
        $archive->thumbnail_url = '';
        $archive->description = '';
        $archive->setRelation('sections', collect());
    }

    $sectionRows = $this->sectionRows($archive);

    $members = Member::orderBy('name')->get();
    $games = Game::orderBy('name')->get();
    $registeredGameNamesForJs = $games->pluck('name')->values();

    $allMembersForJs = $members->map(fn ($member) => [
        'id' => $member->id,
        'name' => $member->name,
    ])->values();

    $initialSectionMembersForJs = $sectionRows->map(function (array $row) {
        return $row['section']->members->map(fn ($member) => [
            'id' => $member->id,
            'name' => $member->name,
            'video_url' => $member->pivot->video_url ?? '',
            'needs_review' => (bool) ($member->pivot->needs_review ?? false),
            'review_reason' => $member->pivot->review_reason ?? '',
            'no_stream' => (bool) ($member->pivot->no_stream ?? false),
            'url_expired' => (bool) ($member->pivot->url_expired ?? false),
            'members_only' => (bool) ($member->pivot->members_only ?? false),
        ])->values();
    });

    $candidatesForJs = $this->candidatesForJs($date);
    // 開いた時点で「フォームに入れた」状態にしておく確かな候補（設計書11.17）。保存するまでDBは変えない
    $candidateAutofill = app(CandidateAutofill::class);
    $autofillCandidatesForJs = $candidateAutofill->forDate($date);
    // その候補のタイトルから推定したゲーム（設計書11.18）。保存でエラーになって戻ったときは、人が空にした欄に入れ直さない
    $autofillGamesForJs = session()->hasOldInput() ? [] : $candidateAutofill->gamesFor($autofillCandidatesForJs);
    // 公式編集動画の候補（設計書11.9）。その日に投稿された公式チャンネルの動画
    $officialCandidatesForJs = OfficialVideoCandidate::whereDate('candidate_date', $date)
        ->orderBy('published_at')->get()->map->toView()->values();

    $specialTargetsForJs = $this->specialTargetsForJs($date);

    return view('admin.archives.edit', compact(
        'specialTargetsForJs',
        'date',
        'candidatesForJs',
        'autofillCandidatesForJs',
        'autofillGamesForJs',
        'officialCandidatesForJs',
        'archive',
        'sectionRows',
        'members',
        'games',
        'allMembersForJs',
        'initialSectionMembersForJs',
        'registeredGameNamesForJs',
        'specialSections'
    ) + [
        'sectionConfigs' => self::SECTION_CONFIGS,
        // 開いた時点の内容のしるし。保存のときに見比べる（設計書11.20）
        'loadedFingerprint' => app(DayEditFingerprint::class)->forDate($date),
    ]);
}

    /**
     * 日別編集画面の行。キーは送信名 sections[キー] と欄のIDに使う（設計書11.24）。
     * 1組目は「secondary」、2組目からは「secondary-枠のID」、これから足す組は「secondary-new」。
     *
     * @return Collection<string, array{type: string, type_label: string, label: string, number: int, is_new: bool, section: ArchiveSection}>
     */
    private function sectionRows(Onedayarchive $archive): Collection
    {
        $rows = collect();
        $blank = fn (string $type, string $label) => (new ArchiveSection([
            'section_type' => $type,
            'game_genre' => '',
            'section_title' => $label,
        ]))->setRelation('members', collect());
        $add = fn (string $key, string $type, int $number, bool $isNew, ArchiveSection $section) => $rows->put($key, [
            'type' => $type,
            'type_label' => self::SECTION_CONFIGS[$type],
            'label' => self::SECTION_CONFIGS[$type] . ($number > 1 || $archive->isSplit($type) ? "（{$number}組目）" : ''),
            'number' => $number,
            'is_new' => $isNew,
            'section' => $section,
        ]);

        foreach (self::SECTION_CONFIGS as $type => $label) {
            $groups = $archive->groupsOf($type);
            $add($type, $type, 1, false, $groups->first() ?? $blank($type, $label));

            if (in_array($type, ArchiveSection::GROUPABLE_TYPES, true)) {
                foreach ($groups->slice(1) as $i => $section) {
                    $add("{$type}-{$section->id}", $type, $i + 1, false, $section);
                }
                $add("{$type}-new", $type, max($groups->count(), 1) + 1, true, $blank($type, $label));
            }
        }

        return $rows;
    }

    public function update(Request $request, string $date, SpecialSeriesService $specialSeriesService, DayEditFingerprint $fingerprint)
    {
        // 開いたあとに登録が変わっていたら、古い内容で上書きしない（設計書11.20）。
        // しるしの無い保存（この確認を入れる前に開いた画面）は、登録が空の日だけ通す
        if ($request->input('loaded_fingerprint', $fingerprint->forEmptyDay()) !== $fingerprint->forDate($date)) {
            return redirect()
                ->route('admin.archives.edit', ['date' => $date])
                ->withErrors(['loaded_fingerprint' => '保存していません。この画面を開いたあとに、この日の登録が変わっていました。最新の内容を表示し直したので、直したいところをもう一度入れて保存してください。']);
        }

        $validated = $request->validate([
            'official_title' => ['nullable', 'string', 'max:255'],
            'official_video_url' => ['nullable', 'string', 'max:2048'],
            'official_edited_title' => ['nullable', 'string', 'max:255'],
            'official_edited_video_url' => ['nullable', 'string', 'max:2048', new OfficialYoutubeChannelUrl()],
            'thumbnail_url' => ['nullable', 'string', 'max:2048'],
            'description' => ['nullable', 'string'],

            'sections' => ['nullable', 'array'],
            'sections.*.genre' => ['nullable', 'string', 'max:255'],
            'sections.*.members' => ['nullable', 'array'],
            'sections.*.members.*.selected' => ['nullable'],
            'sections.*.members.*.video_url' => ['nullable', 'string'],
            'sections.*.members.*.no_stream' => ['nullable'],
            'sections.*.members.*.url_expired' => ['nullable'],
            'sections.*.members.*.members_only' => ['nullable'],
            // 候補ポップアップで「フォームに入れる」を押した候補。保存したときに承認にする（設計書11.2）
            'approved_candidates' => ['nullable', 'array'],
            'approved_candidates.*' => ['integer'],
            // 候補ポップアップで「入れる枠」に特別回を選んだ分。[入れる先][メンバーID] => 動画URL（設計書11.2）
            'special_entries' => ['nullable', 'array'],
            'special_entries.*' => ['array'],
            'special_entries.*.*' => ['nullable', 'string', 'max:2048'],
            // 公式の候補ポップアップで「これにする」を押した候補（設計書11.9）
            'approved_official_candidate' => ['nullable', 'integer'],
        ]);

        // ゲーム欄は、登録済みのゲームか未設定だけ保存できる（設計書11.6）。今の値から変えていないものは通す
        $existingArchive = Onedayarchive::with('sections')->where('event_date', $date)->first();
        foreach (array_keys(self::SECTION_CONFIGS) as $type) {
            $genre = $validated['sections'][$type]['genre'] ?? '';
            if (!Game::isSelectableName($genre, $existingArchive?->groupsOf($type)->first()?->game_genre)) {
                throw ValidationException::withMessages([
                    "sections.$type.genre" => self::SECTION_CONFIGS[$type] . "のゲーム「{$genre}」は登録されていません。一覧から選ぶか、新しいゲームとして登録してください。",
                ]);
            }
        }
        $extraGroups = $this->resolveExtraGroups($validated['sections'] ?? [], $existingArchive);

        $specialEntries = $this->resolveSpecialEntries($validated['special_entries'] ?? [], $date);

        // 人数ルール（1次会はメインメンバー2人以上など）は外した（設計書11.2、2026-12-06）。
        // 候補は人が見て保存するので、ソロ配信が勝手に入ることはない。

        $archive = Onedayarchive::updateOrCreate(
            ['event_date' => $date],
            [
                'official_title' => $validated['official_title'] ?? 'なし',
                'official_video_url' => $validated['official_video_url'] ?? '',
                'official_edited_title' => $validated['official_edited_title'] ?? '',
                'official_edited_video_url' => $validated['official_edited_video_url'] ?? '',
                'thumbnail_url' => $validated['thumbnail_url'] ?? '',
                'description' => $validated['description'] ?? '',
                // 実際に内容を保存した時点で「配信なし」ではなくなるため解除する。
                'no_stream' => false,
            ]
        );

        foreach (self::SECTION_CONFIGS as $type => $label) {
            $section = $this->saveSection(
                $archive,
                $type,
                $validated['sections'][$type]['genre'] ?? '',
                $label
            );

            $this->syncSectionMembers($section, $validated['sections'][$type]['members'] ?? []);
        }

        // 2組目から（設計書11.24）。参加者を全員外した組は、枠ごと消す
        foreach ($extraGroups as $group) {
            if (!$group['members']) {
                $group['section']->delete();
                continue;
            }
            $values = ['section_type' => $group['type'], 'game_genre' => $group['genre'], 'section_title' => self::SECTION_CONFIGS[$group['type']]];
            $section = $group['section'] ?? $archive->sections()->make();
            $section->fill($values)->save();
            $this->syncSectionMembers($section, $group['members']);
        }

        foreach ($specialEntries as [$target, $urls]) {
            $section = $target instanceof SpecialSeries ? $specialSeriesService->sectionFor($target, $date) : $target;
            $specialSeriesService->addKeepingExisting($section, $urls);
        }

        if (!empty($validated['approved_candidates'])) {
            ArchiveCandidate::whereIn('id', $validated['approved_candidates'])
                ->where('event_date', $date)
                ->update(['status' => ArchiveCandidate::STATUS_APPROVED, 'decided_at' => now()]);
        }

        // 公式の候補は、保存した欄にその動画が入っているときだけ承認にする。
        // ポップアップで選んだかどうかに関係なく、欄と同じ動画の候補はまとめて承認にする（設計書11.9）
        OfficialCandidateImportService::approveAlreadyFilled($date);

        return redirect()
            ->route('admin.archives.edit', ['date' => $date])
            ->with('success', '更新しました。');
    }

    public function autofillGames(
        string $date,
        YoutubeMemberArchiveSyncService $youtubeService,
        GameGenreInferenceService $gameGenreInference
    )
    {
        $archive = Onedayarchive::with(['sections.members'])
            ->where('event_date', $date)
            ->first();

        if (!$archive) {
            return redirect()
                ->route('admin.archives.edit', ['date' => $date])
                ->with('success', '自動入力できるアーカイブがありません。');
        }

        $updated = 0;

        foreach ($archive->sections as $section) {
            if (!empty($section->game_genre) && $section->game_genre !== 'Among Us') {
                continue;
            }

            $urls = $section->members
                ->pluck('pivot.video_url')
                ->filter()
                ->values()
                ->all();

            if (empty($urls)) {
                continue;
            }

            $videos = $youtubeService->fetchVideosByUrls($urls);
            $gameGenre = $gameGenreInference->inferFromVideos($videos);

            if (!$gameGenre || $section->game_genre === $gameGenre) {
                continue;
            }

            // 同じ日のほかの組と同じゲームにはしない（設計書11.24）
            if (in_array($section->section_type, ArchiveSection::GROUPABLE_TYPES, true)
                && $archive->groupsOf($section->section_type)->contains(fn (ArchiveSection $other) => $other->id !== $section->id
                    && Game::normalizeName((string) $other->game_genre) === Game::normalizeName($gameGenre))) {
                continue;
            }

            $section->update(['game_genre' => $gameGenre]);
            $updated++;
        }

        return redirect()
            ->route('admin.archives.edit', ['date' => $date])
            ->with('success', $updated > 0
                ? "ゲームタイトルを{$updated}件自動入力しました。"
                : '自動入力できるゲームタイトルは見つかりませんでした。');
    }

    /**
     * 「ゲーム内容と参加メンバーを抽出する」ボタン用。
     * まだvideo_urlが登録されていない日でも、アカウント登録済みの全メンバーを横断的に検索し、
     * セクション(0次会〜4次会)ごとの参加者・ゲームジャンル候補と、公式チャンネル（1つに固定）の
     * その日の投稿動画候補を求める（保存は行わず、画面側で各欄に反映するだけ）。
     *
     * 古い日付ほどYouTube/Twitchのページング遡りで数分かかることがあり、Webリクエスト内で
     * 同期実行するとタイムアウトするため、実処理はジョブキューに投げてすぐ202を返す。
     * 画面側はcomputeParticipantsStatusをポーリングして完了を待つ。
     */
    public function computeParticipants(string $date)
    {
        $token = (string) Str::uuid();

        Cache::put(
            ComputeArchiveParticipantsJob::cacheKey($date, $token),
            ['status' => 'pending'],
            now()->addMinutes(30)
        );

        ComputeArchiveParticipantsJob::dispatch($date, $token);

        return response()->json(['token' => $token], 202);
    }

    /**
     * computeParticipantsが投げたジョブの進捗確認用。
     * status: pending（処理中）/ done（完了、sections・officialを含む）/ failed（失敗、messageを含む）。
     */
    public function computeParticipantsStatus(string $date, string $token)
    {
        $result = Cache::get(ComputeArchiveParticipantsJob::cacheKey($date, $token));

        if (!$result) {
            return response()->json([
                'status' => 'failed',
                'message' => '抽出処理の状態が見つかりません。時間を置いて再度お試しください。',
            ], 404);
        }

        return response()->json($result);
    }

    /**
     * 「この動画から参加者を抽出する」ボタン用。既に登録済みの1動画のURLを起点に、その概要欄から
     * 他の参加者候補を検出する（本人の配信で裏付けが取れた候補のみ）。保存は行わず、画面側の
     * 未保存フォーム状態に候補を追加するだけ（compute-participantsと同じ扱い）。
     *
     * 検出した候補人数×対応プラットフォーム数ぶんライブAPI呼び出しが発生し、Webリクエスト内の
     * 同期実行だとタイムアウトするため、compute-participantsと同じくジョブキューに投げてすぐ202を返す。
     * 画面側はextractParticipantsFromVideoStatusをポーリングして完了を待つ。
     */
    public function extractParticipantsFromVideo(Request $request, string $date)
    {
        $validated = $request->validate([
            'section_type' => ['required', 'string', 'in:' . implode(',', array_keys(self::SECTION_CONFIGS))],
            'member_id' => ['required', 'integer', 'exists:members,id'],
            'video_url' => ['required', 'string', 'max:2048'],
            'existing_member_ids' => ['nullable', 'array'],
            'existing_member_ids.*' => ['integer'],
        ]);

        $token = (string) Str::uuid();

        Cache::put(
            ExtractParticipantsFromVideoJob::cacheKey($date, $token),
            ['status' => 'pending'],
            now()->addMinutes(30)
        );

        ExtractParticipantsFromVideoJob::dispatch(
            $validated['video_url'],
            $validated['section_type'],
            $date,
            (int) $validated['member_id'],
            array_map('intval', $validated['existing_member_ids'] ?? []),
            $token
        );

        return response()->json(['token' => $token], 202);
    }

    /**
     * extractParticipantsFromVideoが投げたジョブの進捗確認用。
     * status: pending（処理中）/ done（完了、members・unverified_names・videoを含む）/ failed（失敗、messageを含む）。
     */
    public function extractParticipantsFromVideoStatus(string $date, string $token)
    {
        $result = Cache::get(ExtractParticipantsFromVideoJob::cacheKey($date, $token));

        if (!$result) {
            return response()->json([
                'status' => 'failed',
                'message' => '抽出処理の状態が見つかりません。時間を置いて再度お試しください。',
            ], 404);
        }

        return response()->json($result);
    }

    /**
     * 動画URL欄の下に出す、配信の開始・終了時刻（設計書11.22）。画面が開いたあとに別に呼ばれる。見るためだけで、DBは変えない。
     */
    public function videoTimes(Request $request, string $date, VideoTimeLookup $lookup)
    {
        $validated = $request->validate([
            'urls' => ['required', 'array', 'max:200'],
            'urls.*' => ['required', 'string', 'max:2048'],
        ]);

        return response()->json(['labels' => (object) $lookup->labels($validated['urls'], $date)]);
    }

    /**
     * 「急遽不参加」ボタン用。参加者候補として名前は挙がったが実際には参加しなかったことが
     * 確認できたメンバーを記録する。他メンバーの動画の概要欄に名前が残っている限り、
     * 「参加メンバーを抽出する」を再実行するたびに検出されてしまうため、以後の抽出結果からは
     * 除外する（既にDBへ保存済みのセクション参加者であれば、そちらからも外す）。
     */
    public function markAbsent(Request $request, string $date, DayEditFingerprint $fingerprint)
    {
        $validated = $request->validate([
            'section_type' => ['required', 'string', 'in:' . implode(',', array_keys(self::SECTION_CONFIGS))],
            'member_id' => ['required', 'integer', 'exists:members,id'],
            'section_key' => ['nullable', 'string'],
        ]);

        // 押した組の人だけを外す。見つからなければ何も変えない（設計書11.24）
        $section = $this->sectionForKey($date, $validated['section_type'], $validated['section_key'] ?? null);
        $before = $fingerprint->forDate($date);

        ArchiveSectionAbsentMember::firstOrCreate([
            'event_date' => $date,
            'section_type' => $validated['section_type'],
            'member_id' => $validated['member_id'],
        ]);

        $section?->members()->detach($validated['member_id']);

        // この画面からの変更なので、画面が持っているしるしも新しくする（設計書11.20）
        return response()->json(['ok' => true, 'fingerprint' => ['before' => $before, 'after' => $fingerprint->forDate($date)]]);
    }

    /**
     * 「削除」ボタン用。参加者候補として誤って追加されたメンバーをその場でDBからも外す。
     * 「急遽不参加」と異なりArchiveSectionAbsentMemberへの記録は行わないため、
     * 再度「参加メンバーを抽出する」を実行すれば同じ候補が再び挙がりうる。
     */
    public function removeMember(Request $request, string $date, DayEditFingerprint $fingerprint)
    {
        $validated = $request->validate([
            'section_type' => ['required', 'string', 'in:' . implode(',', array_keys(self::SECTION_CONFIGS))],
            'member_id' => ['required', 'integer', 'exists:members,id'],
            'section_key' => ['nullable', 'string'],
        ]);

        // 押した組の人だけを外す。見つからなければ何も変えない（設計書11.24）
        $section = $this->sectionForKey($date, $validated['section_type'], $validated['section_key'] ?? null);
        $before = $fingerprint->forDate($date);

        $section?->members()->detach($validated['member_id']);

        // この画面からの変更なので、画面が持っているしるしも新しくする（設計書11.20）
        return response()->json(['ok' => true, 'fingerprint' => ['before' => $before, 'after' => $fingerprint->forDate($date)]]);
    }

    /**
     * 日別編集画面の行のキー（sectionRows()）が指す枠。まだ保存していない組なら null。
     */
    private function sectionForKey(string $date, string $type, ?string $key): ?ArchiveSection
    {
        $groups = Onedayarchive::with('sections')->where('event_date', $date)->first()?->groupsOf($type) ?? collect();

        if ($key === null || $key === $type) {
            return $groups->first();
        }

        if ($key === "{$type}-new") {
            return null;
        }

        return $groups->first(fn (ArchiveSection $section) => "{$type}-{$section->id}" === $key) ?? abort(404);
    }

    /**
     * 送られてきた2組目からの分を確かめる（設計書11.24）。1つでもおかしければ何も保存しない。
     * section が null なら新しい組、members が空なら枠ごと消す組。
     *
     * @return array<int, array{type: string, section: ?ArchiveSection, genre: string, members: array}>
     */
    private function resolveExtraGroups(array $input, ?Onedayarchive $archive): array
    {
        $fail = fn (string $key, string $message) => throw ValidationException::withMessages(["sections.{$key}.genre" => $message]);
        $resolved = [];
        // 種類 => [枠のIDか新しい組のキー => ゲーム]。送られてこなかった組は、今の値のまま比べる
        $genres = [];

        foreach (ArchiveSection::GROUPABLE_TYPES as $type) {
            $genres[$type] = ($archive?->groupsOf($type) ?? collect())->slice(1)
                ->mapWithKeys(fn (ArchiveSection $section) => ["{$type}-{$section->id}" => (string) $section->game_genre])->all();
            $genres[$type][$type] = (string) ($input[$type]['genre'] ?? '');
        }

        foreach (array_diff_key($input, self::SECTION_CONFIGS) as $key => $data) {
            preg_match('/^(.+)-(new|\d+)$/', (string) $key, $m);
            $type = $m[1] ?? '';
            if (!in_array($type, ArchiveSection::GROUPABLE_TYPES, true)) {
                $fail($key, '入れる枠が見つかりません。画面を読み込み直してください。');
            }

            $groups = $archive?->groupsOf($type) ?? collect();
            $isNew = $m[2] === 'new';
            $index = $isNew ? max($groups->count(), 1) : $groups->search(fn (ArchiveSection $section) => $section->id === (int) $m[2]);
            if (!$index) { // 見つからない（false）か、1組目（0）
                $fail($key, '入れる組が見つかりません。画面を読み込み直してください。');
            }

            $section = $isNew ? null : $groups[$index];
            $label = self::SECTION_CONFIGS[$type] . '（' . ($index + 1) . '組目）';
            $genre = trim((string) ($data['genre'] ?? ''));
            $members = $data['members'] ?? [];

            if (!$members) {
                if ($isNew && $genre !== '') {
                    $fail($key, "{$label}に参加者がいません。参加者を足すか、「この組をやめる」を押してください。");
                }
                if ($section && DB::table('amongus_records')->where('archive_section_id', $section->id)->exists()) {
                    $fail($key, "{$label}にはAmong Usの成績が登録されているので、参加者を全員外して消すことはできません。");
                }
                unset($genres[$type][$key]);
                if ($section) {
                    $resolved[] = compact('type', 'section', 'genre', 'members');
                }
                continue;
            }

            if ($genre === '') {
                $fail($key, "{$label}のゲームを入れてください。組はゲーム欄で見分けます。");
            }
            if (!Game::isSelectableName($genre, $section?->game_genre)) {
                $fail($key, "{$label}のゲーム「{$genre}」は登録されていません。一覧から選ぶか、新しいゲームとして登録してください。");
            }
            $genres[$type][$key] = $genre;
            $resolved[] = compact('type', 'section', 'genre', 'members');
        }

        foreach ($genres as $type => $list) {
            $names = array_filter(array_map(fn (string $genre) => Game::normalizeName($genre), $list));
            if (count($names) !== count(array_unique($names))) {
                $same = $list[array_key_first(array_diff_key($names, array_unique($names)))];
                $fail($type, self::SECTION_CONFIGS[$type] . "の組が、どちらも「{$same}」になっています。同じゲームなら1つの組にまとめてください。");
            }
        }

        return $resolved;
    }

    /**
     * 候補ポップアップの「却下」「保留」「未判定に戻す」。押した時点で保存する（設計書11.2）。
     * 「承認」はここでは受け付けない（フォームを保存したときだけ承認になる）。
     */
    public function updateCandidateStatus(Request $request, string $date, ArchiveCandidate $candidate)
    {
        if ($candidate->event_date->format('Y-m-d') !== $date) {
            abort(404);
        }

        $validated = $request->validate([
            'status' => ['required', 'in:' . implode(',', [
                ArchiveCandidate::STATUS_PENDING,
                ArchiveCandidate::STATUS_REJECTED,
                ArchiveCandidate::STATUS_HELD,
            ])],
        ]);

        $candidate->update([
            'status' => $validated['status'],
            'decided_at' => $validated['status'] === ArchiveCandidate::STATUS_PENDING ? null : now(),
        ]);

        return response()->json([
            'status' => $candidate->status,
            'label' => ArchiveCandidate::STATUS_LABELS[$candidate->status],
        ]);
    }

    /**
     * 候補ポップアップの「入れる枠」に出す特別回（設計書11.2）。
     * その日に登録済みの1日だけの特別回と、まとめの中の企画（どちらも section-ID。企画は設計書11.23）、
     * 日付をまたぐまとめ（series-ID。企画名の無い区切りに入れる。その日の分がまだ無いものも）。
     * members は登録済みの人（メンバーID => URLを入れられるか）。
     */
    private function specialTargetsForJs(string $date): array
    {
        $sections = ArchiveSection::with('members')
            ->where('section_type', 'special')
            ->whereHas('onedayarchive', fn ($q) => $q->whereDate('event_date', $date))
            ->orderBy('id')
            ->get();
        $registered = fn (?ArchiveSection $section) => (object) ($section?->members ?? collect())
            ->mapWithKeys(fn (Member $m) => [$m->id => trim((string) $m->pivot->video_url) === ''
                && !$m->pivot->no_stream && !$m->pivot->url_expired && !$m->pivot->members_only])
            ->all();

        $oneDay = $sections->whereNull('special_series_id')
            ->filter(fn (ArchiveSection $section) => $section->members->isNotEmpty())
            ->map(fn (ArchiveSection $section) => [
                'key' => "section-{$section->id}",
                'label' => '特別回: ' . ($section->tournament_name ?: '名前なし') . '（この日だけ）',
                'members' => $registered($section),
            ]);
        $programs = $sections->filter(fn (ArchiveSection $section) => $section->programName() !== null)
            ->map(fn (ArchiveSection $section) => [
                'key' => "section-{$section->id}",
                'label' => "特別回: {$section->tournament_name}／{$section->programName()}",
                'members' => $registered($section),
            ]);
        $series = SpecialSeries::orderByDesc('id')->get()
            ->map(fn (SpecialSeries $s) => [
                'key' => "series-{$s->id}",
                'label' => "特別回: {$s->name}",
                'members' => $registered($sections->first(fn (ArchiveSection $section) => $section->special_series_id === $s->id
                    && $section->programName() === null)),
            ]);

        return $oneDay->values()->concat($programs->values())->concat($series)->all();
    }

    /**
     * 送られてきた特別回の分を確かめ、[入れる先, メンバーID => URL] の組にする。1つでもおかしければ何も保存しない。
     *
     * @return array<int, array{0: ArchiveSection|SpecialSeries, 1: array<int, ?string>}>
     */
    private function resolveSpecialEntries(array $entries, string $date): array
    {
        $resolved = [];
        foreach ($entries as $key => $urls) {
            $target = null;
            if (preg_match('/^(section|series)-(\d+)$/', (string) $key, $m)) {
                $target = $m[1] === 'series'
                    ? SpecialSeries::find((int) $m[2])
                    : ArchiveSection::whereKey((int) $m[2])
                        ->where('section_type', 'special')
                        ->whereHas('onedayarchive', fn ($q) => $q->whereDate('event_date', $date))
                        ->first();
                // まとめの、企画名の無い区切りは series-ID で受ける
                if ($target instanceof ArchiveSection && $target->special_series_id !== null && $target->programName() === null) {
                    $target = null;
                }
            }
            if (!$target) {
                throw ValidationException::withMessages(['special_entries' => '選んだ特別回が見つかりません。画面を読み込み直してください。']);
            }
            if (Member::whereIn('id', array_keys($urls))->count() !== count($urls)) {
                throw ValidationException::withMessages(['special_entries' => '特別回に入れるメンバーが見つかりません。画面を読み込み直してください。']);
            }
            $resolved[] = [$target, $urls];
        }

        return $resolved;
    }

    /**
     * 日別編集画面の候補ポップアップ用のデータ。区切り（pre〜fourth）ごとと、それ以外（特別回・時間帯外）に分ける。
     */
    private function candidatesForJs(string $date): array
    {
        $grouped = [];
        foreach (app(CandidatePresenter::class)->forDate($date) as $candidate) {
            $key = array_key_exists($candidate['section_type'] ?? '', self::SECTION_CONFIGS) ? $candidate['section_type'] : 'other';
            $grouped[$key][] = $candidate;
        }

        return $grouped;
    }

    private function saveSection(
        Onedayarchive $archive,
        string $sectionType,
        ?string $gameGenre,
        string $sectionTitle = ''
    ): ArchiveSection {
        // 組が分かれている日（設計書11.24）は、先に登録した1組目を直す（sections() は登録した順）
        return $archive->sections()->updateOrCreate(
            ['section_type' => $sectionType],
            [
                'game_genre' => $gameGenre ?? '',
                'section_title' => $sectionTitle,
            ]
        );
    }

    private function syncSectionMembers(ArchiveSection $section, array $members): void
    {
        $syncData = [];

        foreach ($members as $memberId => $data) {
            $syncData[$memberId] = [
                'video_url' => $data['video_url'] ?? null,
                'no_stream' => !empty($data['no_stream']),
                'url_expired' => !empty($data['url_expired']),
                'members_only' => !empty($data['members_only']),
                // 管理画面から保存した時点で確認済みとみなし、要確認フラグを解除する
                'needs_review' => false,
                'review_reason' => null,
            ];
        }

        $section->members()->sync($syncData);
    }
}
