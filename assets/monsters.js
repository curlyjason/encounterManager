// Monsters → Browse: every monster with filters; the picked one's stat block and environments in the sidebar.
(() => {
    const $ = (s, el = document) => el.querySelector(s);
    const $$ = (s, el = document) => [...el.querySelectorAll(s)];
    const esc = (s) => String(s ?? '').replace(/[&<>"']/g, (c) => ({ '&': '&amp;', '<': '&lt;', '>': '&gt;', '"': '&quot;', "'": '&#39;' }[c]));
    const PAGE = 250;
    const CRS = [0, 0.125, 0.25, 0.5, ...Array.from({ length: 30 }, (_, i) => i + 1)];
    const crText = (cr) => cr == null ? '—' : ({ 0.125: '1/8', 0.25: '1/4', 0.5: '1/2' }[cr] || String(cr));
    const SOURCE_SAYS = { srd: 'from the SRD', name: 'copied from the SRD monster of the same name', claude: 'suggested by Claude' };

    async function api(action, data = {}) {
        const res = await fetch('monsters_api.php', {
            method: 'POST', headers: { 'Content-Type': 'application/json' }, body: JSON.stringify({ action, ...data }),
        });
        const json = await res.json().catch(() => ({ error: `Server error (${res.status})` }));
        if (!res.ok || json.error) throw new Error(json.error || 'Something went wrong');
        return json;
    }

    const st = { all: [], shown: [], limit: PAGE, sort: 'n', dir: 1, envs: [], envLabel: {}, library: false, admin: false,
        pick: null, pickEnvs: null, draft: null };

    // ---- Filters ----------------------------------------------------------------------------
    const F = ['q', 'crmin', 'crmax', 'type', 'env', 'src', 'leg', 'art', 'custom'];
    const fval = (k) => { const el = $(`#f-${k}`); return el.type === 'checkbox' ? el.checked : el.value; };
    function saveFilters() {
        try { localStorage.setItem('em.monFilters', JSON.stringify({ ...Object.fromEntries(F.map((k) => [k, fval(k)])), sort: st.sort, dir: st.dir })); } catch (_) {}
    }
    function loadFilters() {
        let f = {};
        try { f = JSON.parse(localStorage.getItem('em.monFilters') || '{}'); } catch (_) {}
        for (const k of F) {
            const el = $(`#f-${k}`);
            if (f[k] === undefined) continue;
            if (el.type === 'checkbox') el.checked = !!f[k];
            else if ([...(el.options || [])].some((o) => o.value === f[k]) || el.tagName === 'INPUT') el.value = f[k];
        }
        if (f.sort) { st.sort = f.sort; st.dir = f.dir || 1; }
    }
    function fillSelects() {
        const crOpts = CRS.map((c) => `<option value="${c}">${crText(c)}</option>`).join('');
        $('#f-crmin').innerHTML = crOpts;
        $('#f-crmax').innerHTML = crOpts;
        $('#f-crmax').value = '30';
        const uniq = (k) => [...new Set(st.all.map((m) => m[k]).filter(Boolean))].sort((a, b) => a.localeCompare(b));
        $('#f-type').insertAdjacentHTML('beforeend', uniq('t').map((t) => `<option>${esc(t)}</option>`).join(''));
        $('#f-src').insertAdjacentHTML('beforeend', uniq('s').map((t) => `<option>${esc(t)}</option>`).join(''));
        if (st.library && st.envs.length) {
            $('#f-env').insertAdjacentHTML('beforeend', st.envs.map((e) => `<option value="${e.id}">${esc(e.label)}${e.hint ? ` (${esc(e.hint)})` : ''}</option>`).join('')
                + '<option value="-">None yet</option>');
        } else {
            $('#f-env').hidden = true;
            $$('.mon-env-col').forEach((th) => { th.hidden = true; });
        }
    }

    function apply() {
        const q = fval('q').trim().toLowerCase();
        const lo = Number(fval('crmin')), hi = Number(fval('crmax'));
        const [type, env, src] = [fval('type'), fval('env'), fval('src')];
        const [leg, art, custom] = [fval('leg'), fval('art'), fval('custom')];
        st.shown = st.all.filter((m) => {
            if (q && !m.n.toLowerCase().includes(q)) return false;
            if (m.cr != null && (m.cr < Math.min(lo, hi) || m.cr > Math.max(lo, hi))) return false;
            if (type && m.t !== type) return false;
            if (src && m.s !== src) return false;
            // "Any" monsters turn up wherever you look.
            if (env === '-' ? m.e.length : env && !m.e.includes(env) && !m.e.includes('any')) return false;
            if (leg && !m.l) return false;
            if (art && !m.a) return false;
            if (custom && !m.c) return false;
            return true;
        });
        const k = st.sort;
        st.shown.sort((a, b) => {
            const x = a[k] ?? -1, y = b[k] ?? -1;
            return (typeof x === 'number' && typeof y === 'number' ? x - y : String(x).localeCompare(String(y))) * st.dir
                || a.n.localeCompare(b.n);
        });
        st.limit = PAGE;
        $$('.mon-table th[data-sort]').forEach((th) => {
            th.classList.toggle('sorted', th.dataset.sort === k);
            th.dataset.dir = th.dataset.sort === k ? (st.dir > 0 ? '▲' : '▼') : '';
        });
        saveFilters();
        draw();
    }

    function chips(ids) {
        return ids.map((id) => `<span class="mon-chip">${esc(st.envLabel[id] || id)}</span>`).join('');
    }

    function draw() {
        const n = st.shown.length;
        $('#mon-count').textContent = `${n.toLocaleString()} of ${st.all.length.toLocaleString()} monsters`;
        const showEnv = st.library && st.envs.length;
        $('#mon-rows').innerHTML = st.shown.slice(0, st.limit).map((m, i) => `
            <tr data-i="${i}" class="${st.pick?.k === m.k ? 'on' : ''}" tabindex="-1">
                <td>${esc(m.n)}${m.l ? ' <span class="mon-tag" title="Legendary">L</span>' : ''}${m.a ? ' <span class="mon-art" title="Has art">🖼</span>' : ''}</td>
                <td>${crText(m.cr)}</td><td>${esc(m.t)}</td>
                ${showEnv ? `<td class="mon-env-col">${chips(m.e)}</td>` : ''}
                <td class="muted small">${esc(m.s)}</td>
            </tr>`).join('') || `<tr><td colspan="5" class="muted">No monsters match.</td></tr>`;
        $('#btn-more').hidden = n <= st.limit;
        $('#btn-more').textContent = `Show more (${(n - st.limit).toLocaleString()} left)`;
    }

    // ---- The sidebar --------------------------------------------------------------------------
    async function pick(m, { scroll = false } = {}) {
        if (st.draft && !confirm('Leave without saving the environments you changed?')) return;
        st.pick = m;
        st.draft = null;
        $$('#mon-rows tr.on').forEach((tr) => tr.classList.remove('on'));
        const row = $$('#mon-rows tr').find((tr) => st.shown[Number(tr.dataset.i)]?.k === m.k);
        row?.classList.add('on');
        if (scroll) row?.scrollIntoView({ block: 'nearest' });
        history.replaceState(null, '', `?m=${encodeURIComponent(m.k)}`);
        $('#mon-side-empty').hidden = true;
        drawEnvBox();
        const el = $('#mon-sb');
        StatBlock.loading(el);
        try {
            const d = await StatBlock.load({ ref: `adb:${m.k}` });
            if (st.pick !== m) return;
            StatBlock.render(el, d, { view: 'tab' });
        } catch (e) {
            if (st.pick === m) el.innerHTML = `<div class="sb-loading bad">${esc(e.message)}</div>`;
        }
        if (st.library) loadEnvDetail(m);
    }

    function drawEnvBox() {
        const m = st.pick;
        const box = $('#mon-envbox');
        box.hidden = !m || !st.library || !st.envs.length;
        if (box.hidden) return;
        const on = st.draft ?? m.e;
        $('#mon-envchips').innerHTML = st.envs.map((e) => `<button class="mon-chip-btn ${on.includes(e.id) ? 'on' : ''}" data-env="${e.id}"
            aria-pressed="${on.includes(e.id)}" title="${esc(e.hint)}">${esc(e.label)}</button>`).join('');
        $('#mon-envsave').hidden = !st.draft;
        if (!st.pickEnvs || st.pickEnvs.key !== m.k) {
            $('#mon-envwho').textContent = m.e.length ? (SOURCE_SAYS[m.es] ? `(${SOURCE_SAYS[m.es]})` : '') : '(none yet: pick the ones that fit)';
        }
    }

    async function loadEnvDetail(m) {
        try {
            const r = await api('env', { key: m.k });
            if (st.pick !== m) return;
            st.pickEnvs = { key: m.k, ...r };
            const e = r.env;
            $('#mon-envwho').textContent = !e || !e.envs.length ? '(none yet: pick the ones that fit)'
                : e.source === 'person' ? `(set by ${e.by || 'someone'}${e.at ? `, ${e.at.slice(0, 10)}` : ''})`
                    : `(${SOURCE_SAYS[e.source] || ''}; fix it if it's wrong)`;
            $('#mon-envhist').hidden = !r.history.length;
            $('#mon-envhist-list').innerHTML = r.history.map((h, i) => `<li>${h.envs.length ? chips(h.envs) : '<span class="muted">none</span>'}
                <span class="muted small">${h.source === 'person' ? esc(h.by || 'someone') : esc(SOURCE_SAYS[h.source] || h.source)}, ${esc((h.at || '').slice(0, 10))}</span>
                <button class="linkish small" data-restore="${i}">Put back</button></li>`).join('');
        } catch (_) { /* the chips still work */ }
    }

    $('#mon-envchips').addEventListener('click', (e) => {
        const b = e.target.closest('button[data-env]');
        if (!b || !st.pick) return;
        const cur = new Set(st.draft ?? st.pick.e);
        cur.has(b.dataset.env) ? cur.delete(b.dataset.env) : cur.add(b.dataset.env);
        const next = st.envs.map((x) => x.id).filter((id) => cur.has(id));
        st.draft = next.join() === st.pick.e.join() ? null : next;
        drawEnvBox();
    });
    $('#btn-env-undo').addEventListener('click', () => { st.draft = null; drawEnvBox(); });
    async function saveEnvs(envs) {
        const m = st.pick;
        const btn = $('#btn-env-save');
        btn.disabled = true;
        try {
            const r = await api('set_env', { key: m.k, envs });
            m.e = r.env.envs;
            m.es = 'person';
            st.draft = null;
            drawEnvBox();
            draw();
            msg('✓ Saved. Everyone gets it on their next sync.', true);
            loadEnvDetail(m);
        } catch (e) { msg(esc(e.message), false); }
        btn.disabled = false;
    }
    $('#btn-env-save').addEventListener('click', () => st.draft && saveEnvs(st.draft));
    $('#mon-envhist-list').addEventListener('click', (e) => {
        const b = e.target.closest('button[data-restore]');
        const h = b && st.pickEnvs?.history[Number(b.dataset.restore)];
        if (h) saveEnvs(h.envs);
    });
    function msg(html, ok) {
        const p = $('#mon-envmsg');
        p.hidden = !html;
        p.className = `result small ${ok ? 'good' : 'bad'}`;
        p.innerHTML = html;
        if (ok) setTimeout(() => { if (p.innerHTML === html) p.hidden = true; }, 4000);
    }

    // ---- Claude fill-in (admins) --------------------------------------------------------------
    let filling = false;
    async function fillStatus() {
        if (!st.admin) return;
        try {
            const s = await api('env_status');
            $('#mon-fill').hidden = !s.untagged || !s.ai;
            $('#mon-fill-count').textContent = s.untagged.toLocaleString();
        } catch (_) {}
    }
    $('#btn-fill').addEventListener('click', async () => {
        filling = true;
        $('#btn-fill').disabled = true;
        $('#btn-fill-stop').hidden = false;
        let done = 0;
        try {
            while (filling) {
                const r = await api('env_ai');
                done += r.done.length;
                $('#mon-fill-count').textContent = r.left.toLocaleString();
                $('#mon-fill-progress').textContent = `Filled in ${done.toLocaleString()} so far…`;
                if (!r.left) break;
            }
            $('#mon-fill-progress').textContent = `✓ Filled in ${done.toLocaleString()}.`;
        } catch (e) {
            $('#mon-fill-progress').textContent = `Stopped after ${done.toLocaleString()}: ${e.message}`;
        }
        filling = false;
        $('#btn-fill').disabled = false;
        $('#btn-fill-stop').hidden = true;
        await load(true);
        fillStatus();
    });
    $('#btn-fill-stop').addEventListener('click', () => { filling = false; $('#btn-fill-stop').hidden = true; $('#mon-fill-progress').textContent += ' stopping after this batch…'; });

    // ---- Wiring --------------------------------------------------------------------------------
    let typing;
    $('#f-q').addEventListener('input', () => { clearTimeout(typing); typing = setTimeout(apply, 120); });
    F.filter((k) => k !== 'q').forEach((k) => $(`#f-${k}`).addEventListener('change', apply));
    $('#f-clear').addEventListener('click', () => {
        for (const k of F) { const el = $(`#f-${k}`); if (el.type === 'checkbox') el.checked = false; else el.value = ''; }
        $('#f-crmin').value = '0';
        $('#f-crmax').value = '30';
        apply();
    });
    $$('.mon-table th[data-sort]').forEach((th) => th.addEventListener('click', () => {
        st.dir = st.sort === th.dataset.sort ? -st.dir : 1;
        st.sort = th.dataset.sort;
        apply();
    }));
    $('#mon-rows').addEventListener('click', (e) => {
        const tr = e.target.closest('tr[data-i]');
        if (tr) pick(st.shown[Number(tr.dataset.i)]);
    });
    $('#btn-more').addEventListener('click', () => { st.limit += PAGE; draw(); });
    // ↑/↓ step through the list (when not typing in a box other than search).
    document.addEventListener('keydown', (e) => {
        if (!['ArrowDown', 'ArrowUp'].includes(e.key) || (e.target.matches('input, select, textarea') && e.target.id !== 'f-q')) return;
        const i = st.shown.findIndex((m) => m.k === st.pick?.k);
        const j = Math.max(0, Math.min(st.shown.length - 1, i + (e.key === 'ArrowDown' ? 1 : -1)));
        if (j === i || !st.shown[j]) return;
        e.preventDefault();
        if (j >= st.limit) { st.limit += PAGE; draw(); }
        pick(st.shown[j], { scroll: true });
    });
    window.addEventListener('beforeunload', (e) => { if (st.draft) { e.preventDefault(); e.returnValue = ''; } });

    async function load(again = false) {
        try {
            const r = await api('list');
            st.all = r.monsters;
            st.library = r.library;
            st.admin = r.admin;
            st.envs = r.envs;
            st.envLabel = Object.fromEntries(r.envs.map((e) => [e.id, e.label]));
            if (!again) {
                fillSelects();
                loadFilters();
            } else if (st.pick) {
                st.pick = st.all.find((m) => m.k === st.pick.k) || st.pick;
            }
            apply();
        } catch (e) {
            $('#mon-count').textContent = e.message;
        }
    }

    (async () => {
        await load();
        const want = new URLSearchParams(location.search).get('m');
        const m = want && st.all.find((x) => x.k === want);
        if (m) {
            const i = st.shown.indexOf(m);
            if (i >= st.limit) { st.limit = i + PAGE; draw(); }
            pick(m, { scroll: true });
        }
        fillStatus();
    })();
})();
