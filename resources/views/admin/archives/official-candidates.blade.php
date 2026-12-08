@extends('layouts.admin')

{{-- 公式編集動画の候補の一覧（設計書11.9）。公式編集動画の欄が空の日だけを出す。 --}}
@section('content')
    <div class="w-full max-w-6xl rounded-2xl border border-gray-200 bg-white p-8 shadow-sm">
        <h1 class="mb-2 text-3xl font-bold text-gray-800">公式編集動画の候補</h1>
        <p class="mb-6 text-sm text-gray-600">
            公式編集動画の欄が空の日に、その日に投稿された公式チャンネルの動画を出しています（ショートは除く）。
            候補が1本だけの日はチェックしてまとめて入れられます。「生配信・プレミア」の印が付いた日や、2本以上ある日は、日付を押して日別編集画面で選んでください。
        </p>

        @if (session('success'))
            <div class="mb-6 rounded-xl border border-green-200 bg-green-50 px-4 py-3 text-sm font-bold text-green-700">{{ session('success') }}</div>
        @endif
        @if ($errors->any())
            <div class="mb-6 rounded-xl border border-red-200 bg-red-50 px-4 py-3 text-sm font-bold text-red-700">{{ $errors->first() }}</div>
        @endif

        @if ($days->isEmpty())
            <p class="text-sm text-gray-500">欄が空で、未判定の候補がある日はありません。</p>
        @else
            <form method="POST" action="{{ route('admin.archives.official-candidates.approve') }}" id="official-bulk-form">
                @csrf
                <div class="mb-4 flex flex-wrap items-center gap-3 rounded-xl border border-gray-200 bg-gray-50 p-4">
                    <span class="text-sm text-gray-700">{{ $days->count() }}日（まとめて入れられるのは{{ $bulkCount }}日）</span>
                    <button type="button" id="official-select-all" class="rounded-lg border border-gray-300 bg-white px-3 py-1 text-sm hover:bg-gray-100">全選択</button>
                    <button type="button" id="official-deselect-all" class="rounded-lg border border-gray-300 bg-white px-3 py-1 text-sm hover:bg-gray-100">全解除</button>
                    <button type="submit" id="official-bulk-submit" class="rounded-lg bg-green-500 px-4 py-2 text-sm font-bold text-white hover:bg-green-600">選んだ日に入れる</button>
                    <span id="official-selected-count" class="text-sm text-gray-500">0日選択中</span>
                </div>

                <table class="w-full border-collapse text-sm">
                    <thead>
                        <tr class="border-b border-gray-300 bg-gray-50 text-left">
                            <th class="p-3">選択</th>
                            <th class="p-3">日付</th>
                            <th class="p-3">候補</th>
                        </tr>
                    </thead>
                    <tbody>
                        @foreach ($days as $day)
                            <tr class="border-b border-gray-200 align-top">
                                <td class="p-3">
                                    @if ($day['bulk'])
                                        <input type="checkbox" name="candidate_ids[]" value="{{ $day['candidates'][0]['id'] }}" class="official-day-checkbox h-4 w-4">
                                    @else
                                        <span class="text-xs text-gray-400">1日ずつ</span>
                                    @endif
                                </td>
                                <td class="whitespace-nowrap p-3">
                                    <a href="{{ route('admin.archives.edit', ['date' => $day['date']]) }}" class="text-green-700 underline">
                                        {{ \Carbon\Carbon::parse($day['date'])->isoFormat('YYYY/MM/DD（ddd）') }}
                                    </a>
                                </td>
                                <td class="p-3">
                                    @foreach ($day['candidates'] as $candidate)
                                        <div class="mb-2 flex items-center gap-3 last:mb-0">
                                            <img src="https://i.ytimg.com/vi/{{ $candidate['video_id'] }}/default.jpg" alt="" loading="lazy" style="flex:none;width:64px;height:48px;object-fit:cover;border-radius:4px">
                                            <div class="min-w-0">
                                                <a href="{{ $candidate['video_url'] }}" target="_blank" rel="noopener" class="block truncate text-green-700 underline">{{ $candidate['title'] }}</a>
                                                <span class="text-xs text-gray-500">投稿 {{ $candidate['published_at'] }}@if ($candidate['duration']) ／ 長さ {{ $candidate['duration'] }}@endif</span>
                                                @if ($candidate['is_live'])
                                                    <span class="ml-1 rounded bg-amber-100 px-2 text-xs text-amber-800">生配信・プレミア</span>
                                                @endif
                                            </div>
                                        </div>
                                    @endforeach
                                </td>
                            </tr>
                        @endforeach
                    </tbody>
                </table>
            </form>
        @endif
    </div>

    <script>
    document.addEventListener('DOMContentLoaded', function () {
        const form = document.getElementById('official-bulk-form');
        if (!form) return;
        const boxes = () => document.querySelectorAll('.official-day-checkbox');
        const count = document.getElementById('official-selected-count');
        const update = () => { count.textContent = document.querySelectorAll('.official-day-checkbox:checked').length + '日選択中'; };
        boxes().forEach(b => b.addEventListener('change', update));
        document.getElementById('official-select-all').addEventListener('click', () => { boxes().forEach(b => { b.checked = true; }); update(); });
        document.getElementById('official-deselect-all').addEventListener('click', () => { boxes().forEach(b => { b.checked = false; }); update(); });
        form.addEventListener('submit', (e) => {
            if (document.querySelectorAll('.official-day-checkbox:checked').length === 0) {
                e.preventDefault();
                alert('入れる日を選んでください');
                return;
            }
            // 二重押しを防ぐ
            document.getElementById('official-bulk-submit').disabled = true;
        });
    });
    </script>
@endsection
