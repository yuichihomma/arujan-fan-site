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
    </form>

    <div class="mb-10 overflow-hidden rounded-2xl border border-gray-300">
        <div class="bg-gray-50 p-5 text-lg font-bold text-gray-800">参加者を足す</div>

        <form action="{{ route('admin.archives.special-series.entries', $series) }}" method="POST" class="space-y-4 p-5">
            @csrf
            <p class="text-xs text-gray-500">
                配信日が空なら、YouTubeの動画の配信開始日時から決めます（朝9:00より前に始まった配信は前の日）。
                ツイキャスなどYouTube以外のURLや、URLが無いときは、配信日を入れてください。
                URLを直すときは、同じ人・同じ配信日でもう一度登録すると上書きされます。
            </p>

            <div class="hidden grid-cols-[14rem_1fr_11rem_2rem] gap-3 text-xs font-medium text-gray-700 lg:grid">
                <span>メンバー</span><span>動画URL</span><span>配信日（空なら自動）</span><span></span>
            </div>

            <div id="series-entry-rows" class="space-y-3">
                @php $oldEntries = old('entries', [['member_id' => '', 'video_url' => '', 'date' => '']]); @endphp
                @foreach($oldEntries as $i => $entry)
                    <div class="series-entry-row grid gap-3 lg:grid-cols-[14rem_1fr_11rem_2rem]">
                        <select name="entries[{{ $i }}][member_id]" class="rounded-lg border border-gray-300 px-3 py-2 text-sm">
                            <option value="">メンバーを選ぶ</option>
                            @foreach($members as $member)
                                <option value="{{ $member->id }}" @selected((string) ($entry['member_id'] ?? '') === (string) $member->id)>{{ $member->name }}</option>
                            @endforeach
                        </select>
                        <input type="text" name="entries[{{ $i }}][video_url]" value="{{ $entry['video_url'] ?? '' }}"
                               class="rounded-lg border border-gray-300 px-3 py-2 text-sm" placeholder="https://www.youtube.com/watch?v=...">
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
        @php $date = $section->onedayarchive?->event_date; @endphp
        <div class="mb-4 overflow-hidden rounded-2xl border border-gray-300">
            <div class="flex items-center justify-between bg-gray-50 px-5 py-3">
                <div class="font-bold text-gray-800">
                    {{ \Carbon\Carbon::parse($date)->format('Y年n月j日') }}
                    <span class="ml-1 text-sm font-normal text-gray-500">({{ $section->members->count() }}人)</span>
                </div>
                <a href="{{ route('admin.archives.edit', ['date' => \Carbon\Carbon::parse($date)->format('Y-m-d')]) }}"
                   class="text-xs text-gray-500 underline hover:text-gray-700">この日のカレンダー編集画面を開く</a>
            </div>
            <div class="divide-y divide-gray-200">
                @foreach($section->members as $member)
                    <div class="flex items-center gap-4 px-5 py-3 text-sm">
                        <div class="w-40 flex-shrink-0 font-medium text-gray-800">{{ $member->name }}</div>
                        <div class="min-w-0 flex-1 truncate">
                            @if($member->pivot->video_url)
                                <a href="{{ $member->pivot->video_url }}" target="_blank" rel="noopener" class="text-indigo-600 hover:underline">{{ $member->pivot->video_url }}</a>
                            @else
                                <span class="text-gray-400">URLなし</span>
                            @endif
                        </div>
                        <form action="{{ route('admin.archives.special-series.remove-member', ['series' => $series, 'section' => $section]) }}" method="POST"
                              onsubmit="return confirm('{{ $member->name }} をこの日から外しますか？')">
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
        rows.appendChild(row);
    });

    rows.addEventListener('click', function (event) {
        if (!event.target.classList.contains('remove-entry-row')) return;
        const all = rows.querySelectorAll('.series-entry-row');
        const row = event.target.closest('.series-entry-row');
        if (all.length === 1) {
            row.querySelectorAll('select, input').forEach(field => { field.value = ''; });
        } else {
            row.remove();
        }
    });
});
</script>
@endsection
