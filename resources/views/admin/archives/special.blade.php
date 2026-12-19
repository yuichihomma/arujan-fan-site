@extends('layouts.admin')

@section('content')
<div class="w-full max-w-6xl rounded-2xl border border-gray-200 bg-white p-8 shadow-sm">
    <div class="mb-8 flex items-center justify-between">
        <h1 class="text-4xl font-bold text-gray-800">特別回の管理</h1>

        <a href="{{ route('admin.archives.index') }}"
           class="rounded-xl border border-gray-300 px-5 py-3 text-sm font-medium hover:bg-gray-50">
            カレンダーへ戻る
        </a>
    </div>

    <p class="mb-6 text-sm text-gray-500">
        特別回はアルジャン企画に限らず、他コミュニティとの対抗戦などイレギュラーな内容のため、時間帯による自動判定の対象外にしています。ここで手動で動画URLを設定してください。
    </p>
    <p class="-mt-4 mb-6 text-sm text-gray-500">
        メンバーがそれぞれ別の日に配信したもの（例: フェスの振り返り雑談）は
        <a href="{{ route('admin.archives.special-series.index') }}" class="font-bold text-indigo-600 underline">日付をまたぐ特別回</a>
        で登録してください。
    </p>

    @if(session('success'))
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

    <div class="mb-10 overflow-hidden rounded-2xl border border-gray-300">
        <div class="bg-gray-50 p-5 text-lg font-bold text-gray-800">新しい特別回を登録</div>

        <form action="{{ route('admin.archives.special.store') }}" method="POST" class="space-y-5 p-5">
            @csrf

            <div class="grid gap-5 lg:grid-cols-2">
                <div>
                    <label class="mb-2 block text-sm font-medium text-gray-700">日付</label>
                    <input
                        type="date"
                        id="new-special-event-date"
                        name="event_date"
                        value="{{ old('event_date') }}"
                        class="w-full rounded-lg border border-gray-300 px-4 py-3"
                        required
                    >
                    <p class="mt-1 text-xs text-gray-500">
                        通常アーカイブとして既に参加者が登録されている日付は選べません。
                    </p>
                    {{-- その日の候補（設計書11.5）。日付を選ぶと件数を取りに行き、1件以上あれば出す --}}
                    <button type="button" id="new-special-candidates-btn" style="display: none"
                            class="special-candidate-btn mt-3 whitespace-pre-line text-left rounded-lg border border-indigo-400 bg-indigo-50 px-3 py-2 text-xs font-bold text-indigo-700 hover:bg-indigo-100"
                            data-form="new" data-save-label="特別回を登録"></button>
                    <div id="new-special-approved-candidates"></div>
                </div>

                <div>
                    <label class="mb-2 block text-sm font-medium text-gray-700">ゲームジャンル</label>
                    {{-- 検索して選ぶ・無ければその場で登録（設計書11.6） --}}
                    @include('admin.archives.partials.game-picker', [
                        'id' => 'new-special-game-genre',
                        'name' => 'game_genre',
                        'value' => old('game_genre', ''),
                        'current' => '',
                        'inputClass' => 'w-full rounded-lg border border-gray-300 px-4 py-3',
                    ])
                </div>

                <div>
                    <label class="mb-2 block text-sm font-medium text-gray-700">大会名</label>
                    <input
                        type="text"
                        name="tournament_name"
                        value="{{ old('tournament_name') }}"
                        class="w-full rounded-lg border border-gray-300 px-4 py-3"
                        placeholder="例: アルジャン大運動会"
                    >
                </div>
            </div>

            <div>
                <label class="mb-2 block text-sm font-medium text-gray-700">参加メンバー</label>

                <div class="relative">
                    <input
                        type="text"
                        id="new-special-member-search"
                        class="w-full rounded-lg border border-gray-300 px-3 py-2"
                        placeholder="参加者名で検索"
                        autocomplete="off"
                    >

                    <div
                        id="new-special-member-suggestions"
                        class="absolute z-10 mt-1 hidden w-full rounded-lg border border-gray-200 bg-white shadow"
                    ></div>
                </div>

                <div id="new-special-member-tags" class="mt-3 space-y-2"></div>
                <div id="new-special-member-hidden-inputs"></div>
            </div>

            <div>
                <label class="mb-2 block text-sm font-medium text-gray-700">参加メンバーの動画URL</label>
                <div id="new-special-member-url-inputs" class="space-y-3"></div>
            </div>

            <div class="text-right">
                <button
                    type="submit"
                    class="rounded-xl bg-green-500 px-6 py-3 text-sm font-bold text-white hover:bg-green-600">
                    特別回を登録
                </button>
            </div>
        </form>
    </div>

    @forelse($sections as $section)
        @php
            $needsReviewCount = $section->members->filter(fn ($m) => (bool) ($m->pivot->needs_review ?? false))->count();
            $missingUrlCount = $section->members->filter(fn ($m) => empty($m->pivot->video_url) && !$m->pivot->no_stream && !$m->pivot->url_expired && !$m->pivot->members_only)->count();
        @endphp

        <div id="special-section-{{ $section->id }}" class="mb-6 overflow-hidden rounded-2xl border border-gray-300 scroll-mt-6">
            <details class="group">
                <summary class="flex cursor-pointer list-none items-center justify-between bg-gray-50 p-5 [&::-webkit-details-marker]:hidden">
                    <div class="flex items-center gap-3">
                        <svg class="h-5 w-5 flex-shrink-0 text-gray-400 transition-transform group-open:rotate-90" fill="none" viewBox="0 0 24 24" stroke="currentColor" stroke-width="2">
                            <path stroke-linecap="round" stroke-linejoin="round" d="M9 5l7 7-7 7" />
                        </svg>

                        <div>
                            <div class="text-lg font-bold text-gray-800">
                                {{ \Carbon\Carbon::parse($section->onedayarchive?->event_date)->format('Y年n月j日') }}
                                の特別回
                                <span class="ml-1 text-sm font-normal text-gray-500">({{ $section->members->count() }}人)</span>
                            </div>
                            <a href="{{ route('admin.archives.edit', ['date' => $section->onedayarchive?->event_date]) }}"
                               onclick="event.stopPropagation()"
                               class="text-xs text-gray-500 underline hover:text-gray-700">
                                この日のカレンダー編集画面を開く
                            </a>
                            @if($needsReviewCount > 0)
                                <span class="ml-2 inline-flex items-center gap-1 rounded-full bg-red-100 px-3 py-1 text-xs font-bold text-red-700">
                                    ⚠ URL要確認 {{ $needsReviewCount }}件
                                </span>
                            @endif
                        </div>
                    </div>

                    <div onclick="event.stopPropagation()" class="flex items-start gap-3">
                        <div>
                            <label class="mb-1 block text-xs font-medium text-gray-700">ゲームジャンル</label>
                            @include('admin.archives.partials.game-picker', [
                                'id' => "special-genre-input-{$section->id}",
                                'name' => 'game_genre',
                                'value' => old('game_genre', $section->game_genre),
                                'current' => $section->game_genre,
                                'form' => "special-update-form-{$section->id}",
                                'inputClass' => 'w-64 rounded-lg border border-gray-300 px-3 py-2 text-sm',
                            ])
                        </div>

                        <div>
                            <label class="mb-1 block text-xs font-medium text-gray-700">大会名</label>
                            <input
                                type="text"
                                id="special-tournament-input-{{ $section->id }}"
                                name="tournament_name"
                                form="special-update-form-{{ $section->id }}"
                                value="{{ old('tournament_name', $section->tournament_name) }}"
                                class="rounded-lg border border-gray-300 px-3 py-2 text-sm"
                                placeholder="例: アルジャン大運動会"
                            >
                        </div>
                    </div>
                </summary>

                <form id="special-update-form-{{ $section->id }}" action="{{ route('admin.archives.special.update', ['section' => $section->id]) }}" method="POST">
                    @csrf
                    {{-- 候補からURL欄に入れた分の承認の印（設計書11.5） --}}
                    <div id="special-update-approved-{{ $section->id }}"></div>

                    @if($missingUrlCount > 0)
                        <div class="flex items-center justify-between gap-3 border-t border-gray-200 bg-indigo-50 px-5 py-3">
                            <span class="text-xs text-indigo-700">URL未入力のメンバーが{{ $missingUrlCount }}人います。本人のチャンネルをその日付で検索してURLを探せます。</span>
                            <button
                                type="button"
                                class="fill-missing-urls-btn flex-shrink-0 rounded-lg border border-indigo-400 bg-white px-3 py-2 text-xs font-bold text-indigo-700 hover:bg-indigo-50"
                                data-url="{{ route('admin.archives.special.fill-missing-urls', ['section' => $section->id]) }}">
                                未入力メンバーの動画をチャンネルから探す
                            </button>
                        </div>
                    @endif

                    <div class="divide-y divide-gray-200 border-t border-gray-200">
                        @foreach($section->members as $member)
                            @php
                                $needsReview = (bool) ($member->pivot->needs_review ?? false);
                                // 「配信なし」「URL有効期限切れ」「メンバー限定」の印（設計書11.13）
                                $mark = $member->pivot->no_stream ? 'no_stream' : ($member->pivot->url_expired ? 'url_expired' : ($member->pivot->members_only ? 'members_only' : ''));
                            @endphp

                            <div class="grid grid-cols-[160px_1fr] items-start gap-4 p-5">
                                <div class="pt-2">
                                    <div class="font-medium text-gray-800">{{ $member->name }}</div>
                                    <button type="button"
                                            class="remove-special-member-btn mt-1 text-xs font-medium text-red-500 hover:underline"
                                            data-url="{{ route('admin.archives.special.remove-member', ['section' => $section->id]) }}"
                                            data-member-id="{{ $member->id }}"
                                            data-member-name="{{ $member->name }}">
                                        削除
                                    </button>
                                </div>

                                <div>
                                    <input
                                        type="text"
                                        id="special-video-url-{{ $section->id }}-{{ $member->id }}"
                                        name="members[{{ $member->id }}][video_url]"
                                        value="{{ old("members.{$member->id}.video_url", $member->pivot->video_url) }}"
                                        class="w-full rounded-lg border {{ $mark ? 'border-gray-200 bg-gray-100 text-gray-400' : ($needsReview ? 'border-red-400' : 'border-gray-300') }} px-3 py-2"
                                        placeholder="{{ $mark ? $specialMarkLabels[$mark]['placeholder'] : $member->name . ' の動画URL' }}"
                                        data-default-placeholder="{{ $member->name }} の動画URL"
                                        @disabled($mark)
                                    >

                                    <div class="special-marks mt-1 flex flex-col gap-0.5" data-url-input="special-video-url-{{ $section->id }}-{{ $member->id }}">
                                        @foreach($specialMarkLabels as $key => $label)
                                            <label class="flex items-center gap-1 text-xs text-gray-600">
                                                <input type="checkbox" class="special-mark" name="members[{{ $member->id }}][{{ $key }}]" value="1"
                                                       data-mark="{{ $key }}" data-placeholder="{{ $label['placeholder'] }}" @checked($mark === $key)>
                                                {{ $label['text'] }}
                                            </label>
                                        @endforeach
                                    </div>

                                    <button type="button"
                                            id="special-extract-btn-{{ $section->id }}-{{ $member->id }}"
                                            class="extract-special-btn mt-1 block text-xs font-medium text-indigo-600 hover:underline {{ $member->pivot->video_url ? '' : 'hidden' }}"
                                            data-url="{{ route('admin.archives.special.extract-participants-from-video', ['section' => $section->id]) }}"
                                            data-video-url-id="special-video-url-{{ $section->id }}-{{ $member->id }}"
                                            data-genre-input="special-genre-input-{{ $section->id }}"
                                            data-member-id="{{ $member->id }}">
                                        この動画から参加者を抽出する
                                    </button>

                                    @if($needsReview)
                                        <span class="mt-1 inline-flex items-center gap-1 rounded-full bg-red-100 px-3 py-1 text-xs font-bold text-red-700">
                                            ⚠ URL要確認: {{ $member->pivot->review_reason }}
                                        </span>
                                    @endif
                                </div>
                            </div>
                        @endforeach
                    </div>

                    <div class="flex items-center justify-between bg-gray-50 p-4">
                        <button
                            type="button"
                            class="delete-special-btn rounded-xl border border-red-300 px-6 py-3 text-sm font-bold text-red-600 hover:bg-red-50"
                            data-url="{{ route('admin.archives.special.destroy', ['section' => $section->id]) }}">
                            この特別回を削除
                        </button>

                        <button
                            type="submit"
                            class="rounded-xl bg-green-500 px-6 py-3 text-sm font-bold text-white hover:bg-green-600">
                            この特別回を保存
                        </button>
                    </div>
                </form>

                {{-- 代表日に全員分を入れた特別回を、配信日ごとに振り分けてまとめに移す（設計書11.11） --}}
                <div class="border-t border-gray-200 bg-white p-5">
                    <form action="{{ route('admin.archives.special.attach-series', ['section' => $section->id]) }}" method="POST"
                          class="flex flex-wrap items-end gap-3"
                          onsubmit="return confirm('参加者ごとに動画の配信日を調べて、配信日ごとの区切りに移します。よろしいですか？')">
                        @csrf
                        <div>
                            <label class="mb-1 block text-xs font-medium text-gray-700">日付をまたぐ特別回（まとめ）に移す</label>
                            <select name="series_id" class="rounded-lg border border-gray-300 px-3 py-2 text-sm">
                                <option value="">新しいまとめを作る →</option>
                                @foreach($seriesList as $series)
                                    <option value="{{ $series->id }}">{{ $series->name }}</option>
                                @endforeach
                            </select>
                        </div>
                        <input type="text" name="new_series_name" value="{{ $section->tournament_name }}"
                               class="w-72 rounded-lg border border-gray-300 px-3 py-2 text-sm"
                               placeholder="新しいまとめの名前">
                        <button type="submit" class="rounded-lg border border-indigo-400 bg-indigo-50 px-4 py-2 text-xs font-bold text-indigo-700 hover:bg-indigo-100">
                            まとめに移す
                        </button>
                        <p class="w-full text-xs text-gray-500">メンバーがそれぞれ別の日に配信したもの（例: 振り返り雑談）を、実際の配信日ごとに分けます。配信日が分からない人はこの日に残ります。</p>
                    </form>
                </div>

                <div class="border-t border-gray-200 bg-gray-50 p-5">
                    <form action="{{ route('admin.archives.special.store') }}" method="POST" class="space-y-3">
                        @csrf
                        <input type="hidden" id="add-member-event-date-{{ $section->id }}" name="event_date" value="{{ $section->onedayarchive?->event_date }}">
                        <input type="hidden" id="add-member-genre-{{ $section->id }}" name="game_genre" value="{{ $section->game_genre }}">
                        <input type="hidden" name="tournament_name" value="{{ $section->tournament_name }}">

                        <label class="block text-xs font-medium text-gray-700">参加者を追加</label>

                        @php
                            $sectionDate = $section->onedayarchive?->event_date ? \Carbon\Carbon::parse($section->onedayarchive->event_date)->format('Y-m-d') : null;
                            $sectionCandidateCount = $sectionDate ? ($candidateCounts[$sectionDate] ?? null) : null;
                        @endphp
                        @if($sectionCandidateCount)
                            {{-- その日の候補（設計書11.5）。却下は数えない --}}
                            <button type="button" class="special-candidate-btn whitespace-pre-line text-left rounded-lg border border-indigo-400 bg-indigo-50 px-3 py-2 text-xs font-bold text-indigo-700 hover:bg-indigo-100"
                                    data-form="{{ $section->id }}" data-date="{{ $sectionDate }}" data-save-label="追加する">この日の候補 {{ $sectionCandidateCount['active'] }}件@if($sectionCandidateCount['pending'])（未判定 {{ $sectionCandidateCount['pending'] }}）@endif</button>
                        @endif
                        <div id="add-member-approved-{{ $section->id }}"></div>

                        <div class="relative">
                            <input
                                type="text"
                                id="add-member-search-{{ $section->id }}"
                                class="w-full rounded-lg border border-gray-300 px-3 py-2 text-sm"
                                placeholder="参加者名で検索"
                                autocomplete="off"
                            >

                            <div
                                id="add-member-suggestions-{{ $section->id }}"
                                class="absolute z-10 mt-1 hidden w-full rounded-lg border border-gray-200 bg-white shadow"
                            ></div>
                        </div>

                        <div id="add-member-tags-{{ $section->id }}" class="space-y-2"></div>
                        <div id="add-member-hidden-{{ $section->id }}"></div>
                        <div id="add-member-url-inputs-{{ $section->id }}" class="space-y-3"></div>

                        <div class="text-right">
                            <button
                                type="submit"
                                class="rounded-lg bg-indigo-500 px-4 py-2 text-xs font-bold text-white hover:bg-indigo-600">
                                追加する
                            </button>
                        </div>
                    </form>
                </div>
            </details>
        </div>
    @empty
        <p class="text-gray-500">参加者が登録されている特別回はまだありません。</p>
    @endforelse
</div>

{{-- 候補ポップアップ（設計書11.5）。日別編集画面と共通の部品 --}}
@include('admin.archives.partials.candidate-dialog', ['saveLabel' => '特別回を登録'])

<script type="application/json" id="special-candidate-data">
{!! \Illuminate\Support\Js::encode([
    'listUrl' => route('admin.archives.special.candidates'),
    'statusUrlTemplate' => route('admin.archives.candidates.status', ['date' => '__DATE__', 'candidate' => '__ID__']),
    'sectionLabels' => ['pre' => '0次会', 'primary' => '1次会', 'secondary' => '2次会', 'third' => '3次会', 'fourth' => '4次会', 'special' => '特別回'],
]) !!}
</script>

<script type="application/json" id="all-members-data">
{!! \Illuminate\Support\Js::encode($allMembersForJs) !!}
</script>

<script type="application/json" id="special-game-data">
{!! \Illuminate\Support\Js::encode([
    'registeredGameNames' => $registeredGameNamesForJs,
    'registerGameUrl' => route('admin.games.store'),
    'extractForNewRegistrationUrl' => route('admin.archives.special.extract-participants-from-video-new'),
]) !!}
</script>

<script type="application/json" id="special-sections-data">
{!! \Illuminate\Support\Js::encode($sections->map(fn ($section) => [
    'id' => $section->id,
    'memberIds' => $section->members->pluck('id')->values(),
])->values()) !!}
</script>

<script>
document.addEventListener('DOMContentLoaded', function () {
    if (location.hash) {
        const target = document.querySelector(location.hash);
        const details = target?.querySelector('details');
        if (details) {
            details.open = true;
            target.scrollIntoView({ block: 'start' });
        }
    }

    const allMembers = JSON.parse(document.getElementById('all-members-data').textContent);
    const specialGameData = JSON.parse(document.getElementById('special-game-data').textContent);
    // ゲーム欄は partials/game-picker.blade.php（設計書11.6）

    document.querySelectorAll('input[id^="special-video-url-"]').forEach(function (input) {
        const suffix = input.id.replace('special-video-url-', '');
        const button = document.getElementById(`special-extract-btn-${suffix}`);
        if (!button) return;

        input.addEventListener('input', function () {
            button.classList.toggle('hidden', input.value.trim() === '');
        });
    });


    // 「配信なし」「URL有効期限切れ」「メンバー限定のためURLなし」（設計書11.13。日別編集画面と同じ文言・動き）
    const SPECIAL_MARK_LABELS = @json($specialMarkLabels);

    document.addEventListener('change', function (e) {
        const box = e.target.closest('.special-mark');
        if (!box) return;
        const marks = box.closest('.special-marks');
        if (box.checked) {
            marks.querySelectorAll('.special-mark').forEach(other => { if (other !== box) other.checked = false; });
        }
        const input = document.getElementById(marks.dataset.urlInput);
        if (!input) return;
        const marked = box.checked;
        if (marked) input.value = '';
        input.disabled = marked;
        input.placeholder = marked ? box.dataset.placeholder : input.dataset.defaultPlaceholder;
        input.classList.toggle('bg-gray-100', marked);
        input.classList.toggle('text-gray-400', marked);
        input.classList.toggle('border-gray-200', marked);
        input.classList.toggle('border-gray-300', !marked);
        input.classList.remove('border-red-400');
        input.parentElement.querySelectorAll('.extract-special-btn, .extract-new-special-btn')
            .forEach(button => button.classList.toggle('hidden', marked || input.value.trim() === ''));
    });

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

        function renderSuggestions(keyword) {
            const q = keyword.trim().toLowerCase();

            if (!q) {
                suggestionsBox.innerHTML = '';
                suggestionsBox.classList.add('hidden');
                return;
            }

            const excludeIds = config.excludeMemberIds || [];

            const filteredMembers = allMembers.filter(member => {
                return member.name.toLowerCase().includes(q)
                    && !selectedMembers[member.id]
                    && !excludeIds.includes(String(member.id));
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

            tagsBox.innerHTML = membersArray.map(member => `
                <div class="flex items-center justify-between rounded-lg border border-gray-300 px-3 py-2 text-sm">
                    <span>${member.name}</span>
                    <button type="button" class="remove-member text-red-500" data-id="${member.id}">
                        削除
                    </button>
                </div>
            `).join('');

            hiddenInputsBox.innerHTML = membersArray.map(member => `
                <input type="hidden" name="${config.inputName}[${member.id}][selected]" value="1">
            `).join('');

            urlInputsBox.innerHTML = membersArray.map(member => `
                <div>
                    <label class="mb-1 block text-sm font-medium text-gray-700">
                        ${member.name} の動画URL
                    </label>
                    <input
                        type="text"
                        id="${config.urlInputsId}-${member.id}"
                        name="${config.inputName}[${member.id}][video_url]"
                        value="${member.mark ? '' : (member.video_url ?? '')}"
                        class="w-full rounded-lg border px-3 py-2 ${member.mark ? 'border-gray-200 bg-gray-100 text-gray-400' : 'border-gray-300'}"
                        placeholder="${member.mark ? SPECIAL_MARK_LABELS[member.mark].placeholder : member.name + ' の動画URL'}"
                        data-default-placeholder="${member.name} の動画URL"
                        data-id="${member.id}"
                        ${member.mark ? 'disabled' : ''}
                    >
                    <div class="special-marks mt-1 flex flex-col gap-0.5" data-url-input="${config.urlInputsId}-${member.id}">
                        ${Object.entries(SPECIAL_MARK_LABELS).map(([key, label]) => `
                            <label class="flex items-center gap-1 text-xs text-gray-600">
                                <input type="checkbox" class="special-mark" name="${config.inputName}[${member.id}][${key}]" value="1"
                                       data-mark="${key}" data-placeholder="${label.placeholder}" data-id="${member.id}" ${member.mark === key ? 'checked' : ''}>
                                ${label.text}
                            </label>
                        `).join('')}
                    </div>
                    ${config.extractFromVideoUrl ? `
                        <button type="button"
                                class="extract-new-special-btn mt-1 block text-xs font-medium text-indigo-600 hover:underline ${member.video_url ? '' : 'hidden'}"
                                data-id="${member.id}">
                            この動画から参加者を抽出する
                        </button>
                    ` : ''}
                </div>
            `).join('');
        }

        // 検出された確認済みメンバーだけを追加する（要確認候補はアラートで知らせるのみ、
        // 通常アーカイブ編集画面のextractFromVideoと同じ「保存前の候補提示」の考え方）。
        // 既存の選択は上書きしない。
        // 候補ポップアップの「フォームに入れる」（設計書11.5）。既に選んでいる人は、URLが空のときだけ候補のURLを入れる。
        // 登録済みの特別回の参加者（excludeMemberIds）は入れない（本人のURLは fillRegisteredUrl() が上の一覧に入れる）。
        function addCandidateMembers(members) {
            const excludeIds = config.excludeMemberIds || [];
            members.forEach(member => {
                if (excludeIds.includes(String(member.id))) return;
                const selected = selectedMembers[member.id];
                if (!selected) {
                    selectedMembers[member.id] = { id: String(member.id), name: member.name, video_url: member.video_url || '' };
                } else if (!selected.video_url && member.video_url) {
                    selected.video_url = member.video_url;
                }
            });
            renderSelectedMembers();
        }

        function addExtractedMembers(members) {
            members.forEach(member => {
                if (!selectedMembers[member.id]) {
                    selectedMembers[member.id] = { id: String(member.id), name: member.name, video_url: member.video_url || '' };
                }
            });
            renderSelectedMembers();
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
            const button = e.target.closest('.remove-member');
            if (!button) return;

            delete selectedMembers[button.dataset.id];
            renderSelectedMembers();
        });

        // 印（設計書11.13）を選んだら状態にも残す。画面の見た目は下の共通の処理で変える
        urlInputsBox.addEventListener('change', function (e) {
            const box = e.target.closest('.special-mark');
            if (!box) return;
            const member = selectedMembers[box.dataset.id];
            if (!member) return;
            member.mark = box.checked ? box.dataset.mark : '';
            if (member.mark) member.video_url = '';
        });

        // メンバーの追加・削除でrenderSelectedMembers()が再描画されても、既に入力済みの
        // 他メンバーのURLが消えないよう、入力のたびにselectedMembers側の状態へ同期する。
        urlInputsBox.addEventListener('input', function (e) {
            const input = e.target.closest('input[type="text"]');
            if (!input) return;

            const member = selectedMembers[input.dataset.id];
            if (member) {
                member.video_url = input.value;
            }

            const button = urlInputsBox.querySelector(`.extract-new-special-btn[data-id="${input.dataset.id}"]`);
            button?.classList.toggle('hidden', input.value.trim() === '');
        });

        if (config.extractFromVideoUrl) {
            urlInputsBox.addEventListener('click', function (e) {
                const button = e.target.closest('.extract-new-special-btn');
                if (!button) return;

                const member = selectedMembers[button.dataset.id];
                const videoUrl = (member?.video_url || '').trim();
                if (!videoUrl) return;

                const dateInput = document.getElementById(config.dateInputId);
                const eventDate = dateInput ? dateInput.value : '';
                if (!eventDate) {
                    alert('先に日付を入力してください。');
                    return;
                }

                const genreInput = document.getElementById(config.genreInputId);

                button.disabled = true;
                const originalText = button.textContent;
                button.textContent = '抽出中...';

                const csrfToken = document.querySelector('input[name="_token"]').value;

                fetch(config.extractFromVideoUrl, {
                    method: 'POST',
                    headers: {
                        'X-CSRF-TOKEN': csrfToken,
                        'Accept': 'application/json',
                        'Content-Type': 'application/json',
                    },
                    body: JSON.stringify({
                        event_date: eventDate,
                        member_id: button.dataset.id,
                        video_url: videoUrl,
                        game_genre: genreInput ? genreInput.value.trim() : '',
                        // URLが既に確定しているメンバーだけ除外する。「要確認」でURL未確定のまま
                        // 選択済みのメンバーは、この動画から再照合してURLが見つかれば補完したいため
                        // 除外対象に含めない（addMembers側で、URL未設定の既存メンバーだけ上書きする）。
                        // 既にこのセクションに登録済みのメンバー（config.excludeMemberIds）も、
                        // 二重候補として出さないよう常に除外する。
                        existing_member_ids: Array.from(new Set([
                            ...(config.excludeMemberIds || []),
                            ...Object.values(selectedMembers)
                                .filter(member => member.video_url)
                                .map(member => member.id),
                        ])),
                    }),
                })
                    .then(async function (response) {
                        const data = await response.json().catch(() => ({}));

                        if (!response.ok) {
                            throw new Error(data.message || '抽出に失敗しました。時間を置いて再度お試しください。');
                        }

                        return data;
                    })
                    .then(function (data) {
                        if (data.members && data.members.length) {
                            addExtractedMembers(data.members);
                        } else {
                            const note = (data.unverified_names && data.unverified_names.length)
                                ? `\n（概要欄に名前はありましたが、本人の配信での参加は確認できませんでした: ${data.unverified_names.map(u => u.name).join('、')}）`
                                : '';
                            alert(`この動画からは、参加が確認できる他の参加者が見つかりませんでした。${note}`);
                        }
                    })
                    .catch(function (error) {
                        alert(error.message || '抽出に失敗しました。時間を置いて再度お試しください。');
                    })
                    .finally(function () {
                        button.disabled = false;
                        button.textContent = originalText;
                    });
            });
        }

        renderSelectedMembers();

        return { addCandidateMembers };
    }

    const memberSelectors = {};
    memberSelectors.new = setupMemberSelector({
        searchId: 'new-special-member-search',
        suggestionsId: 'new-special-member-suggestions',
        tagsId: 'new-special-member-tags',
        hiddenInputsId: 'new-special-member-hidden-inputs',
        urlInputsId: 'new-special-member-url-inputs',
        inputName: 'members',
        extractFromVideoUrl: specialGameData.extractForNewRegistrationUrl,
        dateInputId: 'new-special-event-date',
        genreInputId: 'new-special-game-genre',
    });

    const specialSectionsData = JSON.parse(document.getElementById('special-sections-data').textContent);

    specialSectionsData.forEach(function (section) {
        memberSelectors[section.id] = setupMemberSelector({
            searchId: `add-member-search-${section.id}`,
            suggestionsId: `add-member-suggestions-${section.id}`,
            tagsId: `add-member-tags-${section.id}`,
            hiddenInputsId: `add-member-hidden-${section.id}`,
            urlInputsId: `add-member-url-inputs-${section.id}`,
            inputName: 'members',
            excludeMemberIds: section.memberIds.map(String),
            extractFromVideoUrl: specialGameData.extractForNewRegistrationUrl,
            dateInputId: `add-member-event-date-${section.id}`,
            genreInputId: `add-member-genre-${section.id}`,
        });
    });

    // ---- 候補ポップアップ（設計書11.5） ----
    // 新規登録は日付を選んだとき、登録済みの特別回は「この日の候補」を押したときに、その日の候補（全部の枠）を取りに行く。
    const candidateData = JSON.parse(document.getElementById('special-candidate-data').textContent);
    const candidateLists = {}; // 日付 → 候補の配列（判定を変えると中身も変わる）
    let openButton = null;

    async function loadCandidates(date) {
        if (!candidateLists[date]) {
            const res = await fetch(`${candidateData.listUrl}?date=${encodeURIComponent(date)}`, { headers: { 'Accept': 'application/json' } });
            if (!res.ok) throw new Error('候補を読み込めませんでした');
            candidateLists[date] = (await res.json()).candidates;
        }
        return candidateLists[date];
    }

    const approvedBox = button => document.getElementById(
        button.dataset.form === 'new' ? 'new-special-approved-candidates' : `add-member-approved-${button.dataset.form}`);

    // ボタンの件数を直す。却下は数えず、残りが無ければボタンを消す
    function refreshCandidateButton(button) {
        const active = (candidateLists[button.dataset.date] || []).filter(c => c.status !== 'rejected');
        const pending = active.filter(c => c.status === 'pending').length;
        button.style.display = active.length ? '' : 'none';
        button.textContent = `この日の候補 ${active.length}件` + (pending ? `（未判定 ${pending}）` : '');
    }

    function addApproved(box, id) {
        if (box.querySelector(`input[value="${id}"]`)) return;
        const input = document.createElement('input');
        input.type = 'hidden'; input.name = 'approved_candidates[]'; input.value = id;
        box.append(input);
    }

    // 候補の本人が登録済みのとき、上の一覧のURL欄が空（印も無い）なら候補のURLを入れる（設計書11.5）。
    // 戻り値はポップアップに出す文。本人が登録済みでなければ null
    function fillRegisteredUrl(sectionId, candidate, members) {
        const input = document.getElementById(`special-video-url-${sectionId}-${candidate.member.id}`);
        if (!input) return null;

        const current = input.value.trim();
        const marked = input.disabled;
        if (!marked && current === '') {
            input.value = candidate.video_url;
            input.dispatchEvent(new Event('input', { bubbles: true }));
        }

        // 未登録の参加者を足せるのは「追加する」だけなので、そのときは「この特別回を保存」では承認にしない
        const hasNew = members.some(m => !document.getElementById(`special-video-url-${sectionId}-${m.id}`));
        if (marked || (current !== '' && current !== candidate.video_url)) {
            return '本人は登録済みのため変更なし（「追加する」で承認）';
        }
        if (!hasNew) addApproved(document.getElementById(`special-update-approved-${sectionId}`), candidate.id);
        const done = current === '' ? '上の一覧のURL欄に入れた' : '同じURLが登録済みのため変更なし';
        return hasNew
            ? `${done}。未登録の参加者は「参加者を追加」に入れた（「追加する」で承認）`
            : `${done}（「この特別回を保存」か「追加する」で承認）`;
    }
    const queuedMessages = {}; // `${フォーム}-${候補ID}` → ポップアップに出す文

    const candidatePopup = window.createCandidateDialog({
        statusUrlTemplate: candidateData.statusUrlTemplate,
        sectionLabels: candidateData.sectionLabels,
        groupBySection: true,
        saveLabel: '特別回を登録',
        isQueued: id => !!openButton && !!approvedBox(openButton).querySelector(`input[value="${id}"]`)
            && (queuedMessages[`${openButton.dataset.form}-${id}`] || true),
        put(candidate, members) {
            const selector = memberSelectors[openButton.dataset.form];
            if (!selector) return null;
            selector.addCandidateMembers(members);
            addApproved(approvedBox(openButton), candidate.id);
            const message = openButton.dataset.form === 'new' ? null : fillRegisteredUrl(openButton.dataset.form, candidate, members);
            if (!message) return '参加メンバー';
            queuedMessages[`${openButton.dataset.form}-${candidate.id}`] = message;
            return { message };
        },
        onChange: () => openButton && refreshCandidateButton(openButton),
    });

    document.querySelectorAll('.special-candidate-btn').forEach(button => {
        button.addEventListener('click', async () => {
            try {
                const list = await loadCandidates(button.dataset.date);
                openButton = button;
                candidatePopup.open(button.dataset.date, list, button.dataset.date, button.dataset.saveLabel);
            } catch (e) {
                alert(e.message);
            }
        });
    });

    // 新規登録: 日付を選んだら、その日の候補の件数を出す。日付を変えたら、入れた候補の承認の印は消す
    const newDateInput = document.getElementById('new-special-event-date');
    const newCandidateButton = document.getElementById('new-special-candidates-btn');
    async function onNewDateChange() {
        document.getElementById('new-special-approved-candidates').replaceChildren();
        newCandidateButton.style.display = 'none';
        const date = newDateInput.value;
        newCandidateButton.dataset.date = date;
        if (!date) return;
        try {
            await loadCandidates(date);
            if (newCandidateButton.dataset.date === date) refreshCandidateButton(newCandidateButton);
        } catch (e) {
            // 候補が読めなくても、手で登録はできる
        }
    }
    if (newDateInput && newCandidateButton) {
        newDateInput.addEventListener('change', onNewDateChange);
        if (newDateInput.value) onNewDateChange();
    }

    document.querySelectorAll('.remove-special-member-btn').forEach(function (button) {
        button.addEventListener('click', function () {
            if (!confirm(`${button.dataset.memberName}さんをこの特別回から削除します。よろしいですか？`)) {
                return;
            }

            const csrfToken = document.querySelector('input[name="_token"]').value;
            button.disabled = true;

            fetch(button.dataset.url, {
                method: 'POST',
                headers: {
                    'X-CSRF-TOKEN': csrfToken,
                    'Accept': 'application/json',
                    'Content-Type': 'application/json',
                },
                body: JSON.stringify({ member_id: button.dataset.memberId }),
            })
                .then(response => {
                    if (!response.ok) throw new Error('failed');
                    location.reload();
                })
                .catch(() => {
                    button.disabled = false;
                    alert('削除に失敗しました。時間を置いて再度お試しください。');
                });
        });
    });

    document.querySelectorAll('.delete-special-btn').forEach(function (button) {
        button.addEventListener('click', function () {
            if (!confirm('この特別回を削除します。よろしいですか？（保存済みの参加者・URLも削除されます）')) {
                return;
            }

            const csrfToken = document.querySelector('input[name="_token"]').value;
            const form = document.createElement('form');
            form.method = 'POST';
            form.action = this.dataset.url;
            form.style.display = 'none';
            form.innerHTML = `<input type="hidden" name="_token" value="${csrfToken}">`;
            document.body.appendChild(form);
            form.submit();
        });
    });

    document.querySelectorAll('.extract-special-btn').forEach(function (button) {
        button.addEventListener('click', function () {
            const videoUrlInput = document.getElementById(button.dataset.videoUrlId);
            const genreInput = document.getElementById(button.dataset.genreInput);
            const videoUrl = videoUrlInput ? videoUrlInput.value.trim() : '';
            if (!videoUrl) return;

            button.disabled = true;
            const originalText = button.textContent;
            button.textContent = '抽出中...';

            const csrfToken = document.querySelector('input[name="_token"]').value;

            fetch(button.dataset.url, {
                method: 'POST',
                headers: {
                    'X-CSRF-TOKEN': csrfToken,
                    'Accept': 'application/json',
                    'Content-Type': 'application/json',
                },
                body: JSON.stringify({
                    member_id: button.dataset.memberId,
                    video_url: videoUrl,
                    game_genre: genreInput ? genreInput.value.trim() : '',
                }),
            })
                .then(async function (response) {
                    const data = await response.json().catch(() => ({}));

                    if (!response.ok) {
                        throw new Error(data.message || '抽出に失敗しました。時間を置いて再度お試しください。');
                    }

                    return data;
                })
                .then(function (data) {
                    if (data.added > 0 || data.needs_review > 0) {
                        alert(`確認済み${data.added}人、要確認${data.needs_review}人を追加しました。画面を再読み込みします。`);
                        location.reload();
                    } else {
                        alert('この動画からは新しい参加者候補が見つかりませんでした。');
                    }
                })
                .catch(function (error) {
                    alert(error.message || '抽出に失敗しました。時間を置いて再度お試しください。');
                })
                .finally(function () {
                    button.disabled = false;
                    button.textContent = originalText;
                });
        });
    });

    document.querySelectorAll('.fill-missing-urls-btn').forEach(function (button) {
        button.addEventListener('click', function () {
            button.disabled = true;
            const originalText = button.textContent;
            button.textContent = '検索中...';

            const csrfToken = document.querySelector('input[name="_token"]').value;

            fetch(button.dataset.url, {
                method: 'POST',
                headers: {
                    'X-CSRF-TOKEN': csrfToken,
                    'Accept': 'application/json',
                    'Content-Type': 'application/json',
                },
            })
                .then(async function (response) {
                    const data = await response.json().catch(() => ({}));

                    if (!response.ok) {
                        throw new Error(data.message || '検索に失敗しました。時間を置いて再度お試しください。');
                    }

                    return data;
                })
                .then(function (data) {
                    if (data.filled > 0) {
                        alert(`${data.filled}人のURLが見つかりました。画面を再読み込みします。`);
                        location.reload();
                    } else {
                        alert(`URLが見つかるメンバーはいませんでした（本人の配信がその日0件、または複数件で特定できないメンバーが${data.still_missing}人）。`);
                    }
                })
                .catch(function (error) {
                    alert(error.message || '検索に失敗しました。時間を置いて再度お試しください。');
                })
                .finally(function () {
                    button.disabled = false;
                    button.textContent = originalText;
                });
        });
    });
});
</script>
@endsection
