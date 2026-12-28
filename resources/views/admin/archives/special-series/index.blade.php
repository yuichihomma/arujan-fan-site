@extends('layouts.admin')

@section('content')
<div class="w-full max-w-6xl rounded-2xl border border-gray-200 bg-white p-8 shadow-sm">
    <div class="mb-8 flex items-center justify-between">
        <h1 class="text-4xl font-bold text-gray-800">日付をまたぐ特別回</h1>

        <a href="{{ route('admin.archives.special.index') }}"
           class="rounded-xl border border-gray-300 px-5 py-3 text-sm font-medium hover:bg-gray-50">
            特別回の管理へ
        </a>
    </div>

    <p class="mb-6 text-sm text-gray-500">
        メンバーがそれぞれ別の日に配信したもの（例: アルジャンフェスの振り返り雑談）を、1つの「まとめ」として登録します。
        参加者は実際の配信日ごとの特別回に入り、カレンダーや公開サイトでは配信した日に出ます。1人だけの日も登録できます。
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
        <div class="bg-gray-50 p-5 text-lg font-bold text-gray-800">新しいまとめを作る</div>

        <form action="{{ route('admin.archives.special-series.store') }}" method="POST" class="grid gap-5 p-5 lg:grid-cols-2">
            @csrf
            <div>
                <label class="mb-2 block text-sm font-medium text-gray-700">名前（大会名として出ます）</label>
                <input type="text" name="name" value="{{ old('name') }}" required
                       class="w-full rounded-lg border border-gray-300 px-4 py-3"
                       placeholder="例: アルジャンフェス振り返り雑談">
            </div>
            <div>
                <label class="mb-2 block text-sm font-medium text-gray-700">ゲームジャンル</label>
                @include('admin.archives.partials.game-picker', [
                    'id' => 'new-series-game-genre',
                    'name' => 'game_genre',
                    'value' => old('game_genre', ''),
                    'current' => '',
                    'inputClass' => 'w-full rounded-lg border border-gray-300 px-4 py-3',
                ])
            </div>
            <div class="text-right lg:col-span-2">
                <button type="submit" class="rounded-xl bg-green-500 px-6 py-3 text-sm font-bold text-white hover:bg-green-600">
                    まとめを作る
                </button>
            </div>
        </form>
    </div>

    @forelse($seriesList as $series)
        @php
            $dates = $series->sections
                ->map(fn ($section) => $section->onedayarchive?->event_date)
                ->filter()
                // 同じ日に企画ごとの区切りがあっても1日と数える（設計書11.23）
                ->unique()
                ->map(fn ($date) => \Carbon\Carbon::parse($date))
                ->sort()
                ->values();
            $memberCount = $series->sections->sum(fn ($section) => $section->members->count());
            $programCount = $series->sections->filter(fn ($section) => $section->programName() !== null)->count();
        @endphp
        <a href="{{ route('admin.archives.special-series.show', $series) }}"
           class="mb-4 block rounded-2xl border border-gray-300 bg-gray-50 p-5 hover:bg-gray-100">
            <div class="text-lg font-bold text-gray-800">{{ $series->name }}</div>
            <div class="mt-1 text-sm text-gray-500">
                @if($dates->isEmpty())
                    まだ参加者がいません
                @else
                    {{ $dates->first()->format('Y/n/j') }}
                    @if($dates->count() > 1) 〜 {{ $dates->last()->format('Y/n/j') }} @endif
                    ・{{ $dates->count() }}日・@if($programCount > 0){{ $programCount }}企画・のべ@endif{{ $memberCount }}人
                @endif
                @if($series->game_genre) ・{{ $series->game_genre }} @endif
            </div>
        </a>
    @empty
        <p class="text-gray-500">まとめはまだありません。</p>
    @endforelse
</div>
@endsection
