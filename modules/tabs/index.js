// Astucia Wiki — Copyright (C) 2026 Mads Rotwitt
// Free software under the GNU GPL v3 or later. See LICENSE for the full notice,
// or <https://www.gnu.org/licenses/>. Distributed WITHOUT ANY WARRANTY.
/**
 * Editor-style page tabs.
 *
 * The feature was inspired by the tabs in Kai-Syuan Tseng's plugin bundle
 * (https://github.com/kaisyuan-tseng/astucia-wiki-plugins) — the behaviour it demonstrates
 * (preview slot, unsaved-work handling, close others/right) is the specification this was
 * written against. The implementation is independent: that bundle caches each tab's rendered
 * DOM, whereas this keeps only identity plus a resume record and re-renders through loadPage
 * (see below for why).
 *
 * A tab stores only *identity* plus a small resume record —
 * `{ path, id, tags, type, title, isPreview, scrollTop, draft }`. Switching tabs
 * re-renders through the ordinary `loadPage()` path and then re-applies that record.
 * Nothing here caches rendered DOM, which is the whole point: every content type
 * (including ones added later) works without a per-type restore branch, no list of
 * container/button ids has to be kept in step with the rest of the app, and event
 * handlers are live by construction rather than needing to be re-bound.
 *
 * This module does not *mediate* page opens. `loadPage()` is already the single
 * funnel all ~20 of its call sites go through, so page_view calls two hooks
 * (registered here via `setTabHooks`) and the tab bar follows along:
 *
 *   beforeLoad(nextPath) → snapshot the outgoing tab. Returns true when that page's
 *       unsaved work is safely held as a draft, which lets loadPage skip its discard
 *       prompt (switching tabs should not interrogate the user).
 *   afterLoad(detail)    → create/activate the tab for the page just rendered.
 *
 * Tabs are per space and kept in memory, so leaving a space and coming back restores
 * that workspace. The tab *list* is persisted in localStorage; drafts are not (see
 * `persist`).
 *
 * Deliberate v1 limits, each chosen so nothing can be silently lost:
 *   - Drafts are kept for the classic Markdown editor only. A dirty inline-mode or
 *     `.json` page still gets loadPage's discard prompt, exactly as it does today,
 *     because reconstructing those editors from text is a separate job.
 *   - Scroll position is restored for Markdown pages. Lists, chats and search
 *     results open at the top, which is what opening them fresh does anyway.
 */
import { loadPage, showBlankPage, setTabHooks } from '../page_view/index.js';
import { state } from '../core/state.js';
import { confirmModal } from '../core/utils.js';
import { icons } from '../core/icons.js';
import { t } from '../i18n/index.js';

const BAR_ID       = 'wiki-tabs';
const STORE_PREFIX = 'wikiTabs:';
const MAX_PERSIST  = 30;     // cap the restored list; a runaway session shouldn't slow boot

// space → { tabs: Tab[], activeIdx: number }
const _workspaces = new Map();
// Set while we are driving loadPage ourselves, so afterLoad knows this is an
// activation (the tab already exists) rather than a fresh open from elsewhere.
let _resuming = null;

const EXT_RE = /\.(md|drawio|list|chat|search|json)$/;

const typeForPath = (path) => {
    if (!path) return null;
    if (path.endsWith('.drawio')) return 'diagram';
    if (path.endsWith('.list'))   return 'list';
    if (path.endsWith('.chat'))   return 'chat';
    if (path.endsWith('.search')) return 'search';
    if (path.endsWith('.json'))   return 'json';
    return 'md';
};

const titleForPath = (path) =>
    path ? (path.split('/').filter(Boolean).pop() || '').replace(EXT_RE, '') : '';

const iconForType = (type) => ({
    diagram: icons.diagram, list: icons.list, chat: icons.chat,
    search:  icons.search,  json: icons.json,
}[type] || icons.file);

// ── workspace helpers ────────────────────────────────────────────────────────

const ws = () => {
    const space = state.currentSpace || '';
    if (!_workspaces.has(space)) _workspaces.set(space, { tabs: [], activeIdx: -1 });
    return _workspaces.get(space);
};

const activeTab = () => {
    const w = ws();
    return w.tabs[w.activeIdx] || null;
};

const findIdx = (path) => ws().tabs.findIndex(tb => tb.path === path);

const makeTab = (path, id, tags, isPreview) => ({
    path: path || null,
    id: id ?? null,
    tags: tags || [],
    type: typeForPath(path),
    title: titleForPath(path),
    isPreview: !!isPreview,
    scrollTop: 0,
    draft: null,
});

// ── snapshot / resume ────────────────────────────────────────────────────────

// Only Markdown read-mode scroll is worth restoring: loadPage deliberately starts
// lists, chats and search results at the top, so "restoring" those would differ
// from opening them normally.
const scrollEl = (type) => (type === 'md' ? document.getElementById('viewer-content') : null);

/**
 * Capture the outgoing tab's resume record.
 *
 * Returns true when it is safe for loadPage to skip its discard prompt — i.e. either
 * there is no unsaved work, or the unsaved work is now held in `tab.draft` and will
 * be put back when the user returns to this tab.
 */
const snapshotOutgoing = (nextPath) => {
    const tab = activeTab();
    // A reload of the same page (git revert, a watcher-driven refresh) is not a tab
    // switch: there is no other tab to hold the draft, so let the normal prompt run.
    if (!tab || !tab.path || tab.path === nextPath) return false;

    const sc = scrollEl(tab.type);
    if (sc) tab.scrollTop = sc.scrollTop;

    if (!state.hasUnsavedChanges) { tab.draft = null; return true; }

    const editor = document.getElementById('editor-container');
    const canDraft = state.isEditing && state.editMode !== 'inline'
                     && state.currentPageType === 'md' && editor;
    if (!canDraft) {
        // Dirty inline/json page: we cannot reconstruct it, so fall through to
        // loadPage's prompt. Clear any older draft so a discarded edit cannot
        // reappear later.
        tab.draft = null;
        return false;
    }

    tab.draft = {
        text:     editor.value,
        selStart: editor.selectionStart ?? 0,
        selEnd:   editor.selectionEnd ?? 0,
        // The rev the edit started from. Coming back reloads the page, which hands out the
        // *current* rev — restoring the draft under that would let it overwrite whatever
        // changed while the tab was in the background, without a conflict.
        rev:      state.currentPageRev,
    };
    // An edited page is no longer a throwaway peek.
    tab.isPreview = false;
    return true;
};

const resumeTab = async (tab) => {
    if (tab.draft) {
        const { setEditingMode } = await import('../page_edit/index.js');
        await setEditingMode(true, { silent: true });
        const editor = document.getElementById('editor-container');
        if (editor) {
            editor.value = tab.draft.text;
            try {
                editor.selectionStart = tab.draft.selStart;
                editor.selectionEnd   = tab.draft.selEnd;
            } catch { /* value shorter than the stored offsets */ }
        }
        state.hasUnsavedChanges = true;
        if (tab.draft.rev) state.currentPageRev = tab.draft.rev;
        const saveBtn = document.getElementById('save-btn');
        if (saveBtn) saveBtn.disabled = false;
        // The draft has been handed back to the editor, so the editor owns it again.
        // Keeping a copy here would outlive the edit and leave the tab marked unsaved
        // even after a save; leaving this tab re-captures it from the editor anyway.
        tab.draft = null;
        render();
        return;
    }
    if (!tab.scrollTop) return;
    const sc = scrollEl(tab.type);
    // The freshly rendered content has no layout yet, so scrollTop would be clamped
    // to 0 if set in this tick.
    if (sc) requestAnimationFrame(() => requestAnimationFrame(() => { sc.scrollTop = tab.scrollTop; }));
};

// ── persistence ──────────────────────────────────────────────────────────────

// The list only — never drafts. Unsaved text in localStorage would outlive the
// session that produced it and could be restored over a file edited since.
const persist = () => {
    const w = ws();
    const payload = {
        activeIdx: w.activeIdx,
        tabs: w.tabs.filter(tb => tb.path).slice(0, MAX_PERSIST)
            .map(tb => ({ path: tb.path, id: tb.id, tags: tb.tags, isPreview: tb.isPreview })),
    };
    try {
        localStorage.setItem(STORE_PREFIX + (state.currentSpace || ''), JSON.stringify(payload));
    } catch { /* private mode or quota — tabs simply don't persist */ }
};

const flattenTree = (items, out = new Set()) => {
    for (const item of items || []) {
        if (item.path) out.add(item.path);
        if (item.children) flattenTree(item.children, out);
    }
    return out;
};

// Restore the persisted list, dropping anything that no longer exists on disk —
// otherwise a deleted page leaves a tab that renders nothing when clicked.
const restore = () => {
    const w = ws();
    if (w.tabs.length) return;          // already populated this session
    let saved = null;
    try {
        saved = JSON.parse(localStorage.getItem(STORE_PREFIX + (state.currentSpace || '')) || 'null');
    } catch { saved = null; }
    if (!saved || !Array.isArray(saved.tabs)) return;

    const known = flattenTree(state.fullFileTree);
    const live  = saved.tabs.filter(tb => tb.path && known.has(tb.path));
    if (!live.length) return;

    w.tabs = live.map(tb => makeTab(tb.path, tb.id, tb.tags, tb.isPreview));
    w.activeIdx = Math.min(Math.max(saved.activeIdx ?? 0, 0), w.tabs.length - 1);
};

/**
 * The tab the browser was last on, for script.js to open instead of the start page.
 * Returns null when there is nothing to resume.
 */
export const resumeTarget = () => {
    const tab = activeTab();
    return tab && tab.path ? { path: tab.path, id: tab.id, tags: tab.tags } : null;
};

// ── rendering ────────────────────────────────────────────────────────────────

const ensureBar = () => {
    let bar = document.getElementById(BAR_ID);
    if (bar) return bar;
    bar = document.createElement('div');
    bar.id = BAR_ID;
    bar.className = 'wiki-tabs';
    // Above the page header: tabs choose which page the header describes, so they
    // sit one level up from it.
    document.querySelector('.main-content')?.insertAdjacentElement('afterbegin', bar);
    bar.addEventListener('contextmenu', onBarContextMenu);
    return bar;
};

// Two tabs can hold the same filename in different folders — show the parent folder
// on both so they can be told apart.
const labelFor = (tab, all) => {
    const base = tab.title;
    if (!all.some(other => other !== tab && other.title === base)) return base;
    const parts = tab.path.split('/').filter(Boolean);
    parts.pop();
    return parts.length ? `${parts[parts.length - 1]} / ${base}` : base;
};

// Longest label a tab shows. Beyond it the *end* is kept and the front replaced with an
// ellipsis: the filename is the part you are looking for, and it sits at the end once a
// parent folder has been prepended for disambiguation. The full relative path is always on
// the tab's tooltip, so nothing is actually lost.
const MAX_LABEL = 20;
const shorten = (label) => (label.length > MAX_LABEL ? '…' + label.slice(-MAX_LABEL) : label);

const render = () => {
    const bar = ensureBar();
    const w = ws();
    bar.classList.toggle('hidden', w.tabs.length === 0);
    bar.innerHTML = '';

    const strip = document.createElement('div');
    strip.className = 'wiki-tabs-strip';
    bar.appendChild(strip);

    w.tabs.forEach((tab, idx) => {
        const dirty = idx === w.activeIdx && state.hasUnsavedChanges;
        const el = document.createElement('div');
        el.className = 'wiki-tab'
            + (idx === w.activeIdx ? ' active' : '')
            + (tab.isPreview ? ' preview' : '')
            + (dirty || tab.draft ? ' dirty' : '');
        el.draggable = true;
        el.dataset.idx = String(idx);
        el.title = tab.path;          // the tooltip is where the full path lives

        const icon = document.createElement('span');
        icon.className = 'wiki-tab-icon';
        icon.innerHTML = tab.path ? iconForType(tab.type) : icons.file;
        el.appendChild(icon);

        const name = document.createElement('span');
        name.className = 'wiki-tab-name';
        name.textContent = shorten(labelFor(tab, w.tabs));
        el.appendChild(name);

        const close = document.createElement('button');
        close.className = 'wiki-tab-close';
        close.type = 'button';
        close.title = t('tabs.close');
        close.setAttribute('aria-label', t('tabs.close'));
        // Both glyphs are always present; CSS shows the dot for unsaved work and swaps
        // back to the × on hover, so a dirty tab stays closable in one click.
        close.innerHTML = '<span class="tab-x">&times;</span><span class="tab-dot">&bull;</span>';
        close.addEventListener('click', (e) => { e.stopPropagation(); closeAt(idx); });
        el.appendChild(close);

        el.addEventListener('click', () => activate(idx));
        // Double-click keeps a peeked page around, matching editors.
        el.addEventListener('dblclick', () => {
            if (!tab.isPreview) return;
            tab.isPreview = false;
            render(); persist();
        });
        // Middle-click closes, as everywhere else with tabs.
        el.addEventListener('auxclick', (e) => {
            if (e.button !== 1) return;
            e.preventDefault();
            closeAt(idx);
        });
        strip.appendChild(el);
    });

    const more = document.createElement('button');
    more.type = 'button';
    more.className = 'wiki-tabs-more hidden';
    more.innerHTML = `<svg xmlns="http://www.w3.org/2000/svg" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2.5" stroke-linecap="round" stroke-linejoin="round"><polyline points="6 9 12 15 18 9"/></svg><span class="wiki-tabs-more-count"></span>`;
    more.addEventListener('click', (e) => {
        // The document-level listener that dismisses menus would otherwise close this
        // one in the same click that opened it.
        e.stopPropagation();
        openOverflowMenu(more);
    });
    bar.appendChild(more);

    wireDrag(strip);
    layoutOverflow();
    observeWidth(bar);
};

// ── overflow ─────────────────────────────────────────────────────────────────
//
// Tabs are laid out at their natural width and the ones past the edge are moved into a
// menu, rather than left to a horizontal scrollbar. Two rules make it usable:
//   - the *active* tab is always on the strip, even when its position says otherwise.
//     It is shown last, next to the ⌄ button; the tab order in the model is untouched,
//     so dragging still means what it did.
//   - at least one tab is shown, however narrow the window.
//
// The ⌄ button is shown whenever **more than one tab** is open, whether or not anything
// is hidden: it is the menu's only entry point, and the menu carries *Close all but
// current* as well as the hidden tabs. With a single tab there is nothing in it — no tab
// to list and none to close — so it stays away rather than opening an empty box.
//
// It is therefore in the bar *before* the strip's budget is measured, which is what let
// the two-pass measurement below collapse into one: a hidden `display: none` button took
// no width, so the old code had to measure, reveal it, then measure again.

// Model indices currently in the menu, in tab order. Read when the menu is opened.
let _overflowIdx = [];

// The count is what tabs are *hidden from you*, so at zero there is no number to show —
// a `⌄ 0` beside a row where everything is visible states a problem that isn't there.
// The tooltip changes with it: `tabs.more` reads "n more tab(s)", which is a lie at zero.
const setMoreCount = (more, n) => {
    more.querySelector('.wiki-tabs-more-count').textContent = n ? String(n) : '';
    more.title = n ? t('tabs.more', { n }) : t('tabs.menu');
};

const layoutOverflow = () => {
    const bar   = document.getElementById(BAR_ID);
    const strip = bar?.querySelector('.wiki-tabs-strip');
    const more  = bar?.querySelector('.wiki-tabs-more');
    if (!strip || !more) return;

    const els = [...strip.children];
    // Measure with everything shown: a display:none tab has no width to measure.
    els.forEach(el => el.classList.remove('overflowed'));
    _overflowIdx = [];
    // One tab is the only case with an empty menu, so it is the only case without the
    // button. Toggled before anything is measured, since it takes width off the strip.
    more.classList.toggle('hidden', els.length < 2);
    setMoreCount(more, 0);
    if (els.length < 2) return;

    const widths = els.map(el => el.offsetWidth);
    const total  = widths.reduce((a, b) => a + b, 0);
    const avail  = strip.clientWidth;
    if (total <= avail) return;     // nothing hidden — the button stays, without a count

    const visible = new Set();
    let used = 0;
    for (let i = 0; i < els.length; i++) {
        if (used + widths[i] > avail) break;
        used += widths[i];
        visible.add(i);
    }
    if (!visible.size) { visible.add(0); used = widths[0]; }

    const active = ws().activeIdx;
    if (active >= 0 && !visible.has(active)) {
        // Evict from the right until the active tab fits. It keeps its DOM position, so
        // it lands at the end of the visible run — directly before the ⌄ button.
        while (used + widths[active] > avail && visible.size > 0) {
            const last = Math.max(...visible);
            visible.delete(last);
            used -= widths[last];
        }
        visible.add(active);
    }

    els.forEach((el, i) => {
        if (visible.has(i)) return;
        el.classList.add('overflowed');
        _overflowIdx.push(i);
    });
    setMoreCount(more, _overflowIdx.length);
};

// One observer for the life of the page. The bar is full width, so hiding tabs cannot
// resize it and the callback cannot feed itself; what does resize it is the window and
// the sidebar collapsing (which animates, hence an observer rather than a resize event).
let _ro = null;
const observeWidth = (bar) => {
    if (_ro || typeof ResizeObserver === 'undefined') return;
    _ro = new ResizeObserver(() => layoutOverflow());
    _ro.observe(bar);
};

const openOverflowMenu = (anchor) => {
    closeMenu();
    const w = ws();
    // `activeIdx >= 0` is not redundant: a drag can leave the active tab unknown, and
    // "all but current" with no current would close the lot.
    const canCloseOthers = w.tabs.length > 1 && w.activeIdx >= 0;
    if (!_overflowIdx.length && !canCloseOthers) return;

    _menu = document.createElement('div');
    _menu.className = 'wiki-tab-menu wiki-tab-menu-overflow';

    if (_overflowIdx.length) {
        // The hidden tabs scroll; the action below them does not (see styles.css). A
        // session runs to dozens of tabs, and an action at the end of a scroll area is
        // one you have to go looking for.
        const list = document.createElement('div');
        list.className = 'wiki-tab-menu-list';
        _overflowIdx.forEach(idx => {
            const tab = w.tabs[idx];
            if (!tab) return;
            const b = document.createElement('button');
            b.type = 'button';
            b.title = tab.path;
            b.innerHTML = `<span class="wiki-tab-icon">${tab.path ? iconForType(tab.type) : icons.file}</span>`;
            const name = document.createElement('span');
            name.className = 'wiki-tab-name';
            name.textContent = labelFor(tab, w.tabs);   // unshortened: the menu has the room
            b.appendChild(name);
            b.addEventListener('click', () => { closeMenu(); activate(idx); });
            list.appendChild(b);
        });
        _menu.appendChild(list);
    }

    if (canCloseOthers) {
        // A rule only where there is something on both sides of it: with nothing hidden
        // this is the whole menu, and a line above the only row separates it from nothing.
        if (_overflowIdx.length) {
            const sep = document.createElement('div');
            sep.className = 'wiki-tab-menu-sep';
            _menu.appendChild(sep);
        }
        const b = document.createElement('button');
        b.type = 'button';
        b.className = 'wiki-tab-menu-action';
        b.textContent = t('tabs.close-but-current');
        // The active tab is re-read at click time rather than captured when the menu was
        // built, so the action is always relative to the tab actually on screen.
        b.addEventListener('click', () => { closeMenu(); closeMany(i => i !== ws().activeIdx); });
        _menu.appendChild(b);
    }

    document.body.appendChild(_menu);

    // Hang it under the button's right edge, kept on screen.
    const a = anchor.getBoundingClientRect();
    const r = _menu.getBoundingClientRect();
    _menu.style.left = `${Math.max(4, Math.min(a.right - r.width, window.innerWidth - r.width - 4))}px`;
    _menu.style.top  = `${Math.min(a.bottom + 2, window.innerHeight - r.height - 4)}px`;
};

// ── reordering ───────────────────────────────────────────────────────────────

let _dragFrom = -1;

const wireDrag = (strip) => {
    strip.addEventListener('dragstart', (e) => {
        const el = e.target.closest('.wiki-tab');
        if (!el) return;
        _dragFrom = Number(el.dataset.idx);
        el.classList.add('dragging');
        e.dataTransfer.effectAllowed = 'move';
        // Firefox refuses to start a drag without payload.
        try { e.dataTransfer.setData('text/plain', el.dataset.idx); } catch { /* ignore */ }
    });
    strip.addEventListener('dragend', () => {
        strip.querySelector('.wiki-tab.dragging')?.classList.remove('dragging');
        _dragFrom = -1;
    });
    strip.addEventListener('dragover', (e) => {
        if (_dragFrom < 0) return;
        e.preventDefault();
        e.dataTransfer.dropEffect = 'move';
    });
    strip.addEventListener('drop', (e) => {
        if (_dragFrom < 0) return;
        e.preventDefault();
        const over = e.target.closest('.wiki-tab');
        if (!over) return;
        const w = ws();
        let to = Number(over.dataset.idx);
        const rect = over.getBoundingClientRect();
        if (e.clientX - rect.left > rect.width / 2) to += 1;
        if (to > _dragFrom) to -= 1;
        if (to === _dragFrom) return;
        // Track the active tab through the move by identity, not index.
        const active = activeTab();
        const [moved] = w.tabs.splice(_dragFrom, 1);
        w.tabs.splice(to, 0, moved);
        w.activeIdx = active ? w.tabs.indexOf(active) : -1;
        render(); persist();
    });
};

// ── context menu ─────────────────────────────────────────────────────────────

let _menu = null;

const closeMenu = () => { _menu?.remove(); _menu = null; };

const onBarContextMenu = (e) => {
    const el = e.target.closest('.wiki-tab');
    if (!el) return;
    e.preventDefault();
    const idx = Number(el.dataset.idx);
    const w = ws();
    const items = [
        { label: t('tabs.close'),        run: () => closeAt(idx) },
        { label: t('tabs.close-others'), run: () => closeMany(i => i !== idx), when: w.tabs.length > 1 },
        { label: t('tabs.close-right'),  run: () => closeMany(i => i > idx),   when: idx < w.tabs.length - 1 },
        { label: t('tabs.close-all'),    run: () => closeMany(() => true) },
    ].filter(it => it.when !== false);

    closeMenu();
    _menu = document.createElement('div');
    _menu.className = 'wiki-tab-menu';
    items.forEach(it => {
        const b = document.createElement('button');
        b.type = 'button';
        b.textContent = it.label;
        b.addEventListener('click', () => { closeMenu(); it.run(); });
        _menu.appendChild(b);
    });
    document.body.appendChild(_menu);
    // Keep the menu on screen when the tab is near the right/bottom edge.
    const r = _menu.getBoundingClientRect();
    _menu.style.left = `${Math.min(e.clientX, window.innerWidth  - r.width  - 4)}px`;
    _menu.style.top  = `${Math.min(e.clientY, window.innerHeight - r.height - 4)}px`;
};

// ── open / activate / close ──────────────────────────────────────────────────

export const activate = async (idx) => {
    const w = ws();
    const tab = w.tabs[idx];
    if (!tab || idx === w.activeIdx) return;

    _resuming = tab;
    try {
        // beforeLoad snapshots the outgoing tab; afterLoad marks this one active.
        await loadPage(tab.path, tab.id, tab.tags);
        // loadPage aborts (returns without loading) only if its discard prompt was
        // declined, in which case afterLoad never ran and we are still on the old tab.
        if (w.tabs[w.activeIdx] === tab) await resumeTab(tab);
    } finally {
        _resuming = null;
    }
};

export const closeAt = async (idx) => {
    const w = ws();
    const tab = w.tabs[idx];
    if (!tab) return;

    // Closing is the only action that destroys work, so it is the only one that asks.
    const dirty = tab.draft || (idx === w.activeIdx && state.hasUnsavedChanges);
    if (dirty && !await confirmModal(t('edit.discard-confirm'), {
        message: t('tabs.close-discard'), confirmLabel: t('btn.discard'),
        dangerous: true, icon: icons.warning,
    })) return;

    const wasActive = idx === w.activeIdx;
    w.tabs.splice(idx, 1);
    if (!wasActive) {
        if (idx < w.activeIdx) w.activeIdx -= 1;
        render(); persist();
        return;
    }

    // Closing the active tab: the neighbour on the right, else on the left.
    w.activeIdx = -1;
    const next = w.tabs[idx] ? idx : idx - 1;
    if (w.tabs[next]) {
        // hasUnsavedChanges still describes the page we just discarded; clear it so
        // the new tab's load isn't blocked by a prompt about work that is gone.
        state.hasUnsavedChanges = false;
        await activate(next);
        return;
    }
    state.hasUnsavedChanges = false;
    render(); persist();
    await showBlankPage();
    document.querySelectorAll('#file-navigator .file-item.active')
        .forEach(el => el.classList.remove('active'));
};

const closeMany = async (predicate) => {
    const w = ws();
    // Collect the paths first: indices shift as tabs are removed.
    const doomed = w.tabs.filter((_, i) => predicate(i));
    for (const tab of doomed) {
        const at = w.tabs.indexOf(tab);
        if (at !== -1) await closeAt(at);
    }
};

// ── hooks called by page_view ────────────────────────────────────────────────

const afterLoad = ({ path, id, tags, type, intent }) => {
    const w = ws();
    const existing = findIdx(path);

    if (existing !== -1) {
        const tab = w.tabs[existing];
        tab.id = id ?? tab.id;
        if (tags && tags.length) tab.tags = tags;
        tab.type = type || tab.type;
        if (intent === 'permanent') tab.isPreview = false;
        w.activeIdx = existing;
        render(); persist();
        return;
    }
    if (_resuming) return;   // activation of a tab that was just removed underneath us

    const preview = intent !== 'permanent';
    const active  = activeTab();
    // The preview tab is the only slot ever reused, and only for another peek: "open in new
    // tab" must not consume it, or the page you were peeking at disappears. A tab holding a
    // draft is never reused. (An outgoing page that was dirty but could not be drafted has
    // already been discarded through loadPage's own prompt.)
    const reusable = active && !active.draft && preview && active.isPreview;

    if (reusable) {
        active.path      = path;
        active.id        = id ?? null;
        active.tags      = tags || [];
        active.type      = type || typeForPath(path);
        active.title     = titleForPath(path);
        active.isPreview = preview;
        active.scrollTop = 0;
        active.draft     = null;
        render(); persist();
        return;
    }

    const tab = makeTab(path, id, tags, preview);
    tab.type = type || tab.type;
    w.tabs.splice(w.activeIdx + 1, 0, tab);   // next to the tab it was opened from
    w.activeIdx = w.tabs.indexOf(tab);
    render(); persist();
};

// ── external file changes ────────────────────────────────────────────────────

/** A rename or move keeps the tab (and its draft) pointed at the same file. */
export const retarget = (oldPath, newPath) => {
    if (!oldPath || !newPath || oldPath === newPath) return;
    const idx = findIdx(oldPath);
    if (idx === -1) return;
    const tab = ws().tabs[idx];
    tab.path  = newPath;
    tab.type  = typeForPath(newPath);
    tab.title = titleForPath(newPath);
    render(); persist();
};

/** A deleted page must not leave a tab that opens nothing. */
export const forget = (path) => {
    const w = ws();
    const idx = findIdx(path);
    if (idx === -1) return;
    w.tabs.splice(idx, 1);
    if (idx < w.activeIdx) w.activeIdx -= 1;
    else if (idx === w.activeIdx) w.activeIdx = Math.min(idx, w.tabs.length - 1);
    render(); persist();
};

/** Close every tab on a page under `folder` — a deleted folder takes its pages with it. */
export const forgetUnder = (folder) => {
    const prefix = folder.replace(/\/+$/, '') + '/';
    ws().tabs.filter(tb => tb.path?.startsWith(prefix)).map(tb => tb.path).forEach(forget);
};

/**
 * Called by script.js after the space has changed and its file tree is loaded.
 * Returns the tab to reopen in the new space, or null to fall back to its start page.
 */
export const onSpaceChange = () => {
    restore();
    render();
    return resumeTarget();
};

// ── keyboard ─────────────────────────────────────────────────────────────────

const typingTarget = () => {
    const el = document.activeElement;
    const tag = el?.tagName;
    return tag === 'INPUT' || tag === 'TEXTAREA' || tag === 'SELECT' || !!el?.isContentEditable;
};

const wireKeys = () => {
    document.addEventListener('keydown', (e) => {
        const w = ws();
        if (!w.tabs.length) return;
        // Ctrl+Alt+arrow works while typing (it cannot be confused with text input);
        // the bare Alt+digit shortcuts must not steal keys from the editor, whose own
        // Alt+1..3 insert headings.
        if (e.ctrlKey && e.altKey && (e.key === 'ArrowRight' || e.key === 'ArrowLeft')) {
            e.preventDefault();
            const step = e.key === 'ArrowRight' ? 1 : -1;
            activate((w.activeIdx + step + w.tabs.length) % w.tabs.length);
            return;
        }
        if (typingTarget() || e.ctrlKey || e.metaKey || e.shiftKey || !e.altKey) return;
        if (e.key >= '1' && e.key <= '9') {
            const idx = Number(e.key) - 1;
            if (idx < w.tabs.length) { e.preventDefault(); activate(idx); }
        } else if (e.key.toLowerCase() === 'w' && w.activeIdx >= 0) {
            e.preventDefault();
            closeAt(w.activeIdx);
        }
    });
};

// ── init ─────────────────────────────────────────────────────────────────────

export const init = () => {
    setTabHooks({ beforeLoad: snapshotOutgoing, afterLoad });
    restore();
    render();
    wireKeys();
    // The dirty marker tracks the active tab, so re-render whenever edit state moves.
    document.addEventListener('wiki:pagestate', () => {
        const tab = activeTab();
        // Typing in a peeked page makes it a real one.
        if (tab && tab.isPreview && state.hasUnsavedChanges) { tab.isPreview = false; persist(); }
        render();
    });
    window.addEventListener('wiki:languagechange', render);
    document.addEventListener('click', closeMenu);
    window.addEventListener('blur', closeMenu);
};
