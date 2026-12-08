{{--
    ゲーム欄（設計書11.6）: 登録済みのゲームを検索して選ぶ。一覧に無ければその場で新しいゲームとして登録する。
    @include('admin.archives.partials.game-picker', ['id' => ..., 'name' => ..., 'value' => ..., 'form' => null, 'inputClass' => '...'])
    送るのは入力欄の文字そのもの。保存のときに、登録済みのゲームか未設定か、今の値から変えていないかを確かめる（Game::isSelectableName）。
--}}
<div class="game-picker relative" data-current="{{ $current ?? $value }}">
    <input
        type="text"
        id="{{ $id }}"
        name="{{ $name }}"
        value="{{ $value }}"
        @if(!empty($form)) form="{{ $form }}" @endif
        class="game-picker-input {{ $inputClass ?? 'w-full rounded-lg border border-gray-300 px-4 py-2' }}"
        placeholder="ゲーム名で検索（空なら未設定）"
        autocomplete="off"
    >
    <div class="game-picker-list absolute left-0 z-30 mt-1 hidden max-h-72 w-full min-w-[16rem] overflow-y-auto rounded-lg border border-gray-200 bg-white text-left text-sm shadow-lg"></div>
    <p class="game-picker-note mt-1 hidden text-xs"></p>
</div>

@once
<script type="application/json" id="game-picker-data">
{!! \Illuminate\Support\Js::encode([
    'names' => \App\Models\Game::orderBy('name')->pluck('name')->values(),
    'registerUrl' => route('admin.games.store'),
]) !!}
</script>
<script>
document.addEventListener('DOMContentLoaded', function () {
    const data = JSON.parse(document.getElementById('game-picker-data').textContent);
    const names = [...data.names];

    // 表記ゆれを比べるための形。サーバーの Game::normalizeName と同じ考え方（全角半角・大文字小文字・空白を無視）
    const normalize = s => (s || '').normalize('NFKC').toLowerCase().replace(/\s+/g, '');
    const findSame = s => names.find(n => normalize(n) === normalize(s));

    const el = (tag, cls, text) => {
        const e = document.createElement(tag);
        if (cls) e.className = cls;
        if (text !== undefined) e.textContent = text;
        return e;
    };

    document.querySelectorAll('.game-picker').forEach(picker => {
        const input = picker.querySelector('.game-picker-input');
        const list = picker.querySelector('.game-picker-list');
        const note = picker.querySelector('.game-picker-note');
        const current = (picker.dataset.current || '').trim();

        function setNote(text, cls) {
            note.textContent = text || '';
            note.className = 'game-picker-note mt-1 text-xs ' + (cls || '') + (text ? '' : ' hidden');
        }

        function check() {
            const value = input.value.trim();
            input.classList.remove('border-red-500', 'border-amber-500');
            if (!value || names.includes(value)) return setNote('');
            if (value === current) {
                input.classList.add('border-amber-500');
                return setNote('⚠ ゲームに未登録の名前です（このままでも保存できます。欄を押すと登録できます）', 'text-amber-700');
            }
            input.classList.add('border-red-500');
            setNote('登録されていないゲームです。一覧から選ぶか「新しいゲームとして登録」を押してください', 'text-red-600');
        }

        function choose(name) {
            input.value = name;
            hide();
            check();
            input.dispatchEvent(new Event('change', { bubbles: true }));
        }

        async function register(name) {
            try {
                const res = await fetch(data.registerUrl, {
                    method: 'POST',
                    headers: {
                        'X-CSRF-TOKEN': document.querySelector('input[name="_token"]').value,
                        'Accept': 'application/json',
                        'Content-Type': 'application/json',
                    },
                    body: JSON.stringify({ name }),
                });
                if (!res.ok) throw new Error();
                const game = await res.json();
                if (!names.includes(game.name)) {
                    names.push(game.name);
                    names.sort((a, b) => a.localeCompare(b, 'ja'));
                }
                choose(game.name);
                setNote(game.created ? `「${game.name}」を新しいゲームとして登録しました` : `登録済みの「${game.name}」を選びました`, 'text-green-700');
            } catch (e) {
                setNote('ゲームの登録に失敗しました。時間を置いてもう一度試してください', 'text-red-600');
            }
        }

        function show() {
            const q = input.value.trim();
            const key = normalize(q);
            const hits = names.filter(n => !key || normalize(n).includes(key)).slice(0, 50);
            const rows = [];
            const same = q ? findSame(q) : null;
            if (q && !same) {
                const add = el('button', 'block w-full border-b border-gray-200 px-3 py-2 text-left font-bold text-indigo-700 hover:bg-indigo-50', `「${q}」を新しいゲームとして登録`);
                add.type = 'button';
                add.addEventListener('click', () => register(q));
                rows.push(add);
            }
            const empty = el('button', 'block w-full px-3 py-2 text-left text-gray-500 hover:bg-gray-100', '未設定にする');
            empty.type = 'button';
            empty.addEventListener('click', () => choose(''));
            rows.push(empty);
            hits.forEach(n => {
                const b = el('button', 'block w-full px-3 py-2 text-left hover:bg-gray-100' + (n === same ? ' bg-gray-50 font-bold' : ''), n);
                b.type = 'button';
                b.addEventListener('click', () => choose(n));
                rows.push(b);
            });
            if (!hits.length) rows.push(el('div', 'px-3 py-2 text-gray-400', '一致する登録済みのゲームはありません'));
            list.replaceChildren(...rows);
            list.classList.remove('hidden');
        }

        function hide() {
            list.classList.add('hidden');
        }

        // 一覧を押したときに、先に入力欄の blur で閉じないようにする
        list.addEventListener('mousedown', e => e.preventDefault());
        input.addEventListener('focus', show);
        input.addEventListener('input', () => { show(); check(); });
        input.addEventListener('blur', () => {
            hide();
            // 表記ゆれだけが違う登録済みの名前があれば、そちらに直す
            const same = findSame(input.value);
            if (same && same !== input.value.trim()) input.value = same;
            check();
        });
        input.addEventListener('keydown', e => {
            if (e.key === 'Escape') hide();
            // Enter でフォームを送らず、表記ゆれを除けば同じ名前か、一覧の一番上の候補を選ぶ
            if (e.key === 'Enter') {
                e.preventDefault();
                const q = input.value.trim();
                if (!q) return choose('');
                const pick = findSame(q) || names.find(n => normalize(n).includes(normalize(q)));
                if (pick) choose(pick);
            }
        });
        check();
    });
});
</script>
@endonce
