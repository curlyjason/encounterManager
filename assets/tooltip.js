// Tooltips: anything with a title="" shows it in a quick, styled bubble instead of the browser's slow grey box.
// One bubble for the page, placed above the element (below if there's no room), on hover or keyboard focus.
(() => {
    if (window.EmTip) return;
    const tip = document.createElement('div');
    tip.className = 'em-tip';
    tip.setAttribute('role', 'tooltip');
    tip.id = 'em-tip';
    tip.hidden = true;
    let el = null, timer = 0;

    const target = (node) => node instanceof Element ? node.closest('[title], [data-tip]') : null;

    function text(t) {
        // Move title to data-tip so the browser's own tooltip doesn't show as well.
        if (t.hasAttribute('title')) {
            const v = t.getAttribute('title');
            t.removeAttribute('title');
            if (v) t.dataset.tip = v;
        }
        return t.dataset.tip || '';
    }

    function show(t) {
        const s = text(t);
        if (!s) return;
        if (!tip.isConnected) document.body.appendChild(tip);
        el = t;
        tip.textContent = s;
        tip.hidden = false;
        tip.classList.remove('below');
        t.setAttribute('aria-describedby', 'em-tip');
        const r = t.getBoundingClientRect(), w = tip.offsetWidth, h = tip.offsetHeight, gap = 6;
        let top = r.top - h - gap;
        if (top < 4) { top = r.bottom + gap; tip.classList.add('below'); }
        const left = Math.max(4, Math.min(innerWidth - w - 4, r.left + r.width / 2 - w / 2));
        tip.style.top = `${top + scrollY}px`;
        tip.style.left = `${left + scrollX}px`;
    }

    function hide() {
        clearTimeout(timer);
        if (el) el.removeAttribute('aria-describedby');
        el = null;
        tip.hidden = true;
    }

    document.addEventListener('pointerover', (e) => {
        if (e.pointerType === 'touch') return;
        const t = target(e.target);
        if (t === el) return;
        hide();
        if (!t) return;
        text(t); // drop the native title straight away
        timer = setTimeout(() => show(t), 250);
    });
    document.addEventListener('pointerout', (e) => {
        if (el || timer) {
            const to = target(e.relatedTarget);
            const from = target(e.target);
            if (to !== from) hide();
        }
    });
    document.addEventListener('focusin', (e) => {
        const t = target(e.target);
        if (t && t === e.target && t.matches(':focus-visible')) { hide(); show(t); }
    });
    document.addEventListener('focusout', hide);
    document.addEventListener('pointerdown', hide);
    document.addEventListener('keydown', (e) => { if (e.key === 'Escape') hide(); });
    addEventListener('scroll', hide, { passive: true, capture: true });

    window.EmTip = { hide };
})();
