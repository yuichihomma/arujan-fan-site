{{--
    候補ポップアップ（設計書11.2・11.5）。日別編集画面と特別回の管理画面で共通に使う。
    @include('admin.archives.partials.candidate-dialog', ['saveLabel' => '保存する'])
    スクリプトからは window.createCandidateDialog(options) で使う（下の説明を参照）。
--}}
<dialog id="candidate-dialog" class="m-auto max-h-[90vh] w-[calc(100%-2rem)] max-w-4xl rounded-2xl p-0 shadow-xl backdrop:bg-black/40">
    <div class="sticky top-0 z-10 flex items-center gap-3 border-b border-gray-200 bg-white px-6 py-4">
        <h3 id="candidate-dialog-title" class="text-lg font-bold text-gray-800"></h3>
        <span id="candidate-dialog-hint" class="text-xs text-gray-500">「フォームに入れる」→ 下の「{{ $saveLabel }}」で承認になる</span>
        <button type="button" id="candidate-dialog-close" class="ml-auto rounded-lg border border-gray-300 px-4 py-2 text-sm hover:bg-gray-50">閉じる</button>
    </div>
    <div id="candidate-dialog-body" class="divide-y divide-gray-200"></div>
</dialog>

<script>
/**
 * 候補ポップアップを作る。候補は archive_candidates から（YouTube APIは呼ばない）。
 *
 * options:
 *   statusUrlTemplate  却下・保留・未判定に戻すの保存先。__DATE__ と __ID__ を置き換える
 *   sectionLabels      { pre: '0次会', ... }。groupBySection の見出しと、targetLabels が無いときの名前に使う
 *   targetLabels       「入れる枠」の選択肢 { type: label }。無ければ選択欄を出さない
 *   mustChooseTarget(type)  true なら「入れる枠」を決めておかず、人に選んでもらう（組が分かれている枠。設計書11.24）
 *   groupBySection     true なら推定枠ごとに見出しを分けて並べる
 *   saveLabel          「保存する」など、承認になるボタンの名前
 *   put(candidate, members, targetType)  「フォームに入れる」。入れた先の説明を返す（入れられなければ null）。
 *                      { message } を返すと、その文をそのまま出す
 *   isQueued(id)       フォームに入れ済みか。文字列を返すと、その文をそのまま出す
 *   onChange()         判定が変わったあと（ボタンの件数を直すなど）
 *
 * 戻り値: { open(title, list, date, saveLabel) }  saveLabel を渡すと、そのときだけ options.saveLabel の代わりに使う
 */
window.createCandidateDialog = function (options) {
    const dialog = document.getElementById('candidate-dialog');
    const body = document.getElementById('candidate-dialog-body');
    const titleEl = document.getElementById('candidate-dialog-title');
    if (!dialog) return null;

    const el = (tag, cls, text) => {
        const e = document.createElement(tag);
        if (cls) e.className = cls;
        if (text !== undefined && text !== null) e.textContent = text;
        return e;
    };

    let current = { title: '', list: [], date: '', saveLabel: options.saveLabel };

    async function setStatus(candidate, status, statusLine) {
        statusLine.textContent = '保存中…';
        try {
            const url = options.statusUrlTemplate.replace('__DATE__', current.date).replace('__ID__', candidate.id);
            const res = await fetch(url, {
                method: 'POST',
                headers: {
                    'X-CSRF-TOKEN': document.querySelector('input[name="_token"]').value,
                    'Accept': 'application/json',
                    'Content-Type': 'application/json',
                },
                body: JSON.stringify({ status }),
            });
            const json = await res.json().catch(() => ({}));
            if (!res.ok) throw new Error(json.message || '保存に失敗しました');
            const wasRejected = candidate.status === 'rejected';
            candidate.status = json.status;
            candidate.status_label = json.label;
            statusLine.textContent = `判定: ${json.label}（保存済み）`;
            options.onChange?.();
            // 却下した・却下から戻したときは、カードの置き場所が変わるので描き直す（設計書11.2）
            if (wasRejected !== (json.status === 'rejected')) render();
        } catch (e) {
            statusLine.textContent = e.message;
        }
    }

    function card(candidate) {
        const row = el('div', 'grid gap-4 p-5 sm:grid-cols-[240px_1fr]');

        const thumb = el('div');
        const link = el('a');
        link.href = candidate.video_url; link.target = '_blank'; link.rel = 'noopener';
        const img = el('img', 'h-[135px] w-[240px] rounded-lg bg-gray-200 object-cover');
        img.loading = 'lazy'; img.alt = '';
        link.appendChild(img);
        if (candidate.platform === 'twitcasting') {
            // ツイキャスは埋め込み再生を使わず、ツイキャスで開く（設計書11.10）
            if (candidate.thumbnail_url) img.src = candidate.thumbnail_url;
            const open = el('a', 'mt-2 inline-block rounded border border-gray-300 px-2 py-1 text-xs hover:bg-gray-50', 'ツイキャスで開く');
            open.href = candidate.video_url; open.target = '_blank'; open.rel = 'noopener';
            thumb.append(link, el('br'), open);
        } else {
            img.src = `https://i.ytimg.com/vi/${encodeURIComponent(candidate.video_id)}/mqdefault.jpg`;
            const play = el('button', 'mt-2 rounded border border-gray-300 px-2 py-1 text-xs hover:bg-gray-50', 'ここで再生');
            play.type = 'button';
            play.addEventListener('click', () => {
                const frame = el('iframe', 'h-[135px] w-[240px] rounded-lg');
                frame.allow = 'autoplay; encrypted-media'; frame.allowFullscreen = true;
                frame.src = `https://www.youtube-nocookie.com/embed/${encodeURIComponent(candidate.video_id)}?autoplay=1`;
                thumb.replaceChildren(frame);
            });
            thumb.append(link, play);
        }

        const info = el('div', 'space-y-2 text-sm');
        const title = el('a', 'block font-bold text-gray-800 underline', candidate.title);
        title.href = candidate.video_url; title.target = '_blank'; title.rel = 'noopener';
        info.append(title);
        info.append(el('div', 'text-gray-500',
            `${candidate.member.name} ・ 開始 ${candidate.started_at || '?'} ・ 長さ ${candidate.duration || '不明'}`));

        const proposal = el('div');
        proposal.append(el('span',
            'mr-2 inline-block rounded-full border px-2 text-xs ' + (candidate.proposal === 'アルジャン' ? 'border-green-600 text-green-700' : 'border-orange-600 text-orange-700'),
            `案: ${candidate.proposal || '-'}`));
        if (candidate.flags) proposal.append(el('span', 'text-xs text-orange-700', candidate.flags));
        info.append(proposal);
        if (candidate.reasons) info.append(el('div', 'text-xs text-gray-500', candidate.reasons));

        // 推定参加者（×で外せる）
        const people = el('div', 'flex flex-wrap items-center gap-1');
        people.append(el('span', 'text-xs text-gray-500', '一緒に入れる参加者:'));
        // 押すたびに入れる／外すが切り替わる。別の組とみなして外した人は、最初から外した状態で出す（設計書11.2）
        const removed = new Set();
        const excluded = candidate.excluded || [];
        [...candidate.participants, ...excluded].forEach(p => {
            const isExcluded = excluded.includes(p);
            const chip = el('button', 'rounded-full border border-gray-300 px-2 py-0.5 text-xs hover:bg-gray-50', `${p.name} ×`);
            chip.type = 'button';
            if (isExcluded) chip.title = '同じ時間に別の組で配信していたので外した（押すと入れる）';
            const setRemoved = on => {
                if (on) { removed.add(p.id); chip.classList.add('line-through', 'opacity-40'); }
                else { removed.delete(p.id); chip.classList.remove('line-through', 'opacity-40'); }
            };
            setRemoved(isExcluded);
            chip.addEventListener('click', () => setRemoved(!removed.has(p.id)));
            people.append(chip);
        });
        if (!candidate.participants.length && !excluded.length) people.append(el('span', 'text-xs text-gray-400', 'なし'));
        info.append(people);

        // 入れる枠（日別編集画面だけ）
        let target = null;
        if (options.targetLabels) {
            target = el('select', 'rounded border border-gray-300 px-2 py-1 text-sm');
            Object.entries(options.targetLabels).forEach(([type, label]) => {
                const o = el('option', null, label); o.value = type;
                if (type === candidate.section_type) o.selected = true;
                target.append(o);
            });
            if (!options.targetLabels[candidate.section_type]) target.value = 'primary';
            if (options.mustChooseTarget?.(candidate.section_type)) {
                const o = el('option', null, '組を選んでください'); o.value = '';
                target.prepend(o);
                target.value = '';
            }
            const targetLabel = el('label', 'flex items-center gap-2 text-xs text-gray-600', '入れる枠');
            targetLabel.append(target);
            info.append(targetLabel);
        }

        const queued = options.isQueued(candidate.id);
        const statusLine = el('div', 'text-xs text-gray-500',
            typeof queued === 'string' ? queued : queued ? `フォームに入れた（「${current.saveLabel}」で承認）` : `判定: ${candidate.status_label}`);

        const actions = el('div', 'flex flex-wrap gap-2');
        const btn = (label, cls, fn) => {
            const b = el('button', 'rounded-lg border px-3 py-1.5 text-xs font-bold ' + cls, label);
            b.type = 'button'; b.addEventListener('click', fn); actions.append(b);
        };
        btn('フォームに入れる', 'border-green-600 text-green-700 hover:bg-green-50', () => {
            const members = [{ id: String(candidate.member.id), name: candidate.member.name, video_url: candidate.video_url, reason: '候補から追加' }];
            [...candidate.participants, ...excluded].filter(p => !removed.has(p.id))
                .forEach(p => members.push({ id: String(p.id), name: p.name, video_url: '', reason: '候補の推定参加者' }));
            const where = options.put(candidate, members, target?.value);
            if (where?.message) statusLine.textContent = where.message;
            else if (where) statusLine.textContent = `${where}に入れた（「${current.saveLabel}」で承認）`;
        });
        btn('却下', 'border-red-500 text-red-600 hover:bg-red-50', () => setStatus(candidate, 'rejected', statusLine));
        btn('保留', 'border-amber-500 text-amber-700 hover:bg-amber-50', () => setStatus(candidate, 'held', statusLine));
        btn('未判定に戻す', 'border-gray-300 text-gray-600 hover:bg-gray-50', () => setStatus(candidate, 'pending', statusLine));

        info.append(actions, statusLine);
        row.append(thumb, info);
        return row;
    }

    function cards(list) {
        if (!options.groupBySection) return list.map(card);
        // 推定枠ごとに見出しを分ける（設計書11.5。特別回の日も候補は「1次会」などと推定されているため）
        const order = Object.keys(options.sectionLabels);
        const rank = c => { const i = order.indexOf(c.section_type); return i < 0 ? order.length : i; };
        const out = [];
        let last;
        [...list].sort((a, b) => rank(a) - rank(b)).forEach(candidate => {
            const label = options.sectionLabels[candidate.section_type] || '枠外（時間帯外）';
            if (label !== last) {
                out.push(el('div', 'bg-gray-50 px-5 py-2 text-xs font-bold text-gray-600', `推定: ${label}`));
                last = label;
            }
            out.push(card(candidate));
        });
        return out;
    }

    // 却下した候補は一覧から外し、一番下の「却下した候補」に畳んで置く（設計書11.2）
    function render() {
        const active = current.list.filter(c => c.status !== 'rejected');
        const rejected = current.list.filter(c => c.status === 'rejected');
        titleEl.textContent = `${current.title} の候補（${active.length}件）`;
        const children = cards(active);
        if (!active.length) children.push(el('p', 'p-5 text-sm text-gray-500', '残っている候補はありません。'));
        if (rejected.length) {
            const box = el('details', 'bg-gray-50');
            box.append(el('summary', 'cursor-pointer px-5 py-3 text-sm text-gray-600', `却下した候補（${rejected.length}件）`));
            const inner = el('div', 'divide-y divide-gray-200 opacity-70');
            inner.append(...cards(rejected));
            box.append(inner);
            children.push(box);
        }
        body.replaceChildren(...children);
    }

    document.getElementById('candidate-dialog-close').addEventListener('click', () => dialog.close());

    return {
        open(title, list, date, saveLabel) {
            current = { title, list, date, saveLabel: saveLabel || options.saveLabel };
            document.getElementById('candidate-dialog-hint').textContent = `「フォームに入れる」→ 下の「${current.saveLabel}」で承認になる`;
            render();
            dialog.showModal();
        },
    };
};
</script>
