{{--
    公式編集動画の候補ポップアップ（設計書11.9）。日別編集画面で使う。
    @include('admin.archives.partials.official-candidate-dialog', ['candidates' => $officialCandidatesForJs])
    「公式の候補」ボタン（#official-candidates-btn）、タイトル欄（#official-edited-title-input）、
    URL欄（#official-edited-url-input）、フォームの中の #approved-official-candidate-input を使う。
--}}
<dialog id="official-candidate-dialog" class="m-auto max-h-[90vh] w-[calc(100%-2rem)] max-w-3xl rounded-2xl p-0 shadow-xl backdrop:bg-black/40">
    <div class="sticky top-0 z-10 flex items-center gap-3 border-b border-gray-200 bg-white px-6 py-4">
        <h3 class="text-lg font-bold text-gray-800">公式の候補（この日に投稿された動画）</h3>
        <span class="text-xs text-gray-500">「これにする」→ 下の「保存する」で承認になる</span>
        <button type="button" id="official-candidate-dialog-close" class="ml-auto rounded-lg border border-gray-300 px-4 py-2 text-sm hover:bg-gray-50">閉じる</button>
    </div>
    <div id="official-candidate-dialog-body" class="divide-y divide-gray-200"></div>
</dialog>

<script type="application/json" id="official-candidate-data">{!! Js::encode([
    'candidates' => $candidates,
    'statusUrlTemplate' => route('admin.archives.official-candidates.status', ['candidate' => '__ID__']),
]) !!}</script>

<script>
document.addEventListener('DOMContentLoaded', function () {
    const data = JSON.parse(document.getElementById('official-candidate-data').textContent);
    const button = document.getElementById('official-candidates-btn');
    const dialog = document.getElementById('official-candidate-dialog');
    const body = document.getElementById('official-candidate-dialog-body');
    const titleInput = document.getElementById('official-edited-title-input');
    const urlInput = document.getElementById('official-edited-url-input');
    const approvedInput = document.getElementById('approved-official-candidate-input');
    const csrf = document.querySelector('meta[name="csrf-token"]')?.content
        || document.querySelector('input[name="_token"]')?.value || '';
    if (!button || !dialog) return;

    const el = (tag, cls, text) => {
        const e = document.createElement(tag);
        if (cls) e.className = cls;
        if (text !== undefined && text !== null) e.textContent = text;
        return e;
    };

    function refreshButton() {
        const active = data.candidates.filter(c => c.status !== 'rejected');
        const pending = active.filter(c => c.status === 'pending').length;
        button.textContent = `公式の候補 ${active.length}件（未判定 ${pending}）`;
        // Tailwind の display 系クラスが hidden 属性より強いので style で消す
        button.style.display = active.length > 0 ? '' : 'none';
    }

    async function setStatus(candidate, status) {
        const res = await fetch(data.statusUrlTemplate.replace('__ID__', candidate.id), {
            method: 'POST',
            headers: { 'Content-Type': 'application/json', 'Accept': 'application/json', 'X-CSRF-TOKEN': csrf },
            body: JSON.stringify({ status }),
        });
        if (!res.ok) {
            alert('保存できませんでした。画面を読み直してください。');
            return;
        }
        candidate.status = (await res.json()).status;
        if (status === 'rejected' && approvedInput.value === String(candidate.id)) approvedInput.value = '';
        refreshButton();
        render();
    }

    function card(c) {
        const row = el('div', 'flex gap-4 px-6 py-4');
        if (c.status === 'rejected') row.style.opacity = '0.6';
        const thumb = el('img', '');
        // 組み立て済みのCSSに無いクラスがあるので、大きさは直接指定する
        thumb.style.cssText = 'flex:none;width:144px;height:81px;object-fit:cover;border-radius:8px';
        thumb.src = `https://i.ytimg.com/vi/${c.video_id}/mqdefault.jpg`;
        thumb.alt = '';
        thumb.loading = 'lazy';
        row.appendChild(thumb);

        const info = el('div', 'min-w-0 flex-1');
        const link = el('a', 'block font-bold text-green-700 underline', c.title);
        link.href = c.video_url;
        link.target = '_blank';
        link.rel = 'noopener';
        info.appendChild(link);
        const meta = el('div', 'mt-1 flex flex-wrap gap-2 text-xs text-gray-600');
        meta.appendChild(el('span', '', `投稿 ${c.published_at}`));
        if (c.duration) meta.appendChild(el('span', '', `長さ ${c.duration}`));
        if (c.is_live) meta.appendChild(el('span', 'rounded bg-amber-100 px-2 text-amber-800', '生配信・プレミア'));
        const current = urlInput.value.includes(c.video_id);
        if (current) meta.appendChild(el('span', 'rounded bg-green-100 px-2 text-green-800', '今入っている'));
        if (c.status === 'approved') meta.appendChild(el('span', 'rounded bg-gray-100 px-2', '承認'));
        if (approvedInput.value === String(c.id)) meta.appendChild(el('span', 'rounded bg-blue-100 px-2 text-blue-800', '保存待ち'));
        info.appendChild(meta);

        const actions = el('div', 'mt-2 flex gap-2');
        if (c.status === 'rejected') {
            const undo = el('button', 'rounded-lg border border-gray-300 px-3 py-1 text-sm hover:bg-gray-50', '未判定に戻す');
            undo.type = 'button';
            undo.addEventListener('click', () => setStatus(c, 'pending'));
            actions.appendChild(undo);
        } else {
            const put = el('button', 'rounded-lg bg-green-500 px-3 py-1 text-sm font-bold text-white hover:bg-green-600', 'これにする');
            put.type = 'button';
            put.addEventListener('click', () => {
                titleInput.value = c.title;
                urlInput.value = c.video_url;
                approvedInput.value = String(c.id);
                dialog.close();
            });
            actions.appendChild(put);
            if (c.status !== 'approved') {
                const reject = el('button', 'rounded-lg border border-gray-300 px-3 py-1 text-sm hover:bg-gray-50', '却下');
                reject.type = 'button';
                reject.addEventListener('click', () => setStatus(c, 'rejected'));
                actions.appendChild(reject);
            }
        }
        info.appendChild(actions);
        row.appendChild(info);
        return row;
    }

    function render() {
        body.innerHTML = '';
        const active = data.candidates.filter(c => c.status !== 'rejected');
        const rejected = data.candidates.filter(c => c.status === 'rejected');
        active.forEach(c => body.appendChild(card(c)));
        if (active.length === 0) body.appendChild(el('p', 'px-6 py-4 text-sm text-gray-500', '未判定の候補はありません。'));
        if (rejected.length > 0) {
            const details = el('details', 'px-6 py-3');
            details.appendChild(el('summary', 'cursor-pointer text-sm text-gray-600', `却下した候補（${rejected.length}件）`));
            rejected.forEach(c => details.appendChild(card(c)));
            body.appendChild(details);
        }
    }

    button.addEventListener('click', () => { render(); dialog.showModal(); });
    document.getElementById('official-candidate-dialog-close').addEventListener('click', () => dialog.close());
    refreshButton();
});
</script>
