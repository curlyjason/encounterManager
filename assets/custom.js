/*
 * Custom monsters page (custom.php). Talks to custom_api.php, which passes requests on to the shared library.
 * The stat block Markdown is what gets saved; the form is a way to write it (its answers are kept too,
 * so editing a form-made monster reopens the form).
 */
(() => {
    const $ = (s, el = document) => el.querySelector(s);
    const $$ = (s, el = document) => [...el.querySelectorAll(s)];
    const esc = (s) => String(s ?? '').replace(/[&<>"']/g, (c) => ({ '&': '&amp;', '<': '&lt;', '>': '&gt;', '"': '&quot;', "'": '&#39;' }[c]));

    async function api(action, body = {}) {
        const res = await fetch('custom_api.php', {
            method: 'POST', headers: { 'Content-Type': 'application/json' }, body: JSON.stringify({ action, ...body }),
        });
        const data = await res.json().catch(() => ({ error: `Server error (${res.status})` }));
        if (!res.ok || data.error) throw new Error(data.error || `HTTP ${res.status}`);
        return data;
    }
    function show(el, msg, good) {
        el.hidden = !msg;
        el.className = 'result ' + (good ? 'good' : 'bad');
        el.innerHTML = msg || '';
    }

    // ---- 5e numbers ----------------------------------------------------------------------
    const CRS = ['0', '1/8', '1/4', '1/2', ...Array.from({ length: 30 }, (_, i) => String(i + 1))];
    const XP = { 0: 10, '1/8': 25, '1/4': 50, '1/2': 100, 1: 200, 2: 450, 3: 700, 4: 1100, 5: 1800, 6: 2300, 7: 2900, 8: 3900,
        9: 5000, 10: 5900, 11: 7200, 12: 8400, 13: 10000, 14: 11500, 15: 13000, 16: 15000, 17: 18000, 18: 20000, 19: 22000,
        20: 25000, 21: 33000, 22: 41000, 23: 50000, 24: 62000, 25: 75000, 26: 90000, 27: 105000, 28: 120000, 29: 135000, 30: 155000 };
    const crNum = (cr) => (String(cr).includes('/') ? Number(cr.split('/')[0]) / Number(cr.split('/')[1]) : Number(cr));
    const pb = (cr) => { const n = crNum(cr); return n < 5 ? 2 : Math.min(9, 2 + Math.ceil((n - 4) / 4)); };
    const mod = (score) => Math.floor((Number(score) - 10) / 2);
    const sign = (n) => (n >= 0 ? '+' : '−') + Math.abs(n);
    const SIZES = ['Tiny', 'Small', 'Medium', 'Large', 'Huge', 'Gargantuan', 'Medium or Small'];
    const TYPES = ['Aberration', 'Beast', 'Celestial', 'Construct', 'Dragon', 'Elemental', 'Fey', 'Fiend', 'Giant',
        'Humanoid', 'Monstrosity', 'Ooze', 'Plant', 'Undead'];
    const ABIL = ['str', 'dex', 'con', 'int', 'wis', 'cha'];
    const typeIcon = (t) => {
        const k = TYPES.find((x) => new RegExp(`\\b${x}`, 'i').test(t || ''));
        return /swarm/i.test(t || '') ? 'assets/types/swarm.svg' : `assets/types/${k ? k.toLowerCase() : 'unknown'}.svg`;
    };
    // Repeating sections, in stat block order.
    const SECTIONS = [['traits', 'Traits'], ['actions', 'Actions'], ['bonus', 'Bonus Actions'], ['reactions', 'Reactions'],
        ['legendary', 'Legendary Actions']];

    const blank = () => ({
        name: '', size: 'Medium', type: 'Humanoid', tags: '', alignment: 'Neutral',
        ac: 12, acNote: '', hp: 22, hpFormula: '', speed: '30 ft.', initiative: '', cr: '1', source: 'Homebrew',
        abilities: { str: 10, dex: 10, con: 10, int: 10, wis: 10, cha: 10 },
        saves: { str: false, dex: false, con: false, int: false, wis: false, cha: false },
        skills: '', vulnerabilities: '', resistances: '', immunities: '', gear: '', senses: '', languages: '',
        traits: [], actions: [{ name: 'Multiattack', text: '' }], bonus: [], reactions: [], legendaryIntro: '', legendary: [],
        description: '',
    });

    // ---- Form → Markdown (2024 stat block style, the same as the 5e Artisanal Database's 2024 monsters) ----
    function toMarkdown(f) {
        const L = [];
        const line = (label, v) => { if (String(v ?? '').trim()) L.push(`- **${label}:** ${String(v).trim()}`); };
        L.push(`# ${f.name.trim() || 'Unnamed monster'}`, '');
        const kind = `${f.size} ${f.type}${f.tags.trim() ? ` (${f.tags.trim()})` : ''}`;
        L.push(`*${kind}${f.alignment.trim() ? `, ${f.alignment.trim()}` : ''}*`, '');
        line('Armor Class', `${f.ac}${f.acNote.trim() ? ` (${f.acNote.trim()})` : ''}`);
        line('Hit Points', `${f.hp}${f.hpFormula.trim() ? ` (${f.hpFormula.trim()})` : ''}`);
        line('Speed', f.speed);
        const init = f.initiative === '' || f.initiative == null ? mod(f.abilities.dex) : Number(f.initiative);
        line('Initiative', `${sign(init)} (${10 + init})`);
        line('Source', f.source);
        L.push('', '|STAT|SCORE|MOD|SAVE|', '| --- | --- | --- | ---- |');
        const p = pb(f.cr);
        for (const a of ABIL) {
            const m = mod(f.abilities[a]);
            L.push(`| ${a.toUpperCase()} | ${f.abilities[a]} | ${sign(m)} | ${sign(m + (f.saves[a] ? p : 0))} |`);
        }
        L.push('');
        line('Skills', f.skills);
        line('Vulnerabilities', f.vulnerabilities);
        line('Resistances', f.resistances);
        line('Immunities', f.immunities);
        line('Gear', f.gear);
        // Passive Perception: 10 + Perception skill if listed, else 10 + WIS.
        const perc = /perception\s*([+−-]\s*\d+)/i.exec(f.skills);
        const passive = 10 + (perc ? Number(perc[1].replace(/[−\s]/g, (c) => (c === '−' ? '-' : ''))) : mod(f.abilities.wis));
        const senses = f.senses.trim();
        line('Senses', /passive/i.test(senses) ? senses : `${senses ? `${senses}; ` : ''}Passive Perception ${passive}`);
        line('Languages', f.languages.trim() || 'None');
        L.push(`- **CR** ${f.cr} (XP ${XP[f.cr].toLocaleString('en-US')}; PB +${p})`);
        for (const [k, title] of SECTIONS) {
            const items = f[k].filter((x) => x.name.trim() || x.text.trim());
            if (!items.length && !(k === 'legendary' && f.legendaryIntro.trim())) continue;
            L.push('', `## ${title}`, '');
            if (k === 'legendary' && f.legendaryIntro.trim()) L.push(f.legendaryIntro.trim(), '');
            for (const it of items) {
                const n = it.name.trim().replace(/\.$/, '');
                L.push(`${n ? `***${n}.*** ` : ''}${it.text.trim()}`, '');
            }
            if (L[L.length - 1] === '') L.pop();
        }
        if (f.description.trim()) L.push('', '---', '', f.description.trim());
        return L.join('\n') + '\n';
    }

    // ---- The form ------------------------------------------------------------------------
    const field = (label, inner, note = '') => `<label class="cm-field"><span>${label}${note ? ` <span class="muted">${note}</span>` : ''}</span>${inner}</label>`;
    const input = (name, v, attrs = '') => `<input name="${name}" value="${esc(v)}" ${attrs}>`;
    const select = (name, opts, v) => `<select name="${name}">${opts.map((o) => `<option ${o === v ? 'selected' : ''}>${esc(o)}</option>`).join('')}</select>`;

    function sectionHtml(k, title, items) {
        return `<fieldset class="cm-section" data-section="${k}"><legend>${title}</legend>
            ${k === 'legendary' ? field('Introduction', `<textarea name="legendaryIntro" rows="2" placeholder="Legendary Action Uses: 3. Immediately after another creature’s turn, the monster can expend a use to take one of the following actions…">${esc(st.f.legendaryIntro)}</textarea>`, '(optional)') : ''}
            <div class="cm-items">${items.map((it, i) => itemHtml(k, it, i)).join('')}</div>
            <button type="button" class="linkish" data-add="${k}">+ Add ${title.replace(/s$/, '').toLowerCase()}</button></fieldset>`;
    }
    function itemHtml(k, it, i) {
        return `<div class="cm-item" data-i="${i}">
            <input data-k="${k}" data-i="${i}" data-f="name" value="${esc(it.name)}" placeholder="Name, e.g. Bite (Recharge 5–6)">
            <textarea data-k="${k}" data-i="${i}" data-f="text" rows="2" placeholder="What it does: *Melee Attack Roll:* +5, reach 5 ft. *Hit:* 7 (1d8 + 3) Piercing damage.">${esc(it.text)}</textarea>
            <span class="cm-item-btns"><button type="button" data-move="-1" title="Move up" aria-label="Move up">↑</button><button type="button" data-move="1" title="Move down" aria-label="Move down">↓</button><button type="button" data-del title="Remove" aria-label="Remove">✕</button></span>
        </div>`;
    }

    function renderForm() {
        const f = st.f;
        $('#cm-form').innerHTML = `
            <div class="cm-grid">
                ${field('Name', input('name', f.name, 'required maxlength="80" placeholder="Goblin Boss"'))}
                ${field('Source', input('source', f.source, 'maxlength="80"'), '(book or campaign)')}
                ${field('Size', select('size', SIZES, f.size))}
                ${field('Type', select('type', TYPES, f.type))}
                ${field('Tags', input('tags', f.tags, 'placeholder="Goblinoid"'), '(optional)')}
                ${field('Alignment', input('alignment', f.alignment, 'placeholder="Neutral Evil"'))}
                ${field('Armor Class', input('ac', f.ac, 'type="number" min="0" max="40"'))}
                ${field('AC note', input('acNote', f.acNote, 'placeholder="natural armor"'), '(optional)')}
                ${field('Hit Points', input('hp', f.hp, 'type="number" min="1" max="9999"'))}
                ${field('Hit dice', input('hpFormula', f.hpFormula, 'placeholder="7d8 + 14"'), '(optional)')}
                ${field('Speed', input('speed', f.speed, 'placeholder="30 ft., Fly 60 ft."'))}
                ${field('Initiative', input('initiative', f.initiative, 'type="number" min="-10" max="30" placeholder="DEX"'), '(blank: DEX modifier)')}
                ${field('Challenge Rating', select('cr', CRS, f.cr))}
            </div>
            <fieldset class="cm-abil"><legend>Ability scores <span class="muted small">(tick a save the monster is proficient in)</span></legend>
                ${ABIL.map((a) => `<label class="cm-ab"><span>${a.toUpperCase()}</span>
                    <input name="ab-${a}" type="number" min="1" max="30" value="${esc(f.abilities[a])}">
                    <span class="cm-ab-mod muted"></span>
                    <span class="small"><input type="checkbox" name="sv-${a}" ${f.saves[a] ? 'checked' : ''}> save</span></label>`).join('')}
            </fieldset>
            <div class="cm-grid">
                ${field('Skills', input('skills', f.skills, 'placeholder="Perception +4, Stealth +6"'))}
                ${field('Senses', input('senses', f.senses, 'placeholder="Darkvision 60 ft."'), '(Passive Perception is added)')}
                ${field('Resistances', input('resistances', f.resistances, 'placeholder="Cold, Fire"'))}
                ${field('Immunities', input('immunities', f.immunities, 'placeholder="Poison; Poisoned"'))}
                ${field('Vulnerabilities', input('vulnerabilities', f.vulnerabilities))}
                ${field('Languages', input('languages', f.languages, 'placeholder="Common, Goblin"'))}
                ${field('Gear', input('gear', f.gear, 'placeholder="Shortsword, Shield"'), '(optional)')}
            </div>
            ${SECTIONS.map(([k, title]) => sectionHtml(k, title, f[k])).join('')}
            ${field('Description', `<textarea name="description" rows="3" placeholder="Lore, tactics, how to use it…">${esc(f.description)}</textarea>`, '(optional, shown below the stat block)')}`;
        $('#cm-form').querySelectorAll('input, select, textarea').forEach((el) => { el.disabled = st.readOnly; });
        updateMods();
    }
    function updateMods() {
        for (const a of ABIL) {
            const el = $(`[name="ab-${a}"]`)?.parentElement.querySelector('.cm-ab-mod');
            if (el) el.textContent = sign(mod(st.f.abilities[a]));
        }
    }

    function readField(el) {
        const f = st.f;
        if (el.dataset.k) {
            f[el.dataset.k][Number(el.dataset.i)][el.dataset.f] = el.value;
        } else if (el.name?.startsWith('ab-')) {
            f.abilities[el.name.slice(3)] = Math.max(1, Math.min(30, Number(el.value) || 10));
            updateMods();
        } else if (el.name?.startsWith('sv-')) {
            f.saves[el.name.slice(3)] = el.checked;
        } else if (el.name in f) {
            f[el.name] = ['ac', 'hp'].includes(el.name) ? Number(el.value) || 0 : el.value;
        }
    }

    // ---- Editor state --------------------------------------------------------------------
    const st = {
        key: null,        // library key when editing; null for a new monster
        f: blank(),       // form answers
        md: '',           // the Markdown being saved
        detached: false,  // true once the Markdown was edited by hand (the form no longer matches)
        tab: 'form',
        readOnly: false,
        dirty: false,
        list: [],
        me: null,
        parsed: null,     // the library's reading of the Markdown (name, numbers, problems)
    };

    function setTab(t) {
        st.tab = t;
        $$('.cm-tabs button').forEach((b) => { b.classList.toggle('on', b.dataset.tab === t); b.setAttribute('aria-selected', b.dataset.tab === t); });
        $('#cm-form').hidden = t !== 'form';
        $('#cm-md-wrap').hidden = t !== 'md';
        if (t === 'md') $('#cm-md').value = st.md;
        $('#cm-detached').hidden = !st.detached || st.readOnly;
    }

    function fromForm() {
        st.md = toMarkdown(st.f);
        st.detached = false;
        st.dirty = true;
        preview();
    }

    // Preview: numbers from the form when it's in charge; otherwise the library reads them from the Markdown.
    let parseTimer = null;
    function preview() {
        if (!st.detached) {
            const f = st.f;
            const init = f.initiative === '' || f.initiative == null ? mod(f.abilities.dex) : Number(f.initiative);
            st.parsed = { name: f.name.trim() || 'Unnamed monster', type: f.type + (f.tags.trim() ? ` (${f.tags.trim()})` : ''),
                cr: f.cr, ac: f.ac, hp: f.hp, init, legendary: f.legendary.some((x) => x.name || x.text), source: f.source, problems: f.name.trim() ? [] : ['Give it a name'] };
            drawPreview();
            return;
        }
        clearTimeout(parseTimer);
        parseTimer = setTimeout(async () => {
            try {
                const p = await api('parse', { markdown: st.md });
                st.parsed = { ...p, cr: p.cr == null ? null : CRS.find((c) => crNum(c) === p.cr) || String(p.cr) };
            } catch (e) {
                st.parsed = { name: '', problems: [e.message] };
            }
            drawPreview();
        }, 400);
    }
    function drawPreview() {
        const p = st.parsed || {};
        const body = st.md.replace(/^\s*#\s+[^\n]*\n/, ''); // the card shows the name itself
        StatBlock.render($('#cm-preview'), {
            name: p.name || '(no name yet)', type: p.type || '', source: p.source || $('#cm-form [name=source]')?.value || '',
            cr: p.cr ?? null, ac: p.ac ?? null, hp: p.hp ?? null, init: p.init ?? null, legendary: !!p.legendary,
            markdown: body, image: null, origin: 'custom', type_icon: typeIcon(p.type), link: null,
        }, { view: 'tab' });
        const probs = p.problems || [];
        $('#cm-problems').hidden = !probs.length;
        $('#cm-problems').innerHTML = probs.map((x) => `<li>${esc(x)}</li>`).join('');
    }

    function openEditor({ key = null, form = null, markdown = '', private: priv = false, readOnly = false, title = '' } = {}) {
        st.key = key;
        st.readOnly = readOnly;
        st.f = form ? { ...blank(), ...form } : blank();
        st.md = markdown || toMarkdown(st.f);
        st.detached = !form && !!markdown;
        st.dirty = false;
        $('#cm-editor').hidden = false;
        $('#cm-editor-title').textContent = title || (key ? 'Edit monster' : 'New monster');
        $('#cm-private').value = priv ? '1' : '0';
        $('#cm-private').disabled = readOnly;
        $('#btn-save').hidden = readOnly;
        $('#btn-remove').hidden = !key || readOnly;
        $('#cm-readonly').hidden = !readOnly;
        $('#cm-md').readOnly = readOnly;
        show($('#cm-editor-result'), '', true);
        renderForm();
        setTab(st.detached ? 'md' : 'form');
        preview();
        $('#cm-editor').scrollIntoView({ behavior: 'smooth', block: 'start' });
        if (!readOnly && !key) setTimeout(() => $('#cm-form [name=name]')?.focus(), 300);
    }
    function closeEditor() {
        if (st.dirty && !confirm('Close without saving your changes?')) return false;
        $('#cm-editor').hidden = true;
        st.dirty = false;
        history.replaceState(null, '', 'custom.php');
        return true;
    }

    // ---- Form events ---------------------------------------------------------------------
    $('#cm-form').addEventListener('input', (e) => { readField(e.target); fromForm(); });
    $('#cm-form').addEventListener('change', (e) => { readField(e.target); fromForm(); });
    $('#cm-form').addEventListener('click', (e) => {
        const b = e.target.closest('button');
        if (!b || st.readOnly) return;
        if (b.dataset.add) {
            st.f[b.dataset.add].push({ name: '', text: '' });
            renderForm();
            const items = $$(`[data-section="${b.dataset.add}"] .cm-item input`);
            items[items.length - 1]?.focus();
        } else {
            const item = b.closest('.cm-item');
            if (!item) return;
            const k = item.closest('[data-section]').dataset.section;
            const i = Number(item.dataset.i);
            if ('del' in b.dataset) st.f[k].splice(i, 1);
            if (b.dataset.move) {
                const j = i + Number(b.dataset.move);
                if (j < 0 || j >= st.f[k].length) return;
                [st.f[k][i], st.f[k][j]] = [st.f[k][j], st.f[k][i]];
            }
            renderForm();
        }
        fromForm();
    });
    $$('.cm-tabs button').forEach((b) => b.addEventListener('click', () => setTab(b.dataset.tab)));
    $('#cm-md').addEventListener('input', () => {
        st.md = $('#cm-md').value;
        st.detached = true;
        st.dirty = true;
        $('#cm-detached').hidden = false;
        preview();
    });
    $('#btn-reattach').addEventListener('click', () => {
        if (!confirm('Replace the Markdown with what’s in the form? Anything only in the Markdown will be lost.')) return;
        fromForm();
        setTab('form');
    });

    // ---- Save / remove / export ----------------------------------------------------------
    $('#btn-save').addEventListener('click', async () => {
        const btn = $('#btn-save');
        if (!st.parsed?.name) return show($('#cm-editor-result'), 'Give it a name first', false);
        btn.disabled = true;
        btn.textContent = 'Saving…';
        try {
            const r = await api('save', {
                key: st.key, markdown: st.md, private: $('#cm-private').value === '1',
                form: st.detached ? null : st.f,
            });
            st.key = r.monster.key;
            st.dirty = false;
            $('#btn-remove').hidden = false;
            $('#cm-editor-title').textContent = 'Edit monster';
            history.replaceState(null, '', `custom.php?edit=${encodeURIComponent(st.key)}`);
            show($('#cm-editor-result'), `✓ Saved ${esc(r.monster.name)} (CR ${esc(fmtCr(r.monster.cr))}, AC ${esc(r.monster.ac)}, HP ${esc(r.monster.hp)}). `
                + `It's in monster search now${r.monster.private ? ', for you only' : ' for everyone'}.`, true);
            await loadList();
        } catch (e) {
            show($('#cm-editor-result'), esc(e.message), false);
        } finally {
            btn.disabled = false;
            btn.textContent = 'Save to the library';
        }
    });
    $('#btn-cancel').addEventListener('click', closeEditor);
    $('#btn-remove').addEventListener('click', async () => {
        if (!confirm('Remove this monster from the library? Encounters that already use it keep its stat block.')) return;
        try {
            await api('retire', { key: st.key });
            st.dirty = false;
            closeEditor();
            await loadList();
            show($('#cm-list-result'), 'Removed.', true);
        } catch (e) {
            show($('#cm-editor-result'), esc(e.message), false);
        }
    });
    $('#btn-copy').addEventListener('click', () => {
        const name = (st.parsed?.name || 'Monster') + ' (copy)';
        const md = st.md.replace(/^(\s*#\s+).*$/m, `$1${name}`);
        openEditor({ form: st.detached ? null : { ...st.f, name }, markdown: st.detached ? md : '', title: 'New monster (a copy)' });
        st.dirty = true;
    });

    function download(name, text) {
        const a = document.createElement('a');
        a.href = URL.createObjectURL(new Blob([text], { type: 'text/javascript' }));
        a.download = name;
        a.click();
        setTimeout(() => URL.revokeObjectURL(a.href), 1000);
    }
    function asAdbJs(md) {
        return 'window.monsterMarkdown = `\n' + md.replace(/\\/g, '\\\\').replace(/`/g, '\\`').replace(/\$\{/g, '\\${') + '\n`;\n';
    }
    const fileName = (name) => (name || 'monster').toLowerCase().replace(/[^a-z0-9]+/g, '_').replace(/^_|_$/g, '') + '.js';
    $('#btn-export').addEventListener('click', () => download(fileName(st.parsed?.name), asAdbJs(st.md)));

    // ---- The list ------------------------------------------------------------------------
    const fmtCr = (cr) => (cr == null ? '–' : (CRS.find((c) => crNum(c) === Number(cr)) || String(cr)));
    async function loadList() {
        try {
            const r = await api('list');
            st.list = r.monsters;
            st.me = r.me;
            renderList();
        } catch (e) {
            $('#cm-rows').innerHTML = '';
            show($('#cm-list-result'), esc(e.message), false);
        }
    }
    function renderList() {
        const q = $('#cm-filter').value.trim().toLowerCase();
        const rows = st.list.filter((m) => !q || `${m.name} ${m.source} ${m.type}`.toLowerCase().includes(q));
        $('#cm-rows').innerHTML = rows.length ? rows.map((m) => `<tr data-key="${esc(m.key)}">
            <td><a href="statblock.php?ref=${encodeURIComponent(m.ref)}" target="_blank" rel="noopener">${esc(m.name)}</a>${m.legendary ? ' <span class="kind kind-monster">LEG</span>' : ''}</td>
            <td>${esc(m.cr ?? '–')}</td><td>${esc(m.type)}</td><td>${esc(m.source)}</td>
            <td>${m.private ? 'Only you' : (m.mine ? 'Everyone (yours)' : 'Everyone')}</td>
            <td><button data-act="edit">${m.editable ? 'Edit' : 'View'}</button></td></tr>`).join('')
            : `<tr><td colspan="6" class="muted">${st.list.length ? 'Nothing matches.' : 'No custom monsters yet. Make one, or add the files you have.'}</td></tr>`;
    }
    $('#cm-filter').addEventListener('input', renderList);
    $('#cm-rows').addEventListener('click', (e) => {
        const b = e.target.closest('button[data-act]');
        if (b) edit(b.closest('tr').dataset.key);
    });
    async function edit(key) {
        if (!$('#cm-editor').hidden && !closeEditor()) return;
        try {
            const { monster: m } = await api('get', { key });
            openEditor({ key: m.key, form: m.form, markdown: m.markdown, private: !!Number(m.private), readOnly: !m.can_edit,
                title: m.can_edit ? `Edit ${m.name}` : `${m.name}${m.owner_name ? ` · by ${m.owner_name}` : ''}` });
            history.replaceState(null, '', `custom.php?edit=${encodeURIComponent(key)}`);
        } catch (e) {
            show($('#cm-list-result'), esc(e.message), false);
        }
    }
    $('#btn-new').addEventListener('click', () => {
        if (!$('#cm-editor').hidden && !closeEditor()) return;
        openEditor();
    });

    // ---- Add from files ------------------------------------------------------------------
    let files = []; // [{file, markdown, parsed, error}]
    $('#btn-files').addEventListener('click', () => { $('#cm-files').hidden = false; $('#cm-files').scrollIntoView({ behavior: 'smooth' }); });
    $('#btn-files-close').addEventListener('click', () => { $('#cm-files').hidden = true; });

    /** The Markdown in a file: as-is for .md, or the text between the backticks of a 5eADB custom .js file. */
    function markdownFrom(text, name) {
        if (/\.js$/i.test(name) || /^\s*window\.\w+\s*=\s*`/.test(text)) {
            const m = /`([\s\S]*)`\s*;?\s*$/.exec(text);
            if (!m) throw new Error('Not a 5e Artisanal Database custom monster file');
            return m[1].replace(/\\`/g, '`').replace(/\\\$/g, '$').replace(/\\\\/g, '\\').trim();
        }
        return text.trim();
    }
    async function addFiles(list) {
        const picked = [...list].filter((f) => !/custom_monster_index|custom_spells_index/i.test(f.name));
        for (const file of picked) {
            const row = { file: file.name, markdown: '', parsed: null, error: null, on: true };
            try {
                if (file.size > 200_000) throw new Error('Too big for a stat block');
                row.markdown = markdownFrom(await file.text(), file.name);
                row.parsed = await api('parse', { markdown: row.markdown });
                if (!row.parsed.name) throw new Error(row.parsed.problems[0] || 'No name');
                const dupe = st.list.find((m) => m.name.toLowerCase() === row.parsed.name.toLowerCase());
                if (dupe) {
                    row.note = `Already in the library (${dupe.source}${dupe.mine ? ', yours' : ''}): adding makes a second copy`;
                    row.on = false;
                }
            } catch (e) {
                row.error = e.message;
                row.on = false;
            }
            files.push(row);
        }
        renderFiles();
    }
    function renderFiles() {
        $('#cm-file-table').hidden = !files.length;
        $('#cm-file-go').hidden = !files.some((f) => !f.error);
        $('#cm-file-rows').innerHTML = files.map((f, i) => {
            const p = f.parsed || {};
            const warn = f.error || f.note || (p.problems?.length ? p.problems.join('; ') : '');
            return `<tr data-i="${i}" class="${f.error ? 'off' : ''}">
                <td><input type="checkbox" ${f.on ? 'checked' : ''} ${f.error ? 'disabled' : ''} aria-label="Add ${esc(p.name || f.file)}"></td>
                <td>${esc(p.name || '–')}${warn ? `<div class="small ${f.error ? 'bad' : 'muted'}">${esc(warn)}</div>` : ''}</td>
                <td>${esc(fmtCr(p.cr))}</td><td>${esc(p.ac ?? '–')}</td><td>${esc(p.hp ?? '–')}</td><td>${esc(p.type || '')}</td>
                <td class="muted small">${esc(f.file)}</td>
                <td>${f.error ? '' : '<button data-act="open" title="Open it in the editor to check or change it first">Edit first</button>'}</td></tr>`;
        }).join('');
        $('#cm-file-all').checked = files.filter((f) => !f.error).every((f) => f.on);
    }
    const drop = $('.cm-drop');
    drop.addEventListener('dragover', (e) => { e.preventDefault(); drop.classList.add('over'); });
    drop.addEventListener('dragleave', () => drop.classList.remove('over'));
    drop.addEventListener('drop', (e) => { e.preventDefault(); drop.classList.remove('over'); addFiles(e.dataTransfer.files); });
    $('#cm-file-input').addEventListener('change', (e) => { addFiles(e.target.files); e.target.value = ''; });
    $('#cm-file-rows').addEventListener('change', (e) => {
        const tr = e.target.closest('tr');
        if (tr && e.target.type === 'checkbox') files[Number(tr.dataset.i)].on = e.target.checked;
        renderFiles();
    });
    $('#cm-file-all').addEventListener('change', (e) => { files.forEach((f) => { if (!f.error) f.on = e.target.checked; }); renderFiles(); });
    $('#cm-file-rows').addEventListener('click', (e) => {
        const b = e.target.closest('button[data-act=open]');
        if (!b) return;
        const i = Number(b.closest('tr').dataset.i);
        const f = files[i];
        if (!$('#cm-editor').hidden && !closeEditor()) return;
        files.splice(i, 1);
        renderFiles();
        openEditor({ markdown: f.markdown, private: $('#cm-file-private').value === '1', title: `New monster from ${f.file}` });
        st.dirty = true;
    });
    $('#btn-file-add').addEventListener('click', async () => {
        const todo = files.filter((f) => f.on && !f.error);
        if (!todo.length) return show($('#cm-files-result'), 'Tick at least one', false);
        const btn = $('#btn-file-add');
        btn.disabled = true;
        const priv = $('#cm-file-private').value === '1';
        let done = 0;
        const failed = [];
        for (const f of todo) {
            btn.textContent = `Adding ${done + 1} of ${todo.length}…`;
            try {
                await api('save', { markdown: f.markdown, private: priv });
                files.splice(files.indexOf(f), 1);
                done++;
            } catch (e) {
                f.error = e.message;
                f.on = false;
                failed.push(f.parsed?.name || f.file);
            }
        }
        btn.disabled = false;
        btn.textContent = 'Add to the library';
        renderFiles();
        await loadList();
        show($('#cm-files-result'), `✓ Added ${done} monster${done === 1 ? '' : 's'}.${failed.length ? ` Couldn't add: ${esc(failed.join(', '))}.` : ''}`, !failed.length);
    });

    // ---- Read with Claude -----------------------------------------------------------------
    // The library sends the source to Claude (with its owner's API key) and gets the form's answers back.
    const ai = { kind: 'file', file: null, status: null };
    async function loadAiStatus() {
        try {
            ai.status = await api('ai_status');
        } catch {
            ai.status = null;
        }
        const s = ai.status;
        // Members only see the button once it works; admins also see it when it still needs setting up.
        $('#btn-ai').hidden = !(s && (s.enabled || st.me?.role === 'admin'));
        // Older library servers can only read stat blocks, not design monsters.
        $('#btn-ai-create').hidden = $('#btn-ai').hidden || !s.describe;
        $('#cm-ai-tabs [data-ai="describe"]').hidden = !s?.describe;
        aiLeft();
    }
    function aiLeft() {
        const s = ai.status;
        $('#cm-ai-left').textContent = !s?.enabled ? '' : s.limit == null ? 'It uses the library’s Anthropic account.'
            : `It uses the library’s Anthropic account: ${Math.max(0, s.limit - s.used_today)} of your ${s.limit} reads left today.`;
    }
    function aiTab(k) {
        ai.kind = k;
        $$('#cm-ai-tabs button').forEach((b) => { b.classList.toggle('on', b.dataset.ai === k); b.setAttribute('aria-selected', b.dataset.ai === k); });
        $$('.cm-ai-pane').forEach((p) => { p.hidden = p.dataset.pane !== k; });
        const make = k === 'describe';
        $('.cm-ai-hint').hidden = make;
        $('#cm-ai-title').textContent = make ? 'Create a monster with Claude' : 'Read a stat block with Claude';
        $('#cm-ai-intro').textContent = make ? 'Describe the monster you want. Claude designs it and fills in the form for you to check, edit and save.'
            : 'Give Claude a web page, a PDF, a screenshot or the stat block’s text. It fills in the form for you to check and save.';
        $('#btn-ai-go').textContent = make ? 'Create it' : 'Read it';
        $('#cm-ai-busy').textContent = make ? 'Claude is designing it… this can take a minute or two.' : 'Claude is reading… this can take a minute.';
    }
    $('#cm-ai-cr').insertAdjacentHTML('beforeend', CRS.map((c) => `<option>${c}</option>`).join(''));
    $('#cm-ai-tabs').addEventListener('click', (e) => { const b = e.target.closest('button[data-ai]'); if (b) aiTab(b.dataset.ai); });
    $('#btn-ai').addEventListener('click', () => openAi(ai.kind === 'describe' ? 'file' : ai.kind));
    $('#btn-ai-create').addEventListener('click', () => openAi('describe'));
    function openAi(kind) {
        aiTab(kind);
        $('#cm-ai').hidden = false;
        if (!ai.status?.enabled) show($('#cm-ai-result'), esc(ai.status?.why || 'The library didn’t answer.'), false);
        $('#cm-ai').scrollIntoView({ behavior: 'smooth' });
        if (kind === 'describe') $('#cm-ai-describe').focus({ preventScroll: true });
    }
    $('#btn-ai-close').addEventListener('click', () => { $('#cm-ai').hidden = true; });

    function aiPick(file) {
        if (!file) return;
        if (!/^image\/(png|jpeg|gif|webp)$|^application\/pdf$/.test(file.type)) {
            return show($('#cm-ai-result'), 'Claude can read pictures (PNG, JPEG, GIF, WebP) and PDFs.', false);
        }
        ai.file = file;
        aiTab('file');
        show($('#cm-ai-result'), '', true);
        const box = $('#cm-ai-picked');
        box.hidden = false;
        const label = `${esc(file.name || 'Pasted picture')} <span class="muted">(${(file.size / 1048576).toFixed(1)} MB)</span>`;
        box.innerHTML = file.type.startsWith('image/') ? `<img src="${URL.createObjectURL(file)}" alt="">${label}` : `📄 ${label}`;
    }
    const aiDrop = $('.cm-ai-drop');
    aiDrop.addEventListener('dragover', (e) => { e.preventDefault(); aiDrop.classList.add('over'); });
    aiDrop.addEventListener('dragleave', () => aiDrop.classList.remove('over'));
    aiDrop.addEventListener('drop', (e) => { e.preventDefault(); aiDrop.classList.remove('over'); aiPick(e.dataTransfer.files[0]); });
    $('#cm-ai-file').addEventListener('change', (e) => { aiPick(e.target.files[0]); e.target.value = ''; });
    document.addEventListener('paste', (e) => {
        if ($('#cm-ai').hidden) return;
        const img = [...(e.clipboardData?.files || [])].find((f) => f.type.startsWith('image/'));
        if (img) { e.preventDefault(); aiPick(img); }
    });

    /** Big pictures are shrunk (Claude reads up to about 2000 px anyway), which also keeps uploads small. */
    async function aiImage(file) {
        const bmp = await createImageBitmap(file).catch(() => null);
        if (!bmp) return file;
        const scale = Math.min(1, 2000 / Math.max(bmp.width, bmp.height));
        if (scale === 1 && file.size < 1_500_000) return file;
        const c = document.createElement('canvas');
        c.width = Math.round(bmp.width * scale);
        c.height = Math.round(bmp.height * scale);
        const g = c.getContext('2d');
        g.fillStyle = '#fff';
        g.fillRect(0, 0, c.width, c.height);
        g.drawImage(bmp, 0, 0, c.width, c.height);
        return await new Promise((r) => c.toBlob(r, 'image/jpeg', 0.9));
    }
    const base64 = (blob) => new Promise((resolve, reject) => {
        const r = new FileReader();
        r.onload = () => resolve(String(r.result).split(',')[1] || '');
        r.onerror = () => reject(new Error('Couldn’t read the file'));
        r.readAsDataURL(blob);
    });

    /** Claude's answer → the form's answers (with anything odd made safe for the form). */
    function aiForm(m) {
        const f = { ...blank(), ...m };
        f.abilities = { ...blank().abilities, ...(m.abilities || {}) };
        f.saves = { ...blank().saves, ...(m.saves || {}) };
        for (const a of ABIL) f.abilities[a] = Math.min(30, Math.max(1, Number(f.abilities[a]) || 10));
        if (!CRS.includes(String(f.cr))) f.cr = '1';
        if (!SIZES.includes(f.size)) f.size = 'Medium';
        if (!TYPES.includes(f.type)) f.type = 'Monstrosity';
        const init = parseInt(String(f.initiative ?? '').replace(/[−–]/g, '-').replace(/\s/g, ''), 10);
        f.initiative = Number.isNaN(init) ? '' : String(init);
        for (const k of ['traits', 'actions', 'bonus', 'reactions', 'legendary']) {
            f[k] = (Array.isArray(m[k]) ? m[k] : []).map((x) => ({ name: String(x?.name ?? ''), text: String(x?.text ?? '') }));
        }
        for (const k of ['name', 'tags', 'alignment', 'acNote', 'hpFormula', 'speed', 'skills', 'vulnerabilities', 'resistances',
            'immunities', 'gear', 'senses', 'languages', 'legendaryIntro', 'description']) f[k] = String(f[k] ?? '');
        f.ac = Number(f.ac) || 10;
        f.hp = Number(f.hp) || 1;
        f.source = String(f.source || '').trim() || 'Homebrew';
        return f;
    }

    let aiFound = [], aiMade = false;
    function aiOpen(i) {
        if (!$('#cm-editor').hidden && !closeEditor()) return;
        const f = aiFound[i];
        // A copied stat block may be someone else's, so it starts private; a new design is the person's own.
        openEditor({ form: f, private: !aiMade, title: `New monster: ${f.name || 'from Claude'}` });
        st.dirty = true;
        show($('#cm-editor-result'), aiMade
            ? 'Claude designed this. Check the numbers and change anything you like before you save. It’s set to <em>Everyone in the library</em>; switch to <em>Only me</em> to keep it to yourself.'
            : 'Claude filled this in. Check it against the source before you save. It’s set to <em>Only me</em>: share it only if it’s yours or openly licensed.', true);
    }
    $('#cm-ai-rows').addEventListener('click', (e) => {
        const b = e.target.closest('button[data-open]');
        if (b) aiOpen(Number(b.dataset.open));
    });

    $('#btn-ai-go').addEventListener('click', async () => {
        const btn = $('#btn-ai-go');
        const req = { kind: ai.kind, hint: ai.kind === 'describe' ? '' : $('#cm-ai-hint').value.trim() };
        try {
            if (ai.kind === 'file') {
                if (!ai.file) throw new Error('Pick, drop or paste a picture or PDF first.');
                const blob = ai.file.type.startsWith('image/') ? await aiImage(ai.file) : ai.file;
                const max = ai.status?.max_file;
                if (max && blob.size > max) {
                    throw new Error(`That file is ${(blob.size / 1048576).toFixed(1)} MB; this copy of Encounter Manager can send up to ${(max / 1048576).toFixed(1)} MB. Save just the pages you need, or use a screenshot.`);
                }
                req.media_type = blob.type || ai.file.type;
                req.data = await base64(blob);
            } else if (ai.kind === 'url') {
                req.url = $('#cm-ai-url').value.trim();
                if (!/^https?:\/\/\S+$/i.test(req.url)) throw new Error('Enter the page’s address, starting with https://');
            } else if (ai.kind === 'describe') {
                req.text = $('#cm-ai-describe').value.trim();
                req.cr = $('#cm-ai-cr').value;
                if (req.text.length < 5) throw new Error('Describe the monster first.');
            } else {
                req.text = $('#cm-ai-text').value.trim();
                if (!req.text) throw new Error('Paste the stat block’s text first.');
            }
        } catch (e) {
            return show($('#cm-ai-result'), esc(e.message), false);
        }
        btn.disabled = true;
        $('#cm-ai-busy').hidden = false;
        show($('#cm-ai-result'), '', true);
        $('#cm-ai-table').hidden = true;
        try {
            const r = await api('extract', req);
            if (ai.status) { ai.status.used_today = r.used_today; aiLeft(); }
            aiFound = r.monsters.map(aiForm);
            aiMade = req.kind === 'describe';
            const notes = r.notes ? ` <span class="muted">Claude says: ${esc(r.notes)}</span>` : '';
            if (!aiFound.length) {
                show($('#cm-ai-result'), `No stat block found.${notes}`, false);
            } else if (aiFound.length === 1) {
                show($('#cm-ai-result'), `✓ ${aiMade ? 'Created' : 'Read'} ${esc(aiFound[0].name)}. It's open in the editor below.${notes}`, true);
                aiOpen(0);
            } else {
                show($('#cm-ai-result'), `✓ ${aiMade ? 'Created' : 'Found'} ${aiFound.length} monsters. Open each one to check and save it.${notes}`, true);
                $('#cm-ai-rows').innerHTML = aiFound.map((f, i) => `<tr><td>${esc(f.name || '(no name)')}</td><td>${esc(f.cr)}</td>
                    <td>${esc(f.ac)}</td><td>${esc(f.hp)}</td><td>${esc(f.type)}</td><td><button data-open="${i}">Open</button></td></tr>`).join('');
                $('#cm-ai-table').hidden = false;
            }
        } catch (e) {
            show($('#cm-ai-result'), esc(e.message), false);
        } finally {
            btn.disabled = false;
            $('#cm-ai-busy').hidden = true;
        }
    });

    window.addEventListener('beforeunload', (e) => { if (st.dirty) { e.preventDefault(); e.returnValue = ''; } });

    // ---- Start ---------------------------------------------------------------------------
    (async () => {
        await loadList();
        loadAiStatus();
        const q = new URLSearchParams(location.search);
        if (q.get('edit')) edit(q.get('edit'));
        else if (q.has('new')) openEditor();
        else if (q.has('files')) $('#btn-files').click();
    })();
})();
