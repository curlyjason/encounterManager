// Monsters → Browse: every monster with filters; the picked one's stat block and environments in the sidebar.
(() => {
    const $ = (s, el = document) => el.querySelector(s);
    const $$ = (s, el = document) => [...el.querySelectorAll(s)];
    const esc = (s) => String(s ?? '').replace(/[&<>"']/g, (c) => ({ '&': '&amp;', '<': '&lt;', '>': '&gt;', '"': '&quot;', "'": '&#39;' }[c]));
    const CHUNK = 120; // rows added at a time as you scroll
    const collate = new Intl.Collator(undefined, { sensitivity: 'base', numeric: true }).compare;
    const CRS = [0, 0.125, 0.25, 0.5, ...Array.from({ length: 30 }, (_, i) => i + 1)];
    const crText = (cr) => cr == null ? '—' : ({ 0.125: '1/8', 0.25: '1/4', 0.5: '1/2' }[cr] || String(cr));
    // What each environment covers, for tooltips (the server's short hints are the fallback).
    const ENV_TIPS = {
        arctic: 'Ice, snow and frozen seas', coastal: 'Shores, cliffs, islands and reefs', desert: 'Sand, badlands and dry wastes',
        forest: 'Woods and forests', grassland: 'Plains, prairies, farmland and steppes', hill: 'Hills, moors and downs',
        jungle: 'Rainforests and tropical jungle', mountain: 'Mountains, peaks and high passes', swamp: 'Marshes, bogs and wetlands',
        underdark: 'Caves and the deep world underground', underwater: 'Under the sea, lakes and rivers', urban: 'Towns, cities and sewers',
        ruins: 'Ruins, dungeons, tombs and temples', planar: 'Other planes of existence',
        any: 'Found almost anywhere: shows up under every environment',
    };
    const SOURCE_SAYS = { srd: 'from the SRD', name: 'copied from the SRD monster of the same name', claude: 'suggested by Claude' };

    async function api(action, data = {}) {
        const res = await fetch('monsters_api.php', {
            method: 'POST', headers: { 'Content-Type': 'application/json' }, body: JSON.stringify({ action, ...data }),
        });
        const json = await res.json().catch(() => ({ error: `Server error (${res.status})` }));
        if (!res.ok || json.error) throw new Error(json.error || 'Something went wrong');
        return json;
    }

    const st = { all: [], sorted: [], shown: [], rendered: 0, sort: 'n', dir: 1, envs: [], envLabel: {}, envHint: {}, library: false, admin: false,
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

    /** Keep a sorted copy of every monster, so filtering never has to sort again. */
    function sortAll() {
        const k = st.sort, d = st.dir;
        const num = k === 'cr';
        st.sorted = st.all.slice().sort((a, b) => (num ? ((a.cr ?? -1) - (b.cr ?? -1)) : collate(a[k] || '', b[k] || '')) * d
            || collate(a.n, b.n));
        $$('.mon-table th[data-sort]').forEach((th) => {
            th.classList.toggle('sorted', th.dataset.sort === k);
            th.dataset.dir = th.dataset.sort === k ? (d > 0 ? '▲' : '▼') : '';
        });
    }

    function apply() {
        const q = fval('q').trim().toLowerCase();
        const a = Number(fval('crmin')), b = Number(fval('crmax'));
        const lo = Math.min(a, b), hi = Math.max(a, b), allCr = lo === 0 && hi === 30;
        const [type, env, src] = [fval('type'), fval('env'), fval('src')];
        const [leg, art, custom] = [fval('leg'), fval('art'), fval('custom')];
        st.shown = st.sorted.filter((m) => {
            if (q && !m._n.includes(q)) return false;
            if (!allCr && m.cr != null && (m.cr < lo || m.cr > hi)) return false;
            if (type && m.t !== type) return false;
            if (src && m.s !== src) return false;
            // "Any" monsters turn up wherever you look.
            if (env && (env === '-' ? m.e.length : !m.e.includes(env) && !m.e.includes('any'))) return false;
            if (leg && !m.l) return false;
            if (art && !m.a) return false;
            if (custom && !m.c) return false;
            return true;
        });
        saveFilters();
        draw();
    }

    function chips(ids) {
        return ids.map((id) => `<span class="mon-chip" title="${esc(st.envHint[id] || '')}">${esc(st.envLabel[id] || id)}</span>`).join('');
    }

    /** A monster's row, built once and reused (cleared when its environments change). */
    function rowHtml(m, i) {
        if (!m._html) {
            const showEnv = st.library && st.envs.length;
            m._html = `<td>${esc(m.n)}${m.l ? ' <span class="mon-tag" title="Legendary: has legendary actions">L</span>' : ''}${m.a ? ' <span class="mon-art" title="Has a picture">🖼</span>' : ''}</td>`
                + `<td>${crText(m.cr)}</td><td>${esc(m.t)}</td>`
                + (showEnv ? `<td class="mon-env-col">${chips(m.e)}</td>` : '')
                + `<td class="muted small">${esc(m.s)}</td></tr>`;
        }
        return `<tr data-i="${i}"${st.pick?.k === m.k ? ' class="on"' : ''}>${m._html}`;
    }

    /** Start the list again from the top (after a filter or sort change). */
    function draw() {
        const n = st.shown.length;
        $('#mon-count').textContent = `${n.toLocaleString()} of ${st.all.length.toLocaleString()} monsters`;
        st.rendered = 0;
        $('#mon-rows').innerHTML = n ? '' : '<tr><td colspan="5" class="muted">No monsters match.</td></tr>';
        $('#mon-more').hidden = true;
        more();
    }

    /** Add the next rows (at least up to row upTo), then keep going while the end of the list is near the screen. */
    function more(upTo = 0) {
        const n = st.shown.length;
        if (st.rendered >= n) return;
        const end = Math.min(n, Math.max(st.rendered + CHUNK, upTo + 1));
        let html = '';
        for (let i = st.rendered; i < end; i++) html += rowHtml(st.shown[i], i);
        $('#mon-rows').insertAdjacentHTML('beforeend', html);
        st.rendered = end;
        $('#mon-more').hidden = end >= n;
        requestAnimationFrame(nearEnd);
    }
    function nearEnd() {
        const el = $('#mon-more');
        if (!el.hidden && el.getBoundingClientRect().top < innerHeight + 900) more();
    }
    new IntersectionObserver((es) => { if (es.some((e) => e.isIntersecting)) more(); }, { rootMargin: '0px 0px 900px 0px' })
        .observe($('#mon-more'));

    // ---- The sidebar --------------------------------------------------------------------------
    async function pick(m, { scroll = false } = {}) {
        if (st.draft && !confirm('Leave without saving the environments you changed?')) return;
        st.pick = m;
        st.draft = null;
        $('#mon-rows tr.on')?.classList.remove('on');
        const idx = st.shown.indexOf(m);
        if (idx >= st.rendered) more(idx);
        const row = idx < 0 ? null : $(`#mon-rows tr[data-i="${idx}"]`);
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
            aria-pressed="${on.includes(e.id)}" title="${esc(st.envHint[e.id] ? st.envHint[e.id] + '. ' : '')}Click to ${on.includes(e.id) ? 'remove' : 'add'}">${esc(e.label)}</button>`).join('');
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
                <button class="linkish small" data-restore="${i}" title="Save this set again, for everyone in the library">Put back</button></li>`).join('');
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
            m._html = null;
            st.draft = null;
            drawEnvBox();
            const idx = st.shown.indexOf(m);
            const tr = idx < 0 ? null : $(`#mon-rows tr[data-i="${idx}"]`);
            if (tr) tr.outerHTML = rowHtml(m, idx);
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
        sortAll();
        apply();
    }));
    $('#mon-rows').addEventListener('click', (e) => {
        const tr = e.target.closest('tr[data-i]');
        if (tr) pick(st.shown[Number(tr.dataset.i)]);
    });
    // ↑/↓ step through the list (when not typing in a box other than search).
    document.addEventListener('keydown', (e) => {
        if (!['ArrowDown', 'ArrowUp'].includes(e.key) || (e.target.matches('input, select, textarea') && e.target.id !== 'f-q')) return;
        const i = st.shown.findIndex((m) => m.k === st.pick?.k);
        const j = Math.max(0, Math.min(st.shown.length - 1, i + (e.key === 'ArrowDown' ? 1 : -1)));
        if (j === i || !st.shown[j]) return;
        e.preventDefault();
        pick(st.shown[j], { scroll: true });
    });
    window.addEventListener('beforeunload', (e) => { if (st.draft) { e.preventDefault(); e.returnValue = ''; } });

    async function load(again = false) {
        try {
            const r = await api('list');
            st.all = r.monsters;
            for (const m of st.all) m._n = m.n.toLowerCase();
            st.library = r.library;
            st.admin = r.admin;
            st.envs = r.envs;
            st.envLabel = Object.fromEntries(r.envs.map((e) => [e.id, e.label]));
            st.envHint = Object.fromEntries(r.envs.map((e) => [e.id, ENV_TIPS[e.id] || e.hint || '']));
            if (!again) {
                fillSelects();
                loadFilters();
            } else if (st.pick) {
                st.pick = st.all.find((m) => m.k === st.pick.k) || st.pick;
            }
            sortAll();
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
            pick(m, { scroll: true });
        }
        fillStatus();
    })();
})();
