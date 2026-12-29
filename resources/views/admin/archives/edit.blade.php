@extends('layouts.admin')

@section('content')
<div class="w-full max-w-6xl rounded-2xl border border-gray-200 bg-white p-8 shadow-sm">
    <div class="mb-8 flex items-center justify-between">
        <h1 class="text-4xl font-bold text-gray-800">
            {{ \Carbon\Carbon::parse($date)->format('Y年n月j日') }} の編集
        </h1>

        <div class="flex items-center gap-3">
            @php
                // 却下した候補は数えない。全部却下ならボタンを出さない（設計書11.2）
                $otherCandidates = collect($candidatesForJs['other'] ?? [])->where('status', '!=', 'rejected');
                $otherPending = $otherCandidates->where('status', 'pending')->count();
            @endphp
            @if($otherCandidates->isNotEmpty())
                <button type="button" class="candidate-open-btn rounded-xl border border-indigo-400 bg-indigo-50 px-5 py-3 text-sm font-bold text-indigo-700 hover:bg-indigo-100"
                        data-group="other" data-label="枠外（特別回・時間帯外）" data-prefix="枠外の候補">
                    枠外の候補 {{ $otherCandidates->count() }}件@if($otherPending)（未判定 {{ $otherPending }}）@endif
                </button>
            @endif

            <button type="button" id="compute-participants-btn"
                    data-url="{{ route('admin.archives.compute-participants', ['date' => $date]) }}"
                    data-status-url-template="{{ route('admin.archives.compute-participants.status', ['date' => $date, 'token' => '__TOKEN__']) }}"
                    class="rounded-xl border border-blue-400 bg-blue-50 px-5 py-3 text-sm font-medium text-blue-700 hover:bg-blue-100">
                ゲーム内容と参加メンバーを抽出する
            </button>

            <a href="{{ route('admin.archives.index', ['month' => \Carbon\Carbon::parse($date)->format('Y-m')]) }}"
               class="rounded-xl border border-gray-300 px-5 py-3 text-sm font-medium hover:bg-gray-50">
                一覧へ戻る
            </a>
        </div>
    </div>

    <div id="compute-participants-message" class="mb-6 hidden rounded-xl border px-4 py-3 text-sm font-bold"></div>

    {{-- 開いた時点でフォームに入れておいた確かな候補（設計書11.17）。保存するまでDBは変わらない --}}
    <div id="autofill-banner" style="display: none" class="mb-6 rounded-xl border border-amber-400 bg-amber-50 px-4 py-3 text-sm font-bold text-amber-800"></div>

    @if(session('success') === '更新しました。')
        <div id="save-success-modal" class="fixed inset-0 z-50 flex items-center justify-center bg-black/40 p-4">
            <div class="w-full max-w-md rounded-2xl bg-white p-6 shadow-xl">
                <h3 class="mb-2 text-lg font-bold text-gray-800">保存しました</h3>
                <p class="mb-6 text-sm text-gray-600">続けてこの日の配信アーカイブを取得しますか？</p>
                <div class="flex justify-end gap-3">
                    <button type="button" id="save-success-close"
                            class="rounded-lg border border-gray-300 px-4 py-2 text-sm font-medium hover:bg-gray-50">
                        閉じる
                    </button>
                    <a href="{{ route('admin.archive-import.index', ['date' => $date]) }}"
                       class="rounded-lg bg-green-500 px-4 py-2 text-sm font-bold text-white hover:bg-green-600">
                        取得画面へ
                    </a>
                </div>
            </div>
        </div>
        <script>
            document.getElementById('save-success-close')?.addEventListener('click', function () {
                document.getElementById('save-success-modal')?.remove();
            });
        </script>
    @elseif(session('success'))
        <div class="mb-6 rounded-xl border border-green-200 bg-green-50 px-4 py-3 text-sm font-bold text-green-700">
            {{ session('success') }}
        </div>
    @endif

    @if($errors->any())
        <div class="mb-6 rounded-xl border border-red-200 bg-red-50 px-4 py-3 text-sm font-bold text-red-700">
            @foreach($errors->all() as $error)
                <p>{{ $error }}</p>
            @endforeach
        </div>
    @endif

    <form action="{{ route('admin.archives.update', ['date' => $date]) }}" method="POST" class="space-y-8">
        @csrf
        {{-- 開いた時点の内容のしるし。開いたあとに登録が変わっていたら、保存を止める（設計書11.20） --}}
        <input type="hidden" name="loaded_fingerprint" id="loaded-fingerprint-input" value="{{ $loadedFingerprint }}">
        <div id="approved-candidates-inputs"></div>

        <div class="rounded-2xl border border-gray-200 bg-gray-50 p-6">
            <div class="mb-4 flex flex-wrap items-center gap-3">
                <h2 class="text-xl font-bold text-gray-800">公式編集動画</h2>
                <button type="button" id="official-candidates-btn" style="display: none"
                        class="rounded-lg border border-green-400 bg-white px-3 py-1 text-sm font-bold text-green-700 hover:bg-green-50"></button>
            </div>
            <input type="hidden" name="approved_official_candidate" id="approved-official-candidate-input" value="">

            <input type="hidden" name="official_title" value="{{ old('official_title', $archive->official_title) }}">
            <input type="hidden" name="official_video_url" value="{{ old('official_video_url', $archive->official_video_url) }}">

            <div class="rounded-xl border border-gray-200 bg-white p-5">
                <div class="grid gap-5 lg:grid-cols-2">
                    <div>
                        <label class="mb-2 block text-sm font-medium text-gray-700">動画タイトル</label>
                        <input
                            type="text"
                            id="official-edited-title-input"
                            name="official_edited_title"
                            value="{{ old('official_edited_title', $archive->official_edited_title) }}"
                            class="w-full rounded-lg border border-gray-300 px-4 py-3"
                            placeholder="公式編集動画のタイトル"
                        >
                    </div>

                    <div>
                        <label class="mb-2 block text-sm font-medium text-gray-700">動画URL</label>
                        <input
                            type="text"
                            id="official-edited-url-input"
                            name="official_edited_video_url"
                            value="{{ old('official_edited_video_url', $archive->official_edited_video_url) }}"
                            class="w-full rounded-lg border border-gray-300 px-4 py-3"
                            placeholder="公式編集動画のURL"
                        >
                    </div>
                </div>
            </div>
        </div>

        <div class="overflow-hidden rounded-2xl border border-gray-300">
            <div class="grid grid-cols-4 bg-gray-50 text-center text-sm font-bold text-gray-700">
                <div class="border-r border-gray-300 p-4">区分</div>
                <div class="border-r border-gray-300 p-4">タイトル / ジャンル</div>
                <div class="border-r border-gray-300 p-4">参加者</div>
                <div class="p-4">動画URL</div>
            </div>

            @foreach($sectionRows as $key => $row)
                @php
                    ['type' => $type, 'label' => $label, 'section' => $section] = $row;
                    // これから足す組（設計書11.24）は、ボタンを押すまで出さない。保存でエラーになって戻ったときは出しておく
                    $isHiddenRow = $row['is_new'] && !old("sections.$key.genre");
                @endphp

                @if($row['is_new'])
                    <div id="{{ $key }}-add-box" class="border-t border-gray-300 px-5 py-3" @if(!$isHiddenRow) style="display: none" @endif>
                        <button type="button" class="add-group-btn rounded-lg border border-indigo-400 px-3 py-1 text-sm font-bold text-indigo-700 hover:bg-indigo-50" data-key="{{ $key }}">
                            ＋ {{ $row['type_label'] }}にもう1組足す
                        </button>
                        <span class="ml-2 text-xs text-gray-500">同じ時間に別のゲームをしていた組を、分けて登録します</span>
                    </div>
                @endif

                <div id="{{ $key }}-section-row" class="grid grid-cols-4 border-t border-gray-300" @if($isHiddenRow) style="display: none" @endif>
                    <div class="border-r border-gray-300 p-5 font-bold text-gray-800">
                        {{ $label }}
                        <p class="mt-1 text-xs font-normal text-gray-500">{{ \App\Services\Archive\SectionTimeWindows::windowLabel($type) }}</p>

                        @php
                            $sectionCandidates = collect($candidatesForJs[$type] ?? [])->where('status', '!=', 'rejected');
                            $sectionPending = $sectionCandidates->where('status', 'pending')->count();
                        @endphp
                        @if($row['is_new'])
                            <button type="button" class="cancel-group-btn mt-3 rounded-lg border border-gray-300 px-3 py-1 text-xs font-bold text-gray-600 hover:bg-gray-50" data-key="{{ $key }}">
                                この組をやめる
                            </button>
                        @elseif($row['number'] === 1 && $archive->isSplit($type))
                            <p class="mt-2 text-xs font-normal text-gray-500">組が分かれている日は、候補やゲームを自動では入れません。候補を入れるときに、どちらの組かを選んでください。</p>
                        @elseif($row['number'] > 1)
                            <p class="mt-2 text-xs font-normal text-gray-500">参加者を全員外して保存すると、この組は消えます。</p>
                        @endif
                        {{-- 候補は種類ごとに1か所（1組目）に出す。どの組に入れるかはポップアップで選ぶ --}}
                        @if($row['number'] === 1 && $sectionCandidates->isNotEmpty())
                            <button type="button"
                                    class="candidate-open-btn mt-3 block w-full rounded-lg border px-3 py-2 text-left text-xs font-bold {{ $sectionPending ? 'border-indigo-400 bg-indigo-50 text-indigo-700 hover:bg-indigo-100' : 'border-gray-300 text-gray-500 hover:bg-gray-50' }}"
                                    data-group="{{ $type }}" data-label="{{ $row['type_label'] }}" data-prefix="候補">
                                候補 {{ $sectionCandidates->count() }}件@if($sectionPending)<br>（未判定 {{ $sectionPending }}）@endif
                            </button>
                        @endif
                    </div>

                    <div class="border-r border-gray-300 p-5">
                        @php
                            $selectedGenre = old("sections.$key.genre", $section->game_genre);
                        @endphp

                        <label class="mb-2 block text-sm font-medium text-gray-700">{{ $label }}のゲーム</label>
                        {{-- 検索して選ぶ・無ければその場で登録（設計書11.6） --}}
                        @include('admin.archives.partials.game-picker', [
                            'id' => "{$key}-genre-select",
                            'name' => "sections[{$key}][genre]",
                            'value' => $selectedGenre,
                            'current' => $section->game_genre,
                        ])
                    </div>

                    <div class="border-r border-gray-300 p-5">
                        <label class="mb-2 block text-sm font-medium text-gray-700">{{ $label }}の参加者</label>

                        <div class="relative">
                            <input
                                type="text"
                                id="{{ $key }}-member-search"
                                class="w-full rounded-lg border border-gray-300 px-3 py-2"
                                placeholder="参加者名で検索"
                                autocomplete="off"
                            >

                            <div
                                id="{{ $key }}-member-suggestions"
                                class="absolute z-10 mt-1 hidden w-full rounded-lg border border-gray-200 bg-white shadow"
                            ></div>
                        </div>

                        <div id="{{ $key }}-member-tags" class="mt-3 space-y-2"></div>
                        <div id="{{ $key }}-member-hidden-inputs"></div>
                    </div>

                    <div class="p-5">
                        <label class="mb-2 block text-sm font-medium text-gray-700">{{ $label }}の動画URL</label>
                        <div id="{{ $key }}-member-url-inputs" class="space-y-3"></div>
                    </div>
                </div>
            @endforeach
        </div>

        {{-- 候補ポップアップの「入れる枠」で特別回を選んだ分（設計書11.2）。「保存する」で登録する --}}
        <div id="special-entries-box" style="display: none" class="rounded-2xl border border-indigo-200 bg-white p-6">
            <h2 class="text-lg font-bold text-gray-800">特別回に入れる分</h2>
            <p class="mb-4 mt-1 text-xs text-gray-500">まだ保存していません。「保存する」を押すと登録します。</p>
            <div id="special-entries-list" class="space-y-4"></div>
        </div>

        @if($specialSections->isNotEmpty())
            <div class="rounded-2xl border border-indigo-200 bg-indigo-50 px-6 py-5">
                <p class="text-sm font-bold text-indigo-700">この日は特別回としても登録されています。</p>
                <ul class="mt-3 space-y-2">
                    @foreach($specialSections as $specialSection)
                        <li class="flex items-center justify-between gap-4 text-sm text-indigo-700">
                            <span>
                                {{ $specialSection->tournament_name ?: ($specialSection->game_genre ?: '名前なし') }}@if($specialSection->programName() !== null)／{{ $specialSection->programName() }}@endif（{{ $specialSection->members->count() }}人）
                            </span>
                            {{-- まとめの区切り（設計書11.11）は、まとめの画面で編集する --}}
                            <a href="{{ $specialSection->special_series_id
                                    ? route('admin.archives.special-series.show', ['series' => $specialSection->special_series_id]) . '#series-section-' . $specialSection->id
                                    : route('admin.archives.special.index') . '#special-section-' . $specialSection->id }}"
                               class="flex-shrink-0 rounded-lg bg-indigo-500 px-4 py-2 text-xs font-bold text-white hover:bg-indigo-600">
                                特別回の編集画面を開く
                            </a>
                        </li>
                    @endforeach
                </ul>
            </div>
        @endif

        <div class="rounded-2xl border border-gray-200 p-6">
            <h2 class="mb-4 text-lg font-bold text-gray-800">この日はどんなことが起きてた？</h2>
            <textarea
                name="description"
                rows="5"
                class="w-full rounded-lg border border-gray-300 px-4 py-3"
                placeholder="その日の補足メモ"
            >{{ old('description', $archive->description) }}</textarea>
        </div>

        <div class="flex items-center justify-between">
            <a href="{{ route('admin.archives.edit', ['date' => \Carbon\Carbon::parse($date)->copy()->subDay()->format('Y-m-d')]) }}"
               class="rounded-lg border border-gray-300 px-4 py-2 hover:bg-gray-50">
                前日
            </a>

            <a href="{{ route('admin.archives.index', ['month' => \Carbon\Carbon::parse($date)->format('Y-m')]) }}"
               class="rounded-lg border border-gray-300 px-4 py-2 hover:bg-gray-50">
                カレンダーに戻る
            </a>

            <a href="{{ route('admin.archives.edit', ['date' => \Carbon\Carbon::parse($date)->copy()->addDay()->format('Y-m-d')]) }}"
               class="rounded-lg border border-gray-300 px-4 py-2 hover:bg-gray-50">
                翌日
            </a>
        </div>

        <div class="text-center">
            <button
                type="submit"
                formaction="{{ route('admin.archives.autofill-games', ['date' => $date]) }}"
                formmethod="POST"
                class="mr-3 rounded-xl border border-green-500 px-8 py-4 text-lg font-bold text-green-700 hover:bg-green-50">
                ゲーム自動入力
            </button>

            <button
                type="submit"
                class="rounded-xl bg-green-500 px-8 py-4 text-lg font-bold text-white hover:bg-green-600">
                保存する
            </button>
        </div>
    </form>

    @php
        $hasSavedContent = $archive->exists
            && $archive->sections->contains(fn ($section) => $section->members->isNotEmpty());
    @endphp

    <div class="mt-4 flex items-center justify-center gap-3">
        <button type="button" class="mark-status-btn rounded-xl border px-6 py-3 text-sm font-bold {{ $archive->status === 'tentative' ? 'border-amber-500 bg-amber-100 text-amber-800' : 'border-amber-300 text-amber-700 hover:bg-amber-50' }}"
                data-url="{{ route('admin.archives.mark-status', ['date' => $date]) }}"
                data-status="tentative">
            {{ $archive->status === 'tentative' ? '仮完了を解除' : '仮完了にする' }}
        </button>

        <button type="button" class="mark-status-btn rounded-xl border px-6 py-3 text-sm font-bold {{ $archive->status === 'done' ? 'border-green-500 bg-green-100 text-green-800' : 'border-green-300 text-green-700 hover:bg-green-50' }}"
                data-url="{{ route('admin.archives.mark-status', ['date' => $date]) }}"
                data-status="done">
            {{ $archive->status === 'done' ? '完了を解除' : '完了にする' }}
        </button>
    </div>

    <div class="mt-4 text-center">
        <button type="button" id="mark-no-stream-btn"
                data-has-content="{{ $hasSavedContent ? '1' : '0' }}"
                data-url="{{ route('admin.archives.mark-no-stream', ['date' => $date]) }}"
                data-month="{{ \Carbon\Carbon::parse($date)->format('Y-m') }}"
                class="rounded-xl border border-gray-400 px-8 py-4 text-lg font-bold text-gray-600 hover:bg-gray-50">
            この日は配信なしで保存
        </button>
    </div>
</div>

{{-- 候補ポップアップ（設計書11.2）。中身は共通の部品で描く --}}
@include('admin.archives.partials.candidate-dialog', ['saveLabel' => '保存する'])
@include('admin.archives.partials.official-candidate-dialog', ['candidates' => $officialCandidatesForJs])
@endsection

@php
    $archiveMemberDataForJs = [
        'allMembers' => $allMembersForJs,
        'sections' => $initialSectionMembersForJs,
        'sectionRows' => $sectionRows->map(fn (array $row, string $key) => ['key' => $key] + collect($row)->except('section')->all())->values(),
        'videoTimesUrl' => route('admin.archives.video-times', ['date' => $date]),
        'markAbsentUrl' => route('admin.archives.mark-absent', ['date' => $date]),
        'removeMemberUrl' => route('admin.archives.remove-member', ['date' => $date]),
        'extractFromVideoUrl' => route('admin.archives.extract-participants-from-video', ['date' => $date]),
        'extractFromVideoStatusUrlTemplate' => route('admin.archives.extract-participants-from-video.status', ['date' => $date, 'token' => '__TOKEN__']),
        'registeredGameNames' => $registeredGameNamesForJs,
        'registerGameUrl' => route('admin.games.store'),
        'candidates' => $candidatesForJs,
        'autofill' => $autofillCandidatesForJs,
        'autofillGames' => (object) $autofillGamesForJs,
        'sectionLabels' => $sectionConfigs,
        'specialTargets' => $specialTargetsForJs,
        'candidateStatusUrlTemplate' => route('admin.archives.candidates.status', ['date' => $date, 'candidate' => '__ID__']),
        'date' => $date,
    ];
@endphp

<script type="application/json" id="archive-member-data">
{!! \Illuminate\Support\Js::encode($archiveMemberDataForJs) !!}
</script>

<script>
document.addEventListener('DOMContentLoaded', function () {
    const archiveMemberData = JSON.parse(document.getElementById('archive-member-data').textContent);
    const allMembers = archiveMemberData.allMembers;
    const escapeHtml = text => String(text ?? '').replace(/[&<>"']/g, c => ({ '&': '&amp;', '<': '&lt;', '>': '&gt;', '"': '&quot;', "'": '&#39;' })[c]);

    // 「削除」「急遽不参加」はその場でDBが変わるので、画面のしるしも合わせる。
    // ほかで変わっていた場合（しるしが違う）はそのままにして、保存のときに止める（設計書11.20）
    function followFingerprint(fingerprint) {
        const input = document.getElementById('loaded-fingerprint-input');
        if (input && fingerprint && input.value === fingerprint.before) {
            input.value = fingerprint.after;
        }
    }

    // ---- 各配信の開始・終了時刻（設計書11.22） ----
    // 見るためだけの表示。画面が開いたあとに別に取りに行くので、取れなくても入力と保存はそのままできる
    const videoTimeLabels = {}; // URL → 表示する文
    const loadingVideoTimes = new Set();
    let videoTimeTimer = null;

    function refreshVideoTimes(delay = 100) {
        const urls = new Set();
        document.querySelectorAll('.member-url-row').forEach(row => {
            const url = row.querySelector('.member-video-url-input').value.trim();
            const isUrl = /^https?:\/\/\S+$/.test(url);
            row.querySelector('.video-time').textContent = isUrl ? (videoTimeLabels[url] ?? '配信の時刻を確認しています…') : '';
            if (isUrl && !(url in videoTimeLabels) && !loadingVideoTimes.has(url)) urls.add(url);
        });
        clearTimeout(videoTimeTimer);
        if (urls.size) videoTimeTimer = setTimeout(() => loadVideoTimes([...urls]), delay);
    }

    async function loadVideoTimes(urls) {
        urls.forEach(url => loadingVideoTimes.add(url));
        let labels = {};
        try {
            const response = await fetch(archiveMemberData.videoTimesUrl, {
                method: 'POST',
                headers: {
                    'X-CSRF-TOKEN': document.querySelector('input[name="_token"]').value,
                    'Accept': 'application/json',
                    'Content-Type': 'application/json',
                },
                body: JSON.stringify({ urls }),
            });
            if (response.ok) labels = (await response.json()).labels;
        } catch (error) {
            // 下で「取得できませんでした」と出す
        }
        urls.forEach(url => {
            videoTimeLabels[url] = labels[url] ?? '時刻を取得できませんでした';
            loadingVideoTimes.delete(url);
        });
        refreshVideoTimes();
    }

    function setupMemberSelector(config) {
        const searchInput = document.getElementById(config.searchId);
        const suggestionsBox = document.getElementById(config.suggestionsId);
        const tagsBox = document.getElementById(config.tagsId);
        const hiddenInputsBox = document.getElementById(config.hiddenInputsId);
        const urlInputsBox = document.getElementById(config.urlInputsId);

        if (!searchInput || !suggestionsBox || !tagsBox || !hiddenInputsBox || !urlInputsBox) {
            return;
        }

        let selectedMembers = {};

        config.initialMembers.forEach(member => {
            selectedMembers[member.id] = member;
        });

        function renderSuggestions(keyword) {
            const q = keyword.trim().toLowerCase();

            if (!q) {
                suggestionsBox.innerHTML = '';
                suggestionsBox.classList.add('hidden');
                return;
            }

            const filteredMembers = allMembers.filter(member => {
                return member.name.toLowerCase().includes(q)
                    && !selectedMembers[member.id];
            });

            suggestionsBox.innerHTML = filteredMembers.length
                ? filteredMembers.map(member => `
                    <button
                        type="button"
                        class="member-suggestion block w-full px-3 py-2 text-left text-sm hover:bg-gray-100"
                        data-id="${member.id}"
                        data-name="${member.name}"
                    >
                        ${member.name}
                    </button>
                `).join('')
                : `<div class="px-3 py-2 text-sm text-gray-500">該当する参加者がいません</div>`;

            suggestionsBox.classList.remove('hidden');
        }

        function renderSelectedMembers() {
            const membersArray = Object.values(selectedMembers);

            tagsBox.innerHTML = membersArray.map(member => member.auto_candidate_id ? `
                <div class="flex items-center justify-between rounded-lg border border-amber-400 bg-amber-50 px-3 py-2 text-sm">
                    <span>
                        ${member.name}
                        <span class="mt-0.5 block text-xs font-bold text-amber-700">自動で入れた候補（未保存）</span>
                    </span>
                    <button type="button" class="remove-auto-member text-red-500" data-id="${member.id}">外す</button>
                </div>
            ` : `
                <div class="flex items-center justify-between rounded-lg border border-gray-300 px-3 py-2 text-sm">
                    <span>
                        ${member.name}
                        ${member.reason ? `<span class="mt-0.5 block text-xs font-normal text-gray-400">根拠: ${member.reason}</span>` : ''}
                    </span>
                    <span class="flex items-center gap-2">
                        <button type="button" class="mark-absent-member text-xs text-orange-600" data-id="${member.id}">
                            急遽不参加
                        </button>
                        <button type="button" class="remove-member text-red-500" data-id="${member.id}">
                            削除
                        </button>
                    </span>
                </div>
            `).join('');

            hiddenInputsBox.innerHTML = membersArray.map(member => `
                <input type="hidden" name="${config.inputName}[${member.id}][selected]" value="1">
            `).join('');

            urlInputsBox.innerHTML = membersArray.map(member => `
                <div class="member-url-row ${member.auto_candidate_id ? 'rounded-lg bg-amber-50 p-2' : ''}" data-id="${member.id}">
                    <label class="mb-1 block text-sm font-medium text-gray-700">
                        ${member.name} の動画URL
                    </label>
                    <input
                        type="text"
                        class="member-video-url-input w-full rounded-lg border px-3 py-2 ${(member.no_stream || member.url_expired || member.members_only) ? 'border-gray-200 bg-gray-100 text-gray-400' : (member.needs_review ? 'border-red-400' : 'border-gray-300')}"
                        name="${config.inputName}[${member.id}][video_url]"
                        value="${member.video_url ?? ''}"
                        ${(member.no_stream || member.url_expired || member.members_only) ? 'disabled' : ''}
                        data-id="${member.id}"
                        placeholder="${member.no_stream ? '配信なし' : (member.url_expired ? 'URL有効期限切れ' : (member.members_only ? 'メンバー限定のためURLなし' : member.name + ' の動画URL'))}"
                    >
                    <p class="video-time mt-1 text-xs text-gray-600"></p>
                    <button type="button"
                            class="extract-from-video mt-1 block text-xs font-medium text-indigo-600 hover:underline ${member.video_url ? '' : 'hidden'}"
                            data-id="${member.id}">
                        この動画から参加者を抽出する
                    </button>
                    <label class="no-stream-label mt-1 flex items-center gap-1 text-xs text-gray-600 ${member.video_url ? 'hidden' : ''}">
                        <input
                            type="checkbox"
                            class="no-stream-checkbox"
                            data-id="${member.id}"
                            ${member.no_stream ? 'checked' : ''}
                        >
                        配信なしで参加（URL未登録ではなく確認済み）
                    </label>
                    <label class="url-expired-label mt-1 flex items-center gap-1 text-xs text-gray-600 ${member.video_url ? 'hidden' : ''}">
                        <input
                            type="checkbox"
                            class="url-expired-checkbox"
                            data-id="${member.id}"
                            ${member.url_expired ? 'checked' : ''}
                        >
                        配信はしたがURL有効期限切れでアーカイブなし（Twitch等）
                    </label>
                    <label class="members-only-label mt-1 flex items-center gap-1 text-xs text-gray-600 ${member.video_url ? 'hidden' : ''}">
                        <input
                            type="checkbox"
                            class="members-only-checkbox"
                            data-id="${member.id}"
                            ${member.members_only ? 'checked' : ''}
                        >
                        配信したがメンバー限定のためURLなし（確認済み）
                    </label>
                    <input type="hidden" name="${config.inputName}[${member.id}][no_stream]" value="${member.no_stream ? '1' : '0'}">
                    <input type="hidden" name="${config.inputName}[${member.id}][url_expired]" value="${member.url_expired ? '1' : '0'}">
                    <input type="hidden" name="${config.inputName}[${member.id}][members_only]" value="${member.members_only ? '1' : '0'}">
                    ${member.auto_candidate_id ? `<span class="mt-1 block truncate text-xs text-amber-700">自動: ${escapeHtml(member.auto_title)}</span>` : ''}
                    ${member.needs_review ? `
                        <span class="mt-1 inline-flex items-center gap-1 rounded-full bg-red-100 px-3 py-1 text-xs font-bold text-red-700">
                            ⚠ URL要確認: ${member.review_reason ?? ''}
                        </span>
                    ` : ''}
                </div>
            `).join('');

            refreshVideoTimes();
        }

        searchInput.addEventListener('input', function () {
            renderSuggestions(this.value);
        });

        suggestionsBox.addEventListener('click', function (e) {
            const button = e.target.closest('.member-suggestion');
            if (!button) return;

            selectedMembers[button.dataset.id] = {
                id: button.dataset.id,
                name: button.dataset.name,
                video_url: '',
            };

            searchInput.value = '';
            suggestionsBox.classList.add('hidden');

            renderSelectedMembers();
        });

        tagsBox.addEventListener('click', function (e) {
            // 自動で入れた候補（設計書11.17）はまだ保存していないので、画面から外すだけ。承認もやめる
            const removeAutoButton = e.target.closest('.remove-auto-member');
            if (removeAutoButton) {
                const member = selectedMembers[removeAutoButton.dataset.id];
                if (!member) return;
                delete selectedMembers[removeAutoButton.dataset.id];
                renderSelectedMembers();
                document.dispatchEvent(new CustomEvent('autofill-removed', { detail: { candidateId: member.auto_candidate_id } }));
                return;
            }

            const removeButton = e.target.closest('.remove-member');

            if (removeButton) {
                const member = selectedMembers[removeButton.dataset.id];
                if (!member) return;

                // まだ保存していない組（設計書11.24）は、画面から外すだけ。DBには何も無い
                if (config.isNew) {
                    delete selectedMembers[removeButton.dataset.id];
                    renderSelectedMembers();
                    return;
                }

                removeButton.disabled = true;

                const csrfToken = document.querySelector('input[name="_token"]').value;

                fetch(config.removeMemberUrl, {
                    method: 'POST',
                    headers: {
                        'X-CSRF-TOKEN': csrfToken,
                        'Accept': 'application/json',
                        'Content-Type': 'application/json',
                    },
                    body: JSON.stringify({
                        section_type: config.sectionType,
                        section_key: config.sectionKey,
                        member_id: removeButton.dataset.id,
                    }),
                })
                    .then(response => {
                        if (!response.ok) throw new Error('failed');
                        return response.json();
                    })
                    .then(result => {
                        followFingerprint(result.fingerprint);
                        delete selectedMembers[removeButton.dataset.id];
                        renderSelectedMembers();
                    })
                    .catch(() => {
                        removeButton.disabled = false;
                        alert('削除に失敗しました。時間を置いて再度お試しください。');
                    });

                return;
            }

            const absentButton = e.target.closest('.mark-absent-member');

            if (!absentButton) return;

            const member = selectedMembers[absentButton.dataset.id];
            if (!member) return;

            if (!confirm(`${member.name}さんを「急遽不参加」として記録します。以後この日この区分の抽出結果からも除外されます。よろしいですか？`)) {
                return;
            }

            absentButton.disabled = true;

            const csrfToken = document.querySelector('input[name="_token"]').value;

            fetch(config.markAbsentUrl, {
                method: 'POST',
                headers: {
                    'X-CSRF-TOKEN': csrfToken,
                    'Accept': 'application/json',
                    'Content-Type': 'application/json',
                },
                body: JSON.stringify({
                    section_type: config.sectionType,
                    section_key: config.sectionKey,
                    member_id: absentButton.dataset.id,
                }),
            })
                .then(response => {
                    if (!response.ok) throw new Error('failed');
                    return response.json();
                })
                .then(result => {
                    followFingerprint(result.fingerprint);
                    delete selectedMembers[absentButton.dataset.id];
                    renderSelectedMembers();
                })
                .catch(() => {
                    absentButton.disabled = false;
                    alert('急遽不参加の記録に失敗しました。時間を置いて再度お試しください。');
                });
        });

        urlInputsBox.addEventListener('change', function (e) {
            const noStreamCheckbox = e.target.closest('.no-stream-checkbox');
            const urlExpiredCheckbox = e.target.closest('.url-expired-checkbox');
            const membersOnlyCheckbox = e.target.closest('.members-only-checkbox');

            if (noStreamCheckbox) {
                const member = selectedMembers[noStreamCheckbox.dataset.id];
                if (!member) return;

                member.no_stream = noStreamCheckbox.checked;

                // 「配信なし」「URL有効期限切れ」「メンバー限定」は同時に成立しない状態のため排他にする。
                if (member.no_stream) {
                    member.video_url = '';
                    member.url_expired = false;
                    member.members_only = false;
                }

                renderSelectedMembers();
                return;
            }

            if (urlExpiredCheckbox) {
                const member = selectedMembers[urlExpiredCheckbox.dataset.id];
                if (!member) return;

                member.url_expired = urlExpiredCheckbox.checked;

                if (member.url_expired) {
                    member.video_url = '';
                    member.no_stream = false;
                    member.members_only = false;
                }

                renderSelectedMembers();
                return;
            }

            if (membersOnlyCheckbox) {
                const member = selectedMembers[membersOnlyCheckbox.dataset.id];
                if (!member) return;

                member.members_only = membersOnlyCheckbox.checked;

                if (member.members_only) {
                    member.video_url = '';
                    member.no_stream = false;
                    member.url_expired = false;
                }

                renderSelectedMembers();
            }
        });

        urlInputsBox.addEventListener('input', function (e) {
            const input = e.target.closest('.member-video-url-input');
            if (!input) return;

            refreshVideoTimes(800); // 打ち終わるのを待ってから調べる

            const row = input.closest('.member-url-row');
            const noStreamLabel = row?.querySelector('.no-stream-label');
            const urlExpiredLabel = row?.querySelector('.url-expired-label');
            const membersOnlyLabel = row?.querySelector('.members-only-label');
            const extractButton = row?.querySelector('.extract-from-video');
            if (!noStreamLabel && !urlExpiredLabel && !membersOnlyLabel && !extractButton) return;

            // URLが入力されたら「配信なしで参加」「URL有効期限切れ」「メンバー限定」チェックボックスは不要なので隠す。
            const hasValue = input.value.trim() !== '';
            noStreamLabel?.classList.toggle('hidden', hasValue);
            urlExpiredLabel?.classList.toggle('hidden', hasValue);
            membersOnlyLabel?.classList.toggle('hidden', hasValue);
            extractButton?.classList.toggle('hidden', !hasValue);

            const member = selectedMembers[input.dataset.id];
            if (member) {
                member.video_url = input.value;
            }
        });

        // 既存の選択はそのまま残し、新しく検出された分だけ追加する。
        // membersの各要素にvideo_urlが含まれていれば（本人動画で裏付け済みの場合）そのまま使う。
        // 既に選択済みのメンバーでも、URL欄が空で新しくURLが検出できた場合だけ補完する
        // （手動入力済みのURLは上書きしない）。
        function addMembers(members) {
            members.forEach(member => {
                const existing = selectedMembers[member.id];

                if (!existing) {
                    selectedMembers[member.id] = { id: String(member.id), name: member.name, video_url: member.video_url || '', reason: member.reason || '' };
                    if (member.auto_candidate_id) {
                        selectedMembers[member.id].auto_candidate_id = member.auto_candidate_id;
                        selectedMembers[member.id].auto_title = member.auto_title || '';
                    }
                } else if (!existing.video_url && member.video_url) {
                    existing.video_url = member.video_url;
                    existing.reason = member.reason || existing.reason;
                }
            });
            renderSelectedMembers();
        }

        urlInputsBox.addEventListener('click', async function (e) {
            const button = e.target.closest('.extract-from-video');
            if (!button) return;

            const member = selectedMembers[button.dataset.id];
            const videoUrl = (member?.video_url || '').trim();
            if (!videoUrl) return;

            button.disabled = true;
            const originalText = button.textContent;
            button.textContent = '抽出を開始しています...';

            const csrfToken = document.querySelector('input[name="_token"]').value;

            try {
                const startResponse = await fetch(config.extractFromVideoUrl, {
                    method: 'POST',
                    headers: {
                        'X-CSRF-TOKEN': csrfToken,
                        'Accept': 'application/json',
                        'Content-Type': 'application/json',
                    },
                    body: JSON.stringify({
                        section_type: config.sectionType,
                        member_id: button.dataset.id,
                        video_url: videoUrl,
                        existing_member_ids: Object.keys(selectedMembers),
                    }),
                });

                const startData = await startResponse.json().catch(() => ({}));

                if (!startResponse.ok) {
                    throw new Error(startData.message || '抽出の開始に失敗しました。時間を置いて再度お試しください。');
                }

                const statusUrl = config.extractFromVideoStatusUrlTemplate.replace('__TOKEN__', startData.token);

                const data = await pollJobStatus(statusUrl, function (elapsedSeconds) {
                    button.textContent = `抽出中...(${elapsedSeconds}秒経過)`;
                });

                if (data.members && data.members.length) {
                    addMembers(data.members);
                } else {
                    const note = (data.unverified_names && data.unverified_names.length)
                        ? `\n（概要欄に名前はありましたが、本人の配信での参加は確認できませんでした: ${data.unverified_names.map(u => u.name).join('、')}）`
                        : '';
                    alert(`この動画からは、参加が確認できる他の参加者が見つかりませんでした。${note}`);
                }
            } catch (error) {
                alert(error.message || '抽出に失敗しました。時間を置いて再度お試しください。');
            } finally {
                button.disabled = false;
                button.textContent = originalText;
            }
        });

        renderSelectedMembers();

        return {
            addMembers,
            memberCount: () => Object.keys(selectedMembers).length,
            clear() { selectedMembers = {}; renderSelectedMembers(); },
        };
    }

    const sectionControllers = {};

    archiveMemberData.sectionRows.forEach(({ key, type, is_new: isNew }) => {
        sectionControllers[key] = setupMemberSelector({
            searchId: `${key}-member-search`,
            suggestionsId: `${key}-member-suggestions`,
            tagsId: `${key}-member-tags`,
            hiddenInputsId: `${key}-member-hidden-inputs`,
            urlInputsId: `${key}-member-url-inputs`,
            inputName: `sections[${key}][members]`,
            initialMembers: archiveMemberData.sections[key] ?? [],
            sectionType: type,
            sectionKey: key,
            isNew,
            markAbsentUrl: archiveMemberData.markAbsentUrl,
            removeMemberUrl: archiveMemberData.removeMemberUrl,
            extractFromVideoUrl: archiveMemberData.extractFromVideoUrl,
            extractFromVideoStatusUrlTemplate: archiveMemberData.extractFromVideoStatusUrlTemplate,
        });
    });

    // 候補ポップアップ（下の別スクリプト）から参加者欄に追加するために公開する
    window.archiveSectionControllers = sectionControllers;

    // ---- 組ごとに分ける（設計書11.24） ----
    const genreInput = key => document.querySelector(`input[name="sections[${key}][genre]"]`);
    const isRowOpen = key => document.getElementById(`${key}-section-row`).style.display !== 'none';

    // その種類の枠のうち、画面に出ている組。候補ポップアップの「入れる枠」でも使う
    window.archiveOpenGroups = type => archiveMemberData.sectionRows
        .filter(row => row.type === type && isRowOpen(row.key))
        .map(row => ({ ...row, game: genreInput(row.key).value.trim(), count: sectionControllers[row.key].memberCount() }));

    function toggleNewGroup(key, open) {
        document.getElementById(`${key}-section-row`).style.display = open ? '' : 'none';
        document.getElementById(`${key}-add-box`).style.display = open ? 'none' : '';
    }

    document.querySelectorAll('.add-group-btn').forEach(button => {
        button.addEventListener('click', () => toggleNewGroup(button.dataset.key, true));
    });

    document.querySelectorAll('.cancel-group-btn').forEach(button => {
        button.addEventListener('click', () => {
            const key = button.dataset.key;
            if (sectionControllers[key].memberCount() && !confirm('この組に入れた参加者を画面から消します。よろしいですか？（まだ保存していません）')) return;
            sectionControllers[key].clear();
            genreInput(key).value = '';
            genreInput(key).dispatchEvent(new Event('blur')); // ゲーム欄の印を消す
            toggleNewGroup(key, false);
            document.dispatchEvent(new CustomEvent('group-cancelled', { detail: { key } }));
        });
    });

    // 保存でエラーになると入れた参加者が画面から消えるので、送る前に確かめる（同じ確認はサーバーでもする）
    function groupProblem() {
        const normalize = s => s.normalize('NFKC').toLowerCase().replace(/\s+/g, '');
        for (const type of new Set(archiveMemberData.sectionRows.filter(row => row.is_new).map(row => row.type))) {
            const seen = new Set();
            for (const group of window.archiveOpenGroups(type)) {
                if (group.number > 1) {
                    if (!group.count && group.is_new && group.game) return `${group.type_label}（${group.number}組目）に参加者がいません。参加者を足すか、「この組をやめる」を押してください。`;
                    if (!group.count) continue; // 新しい組なら何もしない。登録済みの組なら保存で消える
                    if (!group.game) return `${group.type_label}（${group.number}組目）のゲームを入れてください。組はゲーム欄で見分けます。`;
                }
                if (!group.game) continue;
                if (seen.has(normalize(group.game))) return `${group.type_label}の組が、どちらも「${group.game}」になっています。同じゲームなら1つの組にまとめてください。`;
                seen.add(normalize(group.game));
            }
        }
        return null;
    }

    document.getElementById('loaded-fingerprint-input').form.addEventListener('submit', e => {
        if (e.submitter?.hasAttribute('formaction')) return; // 「ゲーム自動入力」は、この画面の内容を保存しない
        const problem = groupProblem();
        if (!problem) return;
        e.preventDefault();
        alert(problem);
    });

    // ゲーム欄は partials/game-picker.blade.php（設計書11.6）

    const computeBtn = document.getElementById('compute-participants-btn');
    const computeMessage = document.getElementById('compute-participants-message');

    // 古い日付ほど抽出に数分かかることがあり、ジョブキュー化して非同期実行している
    // (compute-participants・extract-participants-from-videoの両方で使う)。
    // ここではジョブを開始してから、完了/失敗が確定するまで数秒おきに状態をポーリングする。
    async function pollJobStatus(statusUrl, onProgress) {
        const pollIntervalMs = 3000;
        const maxWaitMs = 10 * 60 * 1000;
        const startedAt = Date.now();

        while (true) {
            const response = await fetch(statusUrl, {
                headers: { 'Accept': 'application/json' },
            });

            if (!response.ok && response.status !== 404) {
                let message = '抽出処理の状態確認に失敗しました。時間を置いて再度お試しください。';

                try {
                    const errorData = await response.json();
                    if (errorData && errorData.message) {
                        message = errorData.message;
                    }
                } catch (parseError) {
                    // JSONで返ってこなかった場合はデフォルトメッセージのまま。
                }

                throw new Error(message);
            }

            const data = await response.json();

            if (data.status === 'done') {
                return data;
            }

            if (data.status === 'failed') {
                throw new Error(data.message || '抽出処理でエラーが発生しました。');
            }

            if (Date.now() - startedAt > maxWaitMs) {
                throw new Error('抽出処理が長時間終わりません。処理自体はサーバー側で継続しているため、少し時間を置いてから画面を再読み込みして確認してください。');
            }

            onProgress(Math.floor((Date.now() - startedAt) / 1000));
            await new Promise(resolve => setTimeout(resolve, pollIntervalMs));
        }
    }

    if (computeBtn) {
        computeBtn.addEventListener('click', async function () {
            const csrfToken = document.querySelector('input[name="_token"]').value;

            computeBtn.disabled = true;
            computeBtn.textContent = '抽出を開始しています...';
            computeMessage.classList.add('hidden');

            try {
                const startResponse = await fetch(computeBtn.dataset.url, {
                    method: 'POST',
                    headers: {
                        'X-CSRF-TOKEN': csrfToken,
                        'Accept': 'application/json',
                    },
                });

                if (!startResponse.ok) {
                    let message = '抽出の開始に失敗しました。時間を置いて再度お試しください。';

                    try {
                        const errorData = await startResponse.json();
                        if (errorData && errorData.message) {
                            message = errorData.message;
                        }
                    } catch (parseError) {
                        // JSONで返ってこなかった場合はデフォルトメッセージのまま。
                    }

                    throw new Error(message);
                }

                const { token } = await startResponse.json();
                const statusUrl = computeBtn.dataset.statusUrlTemplate.replace('__TOKEN__', token);

                const data = await pollJobStatus(statusUrl, function (elapsedSeconds) {
                    computeBtn.textContent = `抽出中...(${elapsedSeconds}秒経過)`;
                });

                let addedCount = 0;

                Object.entries(data.sections || {}).forEach(([type, section]) => {
                    const controller = sectionControllers[type];

                    if (controller && section.members && section.members.length) {
                        controller.addMembers(section.members);
                        addedCount += section.members.length;
                    }

                    if (section.genre) {
                        const genreInput = document.querySelector(`input[name="sections[${type}][genre]"]`);

                        // 既に手動で選ばれているものは上書きしない。入れたあと、ゲーム欄の確認（未登録の印など）を走らせる（設計書11.6）
                        if (genreInput && !genreInput.value.trim()) {
                            genreInput.value = section.genre;
                            genreInput.dispatchEvent(new Event('blur'));
                        }
                    }
                });

                let officialFilled = false;
                const officialTitleInput = document.getElementById('official-edited-title-input');
                const officialUrlInput = document.getElementById('official-edited-url-input');

                // 既に手動で入力済みの場合は上書きしない。
                if (data.official && officialTitleInput && officialUrlInput
                    && !officialTitleInput.value && !officialUrlInput.value) {
                    officialTitleInput.value = data.official.title || '';
                    officialUrlInput.value = data.official.url || '';
                    officialFilled = true;
                }

                if (addedCount > 0 || officialFilled) {
                    computeMessage.textContent = '参加者・ゲーム内容・公式編集動画の候補を反映しました（保存する前に内容を確認してください）。';
                    computeMessage.className = 'mb-6 rounded-xl border px-4 py-3 text-sm font-bold border-blue-200 bg-blue-50 text-blue-800';
                } else {
                    computeMessage.classList.add('hidden');
                    alert('この日は「アルジャン」タグ付きの配信が見つかりませんでした。\n（対象メンバーの登録漏れ、または実際にこの日は配信が無かった可能性があります）');
                }
            } catch (error) {
                computeMessage.textContent = error.message || '抽出に失敗しました。時間を置いて再度お試しください。';
                computeMessage.className = 'mb-6 rounded-xl border px-4 py-3 text-sm font-bold border-red-200 bg-red-50 text-red-700';
            } finally {
                computeBtn.disabled = false;
                computeBtn.textContent = 'ゲーム内容と参加メンバーを抽出する';
            }
        });
    }

    const markNoStreamBtn = document.getElementById('mark-no-stream-btn');

    if (markNoStreamBtn) {
        markNoStreamBtn.addEventListener('click', function () {
            const hasContent = this.dataset.hasContent === '1';

            if (hasContent && !confirm('この日は既に参加者・URLなどの内容が保存されています。配信なしとして扱ってよろしいですか？（保存済みのデータ自体は削除されません）')) {
                return;
            }

            const csrfToken = document.querySelector('input[name="_token"]').value;
            const form = document.createElement('form');
            form.method = 'POST';
            form.action = this.dataset.url;
            form.style.display = 'none';
            form.innerHTML = `
                <input type="hidden" name="_token" value="${csrfToken}">
                <input type="hidden" name="no_stream" value="1">
                <input type="hidden" name="month" value="${this.dataset.month}">
            `;
            document.body.appendChild(form);
            form.submit();
        });
    }

    document.querySelectorAll('.mark-status-btn').forEach(function (button) {
        button.addEventListener('click', function () {
            const csrfToken = document.querySelector('input[name="_token"]').value;
            const form = document.createElement('form');
            form.method = 'POST';
            form.action = this.dataset.url;
            form.style.display = 'none';
            form.innerHTML = `
                <input type="hidden" name="_token" value="${csrfToken}">
                <input type="hidden" name="status" value="${this.dataset.status}">
            `;
            document.body.appendChild(form);
            form.submit();
        });
    });
});
</script>

<script>
// 候補ポップアップ（設計書11.2）。ポップアップ本体は partials/candidate-dialog.blade.php
document.addEventListener('DOMContentLoaded', function () {
    const data = JSON.parse(document.getElementById('archive-member-data').textContent);
    const candidates = data.candidates || {};
    const approvedInputs = document.getElementById('approved-candidates-inputs');
    let openGroup = null;

    const isQueued = id => !!approvedInputs.querySelector(`input[value="${id}"]`);

    // 枠のボタンの件数を直す。却下は数えず、全部却下ならボタンを消す（設計書11.2）
    function refreshButton(group) {
        const button = document.querySelector(`.candidate-open-btn[data-group="${group}"]`);
        if (!button) return;
        const active = (candidates[group] || []).filter(c => c.status !== 'rejected');
        const pending = active.filter(c => c.status === 'pending').length;
        button.style.display = active.length ? '' : 'none'; // class の block に負けないよう style で消す
        const sep = group === 'other' ? '' : '\n';
        button.textContent = `${button.dataset.prefix} ${active.length}件` + (pending ? `${sep}（未判定 ${pending}）` : '');
        button.style.whiteSpace = 'pre-line';
    }

    function approve(candidateId) {
        if (isQueued(candidateId)) return;
        const input = document.createElement('input');
        input.type = 'hidden'; input.name = 'approved_candidates[]'; input.value = candidateId;
        approvedInputs.append(input);
    }

    // ---- 特別回に入れる分（設計書11.2） ----
    const specialTargets = Object.fromEntries((data.specialTargets || []).map(t => [t.key, t]));
    const specialEntries = {}; // 入れる先 → { メンバーID: { id, name, video_url, candidateId } }
    const putTargets = {};     // 候補ID → 入れた先の Set（本人を外したとき、ほかの枠にも入れていれば承認を残す）

    function renderSpecialEntries() {
        const groups = Object.entries(specialEntries).filter(([, members]) => Object.keys(members).length);
        document.getElementById('special-entries-box').style.display = groups.length ? '' : 'none';
        document.getElementById('special-entries-list').replaceChildren(...groups.map(([key, members]) => {
            const group = document.createElement('div');
            const heading = document.createElement('div');
            heading.className = 'mb-2 text-sm font-bold text-indigo-700';
            heading.textContent = specialTargets[key].label;
            group.append(heading, ...Object.values(members).map(member => {
                const row = document.createElement('div');
                row.className = 'mb-1 flex items-center gap-3 rounded-lg border border-gray-300 px-3 py-2 text-sm';
                const name = document.createElement('span');
                name.className = 'font-medium text-gray-800'; name.textContent = member.name;
                const url = document.createElement('span');
                url.className = 'min-w-0 flex-1 truncate text-xs text-gray-500'; url.textContent = member.video_url || 'URLなし';
                const input = document.createElement('input');
                input.type = 'hidden'; input.name = `special_entries[${key}][${member.id}]`; input.value = member.video_url;
                const remove = document.createElement('button');
                remove.type = 'button'; remove.className = 'flex-shrink-0 text-red-500'; remove.textContent = '外す';
                remove.addEventListener('click', () => {
                    delete members[member.id];
                    if (member.candidateId) {
                        putTargets[member.candidateId]?.delete(key);
                        if (!putTargets[member.candidateId]?.size) approvedInputs.querySelector(`input[value="${member.candidateId}"]`)?.remove();
                    }
                    renderSpecialEntries();
                });
                row.append(name, url, input, remove);
                return row;
            }));
            return group;
        }));
    }

    // 登録済みの人は、URLが空のときに候補のURLを入れるだけ。ほかは変えないので並べない
    function putSpecial(key, candidate, members) {
        const target = specialTargets[key];
        const entries = specialEntries[key] ??= {};
        let added = 0;
        let selfUnchanged = false;
        members.forEach(member => {
            const isSelf = member.id === String(candidate.member.id);
            const registered = member.id in target.members;
            if (registered && !(member.video_url && target.members[member.id])) {
                if (isSelf) selfUnchanged = true;
                return;
            }
            const entry = entries[member.id] ??= { id: member.id, name: member.name, video_url: '' };
            if (!entry.video_url && member.video_url) { entry.video_url = member.video_url; entry.candidateId = candidate.id; }
            added++;
        });
        renderSpecialEntries();
        const parts = [];
        if (selfUnchanged) parts.push('本人は登録済みのため変更なし');
        if (added) parts.push(`${added}人を「特別回に入れる分」に入れた`);
        return { message: `${target.label} — ${parts.join('。')}（「保存する」で承認）` };
    }

    // 「入れる枠」の名前。組が分かれている枠は「2次会（マリオカート）」のように、今のゲーム欄の名前を付ける（設計書11.24）
    const sectionTargets = () => Object.fromEntries(Object.keys(data.sectionLabels).flatMap(type => {
        const groups = window.archiveOpenGroups(type);
        return groups.map(g => [g.key, groups.length > 1 ? `${g.type_label}（${g.game || `${g.number}組目`}）` : g.type_label]);
    }));

    const popup = window.createCandidateDialog({
        statusUrlTemplate: data.candidateStatusUrlTemplate,
        sectionLabels: data.sectionLabels,
        // 組を足したりゲームを変えたりすると変わるので、開くたびに作る
        get targetLabels() {
            return { ...sectionTargets(), ...Object.fromEntries((data.specialTargets || []).map(t => [t.key, t.label])) };
        },
        mustChooseTarget: type => type in data.sectionLabels && window.archiveOpenGroups(type).length > 1,
        saveLabel: '保存する',
        isQueued,
        put(candidate, members, targetType) {
            if (!targetType) return { message: '「入れる枠」で、どの組に入れるかを選んでください' };
            const isSpecial = targetType in specialTargets;
            const controller = window.archiveSectionControllers?.[targetType];
            if (!isSpecial && !controller) return null;
            (putTargets[candidate.id] ??= new Set()).add(targetType);
            approve(candidate.id);
            if (isSpecial) return putSpecial(targetType, candidate, members);
            controller.addMembers(members);
            return `${sectionTargets()[targetType]}の参加者欄`;
        },
        onChange: () => refreshButton(openGroup),
    });
    if (!popup) return;

    // ---- 開いた時点でフォームに入れておく確かな候補（設計書11.17） ----
    // ポップアップの「フォームに入れる」と同じく、参加者欄に入れて「保存する」で承認にする。本人とURLだけ入れる
    const autofilled = new Set();
    const banner = document.getElementById('autofill-banner');
    function refreshBanner() {
        banner.style.display = autofilled.size ? '' : 'none';
        banner.textContent = `自動で入れた候補 ${autofilled.size}件（黄色の行）。確認して、違うものは「外す」を押してから「保存する」を押してください。保存するまで登録されません。`;
    }
    Object.entries(data.autofill || {}).forEach(([type, items]) => {
        const controller = window.archiveSectionControllers?.[type];
        if (!controller) return;
        items.forEach(item => {
            (putTargets[item.candidate_id] ??= new Set()).add(type);
            approve(item.candidate_id);
            autofilled.add(item.candidate_id);
            controller.addMembers([{ id: item.id, name: item.name, video_url: item.video_url, auto_candidate_id: item.candidate_id, auto_title: item.title }]);
        });
    });

    // ---- 入れた候補のタイトルから推定したゲーム（設計書11.18） ----
    // 空の欄にだけ入れ、人が欄を変えたら印を消す。印が付いたまま、その枠の自動の行が全部外されたら、欄も空に戻す
    const autofilledGames = {};
    Object.entries(data.autofillGames || {}).forEach(([type, name]) => {
        const input = document.querySelector(`input[name="sections[${type}][genre]"]`);
        if (!input || input.value.trim()) return;
        const marks = ['border-amber-400', 'bg-amber-50'];
        const note = document.createElement('p');
        note.className = 'mt-1 text-xs font-bold text-amber-700';
        note.textContent = 'タイトルから推定（未保存）';
        input.value = name;
        input.dispatchEvent(new Event('blur')); // ゲーム欄の確認（未登録の印など）を走らせる（設計書11.6）
        input.classList.add(...marks);
        input.closest('.game-picker').after(note);
        const unmark = () => {
            input.classList.remove(...marks);
            note.remove();
            delete autofilledGames[type];
        };
        input.addEventListener('input', unmark);
        input.addEventListener('change', unmark);
        autofilledGames[type] = () => { input.value = ''; unmark(); };
    });

    // 足すのをやめた組にだけ入れていた候補は、承認もやめる（設計書11.24）
    document.addEventListener('group-cancelled', e => {
        Object.entries(putTargets).forEach(([id, targets]) => {
            if (targets.delete(e.detail.key) && !targets.size) approvedInputs.querySelector(`input[value="${id}"]`)?.remove();
        });
    });

    document.addEventListener('autofill-removed', e => {
        const id = e.detail.candidateId;
        autofilled.delete(id);
        Object.entries(data.autofill || {}).forEach(([type, items]) => {
            if (!items.some(item => autofilled.has(item.candidate_id))) autofilledGames[type]?.();
        });
        approvedInputs.querySelector(`input[value="${id}"]`)?.remove();
        refreshBanner();
    });
    refreshBanner();

    document.querySelectorAll('.candidate-open-btn').forEach(button => {
        button.addEventListener('click', () => {
            openGroup = button.dataset.group;
            popup.open(button.dataset.label, candidates[openGroup] || [], data.date);
        });
    });
});
</script>

