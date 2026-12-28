@extends('layouts.admin')

@section('content')
<div class="w-full max-w-6xl rounded-2xl border border-gray-200 bg-white p-8 shadow-sm">
    <div class="mb-8 flex items-center justify-between">
        <h1 class="text-3xl font-bold text-gray-800">{{ $series->name }}</h1>

        <a href="{{ route('admin.archives.special-series.index') }}"
           class="rounded-xl border border-gray-300 px-5 py-3 text-sm font-medium hover:bg-gray-50">
            まとめの一覧へ
        </a>
    </div>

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

    {{-- まとめの名前・ゲーム。変えると全部の日の特別回（大会名・ゲーム）に反映する --}}
    <form action="{{ route('admin.archives.special-series.update', $series) }}" method="POST"
          class="mb-10 grid gap-5 rounded-2xl border border-gray-300 p-5 lg:grid-cols-[1fr_1fr_auto] lg:items-end">
        @csrf
        <div>
            <label class="mb-2 block text-sm font-medium text-gray-700">名前（大会名として出ます）</label>
            <input type="text" name="name" value="{{ old('name', $series->name) }}" required
                   class="w-full rounded-lg border border-gray-300 px-4 py-3">
        </div>
        <div>
            <label class="mb-2 block text-sm font-medium text-gray-700">ゲームジャンル</label>
            @include('admin.archives.partials.game-picker', [
                'id' => 'series-game-genre',
                'name' => 'game_genre',
                'value' => old('game_genre', $series->game_genre),
                'current' => $series->game_genre,
                'inputClass' => 'w-full rounded-lg border border-gray-300 px-4 py-3',
            ])
        </div>
        <button type="submit" class="rounded-xl bg-green-500 px-6 py-3 text-sm font-bold text-white hover:bg-green-600">
            保存（全部の日に反映）
        </button>
        @if($sections->contains(fn ($section) => $section->programName() !== null))
            <p class="text-xs text-gray-500 lg:col-span-3">企画名のある区切りには、名前だけ反映します。ゲームは企画ごとに直してください。</p>
        @endif
    </form>

    @php
        $markLabels = ['no_stream' => '配信なし', 'url_expired' => 'URL有効期限切れ', 'members_only' => 'メンバー限定'];
        // エラーで戻ったときの入力は、送ったほうのフォームにだけ戻す（企画の欄は下の一覧と同じ名前のため）
        $oldSectionId = old('section_id');
        $oldForEntries = fn (string $key) => $oldSectionId === null ? old($key, '') : '';
    @endphp
    <div class="mb-10 rounded-2xl border border-gray-300">
        <div class="rounded-t-2xl bg-gray-50 p-5 text-lg font-bold text-gray-800">参加者を足す</div>

        <form action="{{ route('admin.archives.special-series.entries', $series) }}" method="POST" class="space-y-4 p-5">
            @csrf

            {{-- 企画ごとの区切り（設計書11.23） --}}
            <div class="grid gap-5 rounded-xl border border-gray-200 p-4 lg:grid-cols-2">
                <div>
                    <label for="program-name" class="mb-2 block text-sm font-medium text-gray-700">企画名（無ければ空）</label>
                    <input type="text" id="program-name" name="program_name" value="{{ $oldForEntries('program_name') }}" maxlength="255"
                           list="program-names" autocomplete="off" placeholder="例: 麻雀役満選手権"
                           class="w-full rounded-lg border border-gray-300 px-4 py-2">
                    <datalist id="program-names">
                        @foreach($sections->map->programName()->filter()->unique() as $programName)
                            <option value="{{ $programName }}"></option>
                        @endforeach
                    </datalist>
                </div>
                <div>
                    <label for="program-game" class="mb-2 block text-sm font-medium text-gray-700">企画のゲーム</label>
                    @include('admin.archives.partials.game-picker', [
                        'id' => 'program-game',
                        'name' => 'program_game',
                        'value' => $oldForEntries('program_game'),
                        'current' => '',
                    ])
                </div>
                <p class="text-xs text-gray-500 lg:col-span-2">
                    24時間リレーのように、同じ日に企画がいくつもあるときに使います。企画名を入れると、下の全員をその企画の1つの区切りに、同じ日で登録します。
                    配信日は1行に入れれば足ります。空なら、登録済みの企画はその日、新しい企画は一番早い動画の配信日になります。
                    登録済みの企画に足すときは、企画のゲームは変わりません（下の一覧で直せます）。
                </p>
            </div>

            <p class="text-xs text-gray-500">
                配信日が空なら、YouTubeの動画の配信開始日時から決めます（朝9:00より前に始まった配信は前の日）。
                ツイキャスなどYouTube以外のURLや、URLが無いときは、配信日を入れてください。
                URLや印を直すときは、同じ人・同じ配信日（・同じ企画名）でもう一度登録すると上書きされます。
                印を選んだ人のURLは空になります。
            </p>

            <div class="hidden grid-cols-[14rem_1fr_10rem_11rem_2rem] gap-3 text-xs font-medium text-gray-700 lg:grid">
                <span>メンバー</span><span>動画URL</span><span>印</span><span>配信日（空なら自動）</span><span></span>
            </div>

            <div id="series-entry-rows" class="space-y-3">
                @php $oldEntries = old('entries', [['member_id' => '', 'video_url' => '', 'mark' => '', 'date' => '']]); @endphp
                @foreach($oldEntries as $i => $entry)
                    <div class="series-entry-row grid gap-3 lg:grid-cols-[14rem_1fr_10rem_11rem_2rem]">
                        <select name="entries[{{ $i }}][member_id]" class="rounded-lg border border-gray-300 px-3 py-2 text-sm">
                            <option value="">メンバーを選ぶ</option>
                            @foreach($members as $member)
                                <option value="{{ $member->id }}" @selected((string) ($entry['member_id'] ?? '') === (string) $member->id)>{{ $member->name }}</option>
                            @endforeach
                        </select>
                        <input type="text" name="entries[{{ $i }}][video_url]" value="{{ $entry['video_url'] ?? '' }}"
                               class="entry-url rounded-lg border border-gray-300 px-3 py-2 text-sm disabled:bg-gray-100" placeholder="https://www.youtube.com/watch?v=...">
                        <select name="entries[{{ $i }}][mark]" class="entry-mark rounded-lg border border-gray-300 px-3 py-2 text-sm" title="動画が無い理由">
                            <option value="">なし</option>
                            @foreach($markLabels as $mark => $markLabel)
                                <option value="{{ $mark }}" @selected(($entry['mark'] ?? '') === $mark)>{{ $markLabel }}</option>
                            @endforeach
                        </select>
                        <input type="date" name="entries[{{ $i }}][date]" value="{{ $entry['date'] ?? '' }}"
                               class="rounded-lg border border-gray-300 px-3 py-2 text-sm">
                        <button type="button" class="remove-entry-row text-lg text-gray-400 hover:text-red-500" title="この行を消す">×</button>
                    </div>
                @endforeach
            </div>

            <div class="flex items-center justify-between">
                <button type="button" id="add-entry-row" class="rounded-lg border border-gray-300 px-4 py-2 text-xs font-bold text-gray-700 hover:bg-gray-50">
                    ＋ 行を足す
                </button>
                <button type="submit" class="rounded-xl bg-green-500 px-6 py-3 text-sm font-bold text-white hover:bg-green-600">
                    登録する
                </button>
            </div>
        </form>
    </div>

    <h2 class="mb-4 text-xl font-bold text-gray-800">配信日ごとの参加者</h2>

    @forelse($sections as $section)
        @php
            $date = $section->onedayarchive?->event_date;
            $programName = $section->programName();
            $isOldSection = (string) $oldSectionId === (string) $section->id;
        @endphp
        <div id="series-section-{{ $section->id }}" class="mb-4 rounded-2xl border border-gray-300">
            <div class="flex items-center justify-between rounded-t-2xl bg-gray-50 px-5 py-3">
                <div class="font-bold text-gray-800">
                    {{ \Carbon\Carbon::parse($date)->format('Y年n月j日') }}
                    @if($programName !== null)
                        <span class="ml-2">{{ $programName }}</span>
                        <span class="ml-1 text-sm font-normal text-gray-500">{{ $section->game_genre ?: 'ゲーム未設定' }}</span>
                    @endif
                    <span class="ml-1 text-sm font-normal text-gray-500">({{ $section->members->count() }}人)</span>
                </div>
                <a href="{{ route('admin.archives.edit', ['date' => \Carbon\Carbon::parse($date)->format('Y-m-d')]) }}"
                   class="text-xs text-gray-500 underline hover:text-gray-700">この日のカレンダー編集画面を開く</a>
            </div>
            <details class="border-b border-gray-200 px-5 py-2" @if($isOldSection) open @endif>
                <summary class="cursor-pointer text-xs text-gray-500 hover:text-gray-700">{{ $programName !== null ? '企画名・ゲームを直す' : '企画名を付ける' }}</summary>
                <form action="{{ route('admin.archives.special-series.sections.update', ['series' => $series, 'section' => $section]) }}" method="POST"
                      class="grid gap-3 py-3 lg:grid-cols-[1fr_1fr_auto] lg:items-start">
                    @csrf
                    <input type="hidden" name="section_id" value="{{ $section->id }}">
                    <input type="text" name="program_name" value="{{ $isOldSection ? old('program_name') : $programName }}" maxlength="255"
                           autocomplete="off" placeholder="企画名（空なら企画名なし）" aria-label="企画名"
                           class="w-full rounded-lg border border-gray-300 px-3 py-2 text-sm">
                    @include('admin.archives.partials.game-picker', [
                        'id' => "section-game-{$section->id}",
                        'name' => 'program_game',
                        'value' => $isOldSection ? old('program_game') : $section->game_genre,
                        'current' => $section->game_genre,
                        'inputClass' => 'w-full rounded-lg border border-gray-300 px-3 py-2 text-sm',
                    ])
                    <button type="submit" class="rounded-lg bg-green-500 px-5 py-2 text-sm font-bold text-white hover:bg-green-600">直す</button>
                </form>
            </details>
            <div class="divide-y divide-gray-200">
                @foreach($section->members as $member)
                    <div class="flex items-center gap-4 px-5 py-3 text-sm">
                        <div class="w-40 flex-shrink-0 font-medium text-gray-800">{{ $member->name }}</div>
                        <div class="min-w-0 flex-1 truncate">
                            @if($member->pivot->video_url)
                                <a href="{{ $member->pivot->video_url }}" target="_blank" rel="noopener" class="text-indigo-600 hover:underline">{{ $member->pivot->video_url }}</a>
                            @else
                                @php $mark = collect($markLabels)->first(fn ($label, $key) => $member->pivot->{$key}); @endphp
                                <span class="text-gray-400">{{ $mark ?? 'URLなし' }}</span>
                            @endif
                        </div>
                        <form action="{{ route('admin.archives.special-series.remove-member', ['series' => $series, 'section' => $section]) }}" method="POST"
                              onsubmit="return confirm('{{ $member->name }} を{{ $programName !== null ? 'この企画' : 'この日' }}から外しますか？')">
                            @csrf
                            <input type="hidden" name="member_id" value="{{ $member->id }}">
                            <button type="submit" class="text-xs font-medium text-red-500 hover:underline">外す</button>
                        </form>
                    </div>
                @endforeach
            </div>
        </div>
    @empty
        <p class="text-gray-500">まだ参加者がいません。</p>
    @endforelse
</div>

<script>
document.addEventListener('DOMContentLoaded', function () {
    const rows = document.getElementById('series-entry-rows');
    let next = rows.querySelectorAll('.series-entry-row').length;

    document.getElementById('add-entry-row').addEventListener('click', function () {
        const row = rows.querySelector('.series-entry-row').cloneNode(true);
        row.querySelectorAll('select, input').forEach(function (field) {
            field.name = field.name.replace(/entries\[\d+\]/, 'entries[' + next + ']');
            field.value = '';
        });
        next++;
        syncUrl(row);
        rows.appendChild(row);
    });

    // 印を選んだ人のURLは空にする（設計書11.23）
    function syncUrl(row) {
        const url = row.querySelector('.entry-url');
        url.disabled = row.querySelector('.entry-mark').value !== '';
        if (url.disabled) url.value = '';
    }
    rows.addEventListener('change', function (event) {
        if (event.target.classList.contains('entry-mark')) syncUrl(event.target.closest('.series-entry-row'));
    });
    rows.querySelectorAll('.series-entry-row').forEach(syncUrl);

    rows.addEventListener('click', function (event) {
        if (!event.target.classList.contains('remove-entry-row')) return;
        const all = rows.querySelectorAll('.series-entry-row');
        const row = event.target.closest('.series-entry-row');
        if (all.length === 1) {
            row.querySelectorAll('select, input').forEach(field => { field.value = ''; });
            syncUrl(row);
        } else {
            row.remove();
        }
    });
});
</script>
@endsection
