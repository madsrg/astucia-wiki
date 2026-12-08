// Astucia Wiki — Copyright (C) 2026 Mads Rotwitt
// Free software under the GNU GPL v3 or later. See LICENSE for the full notice,
// or <https://www.gnu.org/licenses/>. Distributed WITHOUT ANY WARRANTY.
import { state } from './state.js';
// i18n imports only its locale files, so this is a leaf dependency, not a cycle.
import { t } from '../i18n/index.js';

/**
 * Send links that leave this wiki to a new tab.
 *
 * Applied to rendered Markdown wherever it lands — a page, a transclusion, the inline
 * editor's preview, an AI's chat bubble. An internal link is navigation within a
 * document you are reading and belongs in the same tab; an external one is a departure,
 * and following it in place loses the page, the scroll position and, in an editor, the
 * draft.
 *
 * What counts as external is **a different origin**, not "starts with http". A wiki's
 * own absolute links, `?pageid=` links, `getfile.php` attachments and wikilink hrefs are
 * all same-origin and are left exactly alone. So are `mailto:`, `tel:` and in-page `#`
 * anchors, which do not navigate anywhere a tab could hold — `new URL()` resolves the
 * href against the document, so a relative path simply comes back same-origin.
 *
 * `rel="noopener noreferrer"` goes on with it. Browsers imply `noopener` for
 * `target="_blank"` now, but page content here is author-written and a wiki can be
 * mirroring somebody else's Markdown, so the guarantee is stated rather than inherited.
 *
 * Idempotent, and it has to be: the page-view renderers run off a MutationObserver that
 * sees its own output. An anchor that already carries a target is not touched, so an
 * author who wrote `<a target="_self">` keeps it.
 */
export const externalizeLinks = (root) => {
    if (!root) return;
    root.querySelectorAll('a[href]:not([target])').forEach(a => {
        let url;
        try { url = new URL(a.getAttribute('href'), document.baseURI); } catch { return; }
        if (url.protocol !== 'http:' && url.protocol !== 'https:') return;
        if (url.origin === location.origin) return;
        a.target = '_blank';
        a.rel = a.rel ? `${a.rel} noopener noreferrer` : 'noopener noreferrer';
    });
};

let toastTimeout;

export const showToast = (message, type = 'info') => {
    const toast = document.getElementById('toast');
    const toastMessage = document.getElementById('toast-message');
    toastMessage.textContent = message;
    toast.style.backgroundColor = type === 'error' ? '#c53030' : '#2d3748';
    toast.classList.add('show');
    clearTimeout(toastTimeout);
    toastTimeout = setTimeout(() => toast.classList.remove('show'), 3000);
    if (type === 'error') {
        const fd = new FormData();
        fd.append('message', message);
        fd.append('page', state.currentPagePath ?? '');
        fetch('api.php?action=log_client_error', { method: 'POST', body: fd }).catch(() => {});
    }
};

/**
 * A notification that stays until the reader dismisses it.
 *
 * Separate from showToast rather than an option on it: that one is a single element which
 * each new message overwrites after 3 s, which is right for "saved" and wrong for anything
 * you are meant to act on. These stack, in their own container above it, so a transient
 * toast firing underneath cannot cover one and several can be waiting at once.
 *
 * @param {object} o
 * @param {string} o.title    short bold line — the status
 * @param {string} o.body     optional detail, plain text
 * @param {string} o.type     'info' | 'success' | 'error' — colours the left edge
 * @param {string} o.linkText optional action label
 * @param {Function} o.onLink runs when the action is clicked; the toast closes first
 * @param {string} o.key      de-duplication key: re-showing an existing key replaces it
 * @returns {Function} close it programmatically
 */
/**
 * Whether a chat message continues its predecessor's run — same author, written soon after —
 * and so is drawn without its own avatar, name and time. Both chat views use it.
 *
 * Author alone used to decide, so a message landing weeks after the same author's last one
 * (a workflow posting into a quiet page chat) sat under that old header and read as written
 * on the old date. A gap of more than five minutes starts a new run, as most chat apps do;
 * a message whose time cannot be read never continues one, since showing no time at all is
 * better than showing the wrong one.
 */
const CHAT_RUN_GAP_MS = 5 * 60 * 1000;
export const continuesChatRun = (prev, msg) => {
    if (!prev || !msg || prev.uid !== msg.uid) return false;
    const a = Date.parse(prev.timestamp), b = Date.parse(msg.timestamp);
    if (Number.isNaN(a) || Number.isNaN(b)) return false;
    return Math.abs(b - a) <= CHAT_RUN_GAP_MS;
};

export const showStickyToast = ({ title, body = '', type = 'info', linkText = '', onLink = null, key = '' } = {}) => {
    const stack = document.getElementById('toast-stack');
    if (!stack) return () => {};
    if (key) stack.querySelector(`[data-key="${CSS.escape(key)}"]`)?.remove();

    const el = document.createElement('div');
    el.className = `sticky-toast sticky-toast-${type}`;
    if (key) el.dataset.key = key;

    const main = document.createElement('div');
    main.className = 'sticky-toast-main';
    const titleEl = document.createElement('div');
    titleEl.className = 'sticky-toast-title';
    titleEl.textContent = title;
    main.appendChild(titleEl);
    if (body) {
        const bodyEl = document.createElement('div');
        bodyEl.className = 'sticky-toast-body';
        bodyEl.textContent = body;
        bodyEl.title = body;                 // the full text, since the line is clamped
        main.appendChild(bodyEl);
    }
    const close = () => el.remove();
    if (linkText && onLink) {
        const link = document.createElement('button');
        link.type = 'button';
        link.className = 'sticky-toast-link';
        link.textContent = linkText;
        link.addEventListener('click', () => { close(); onLink(); });
        main.appendChild(link);
    }
    el.appendChild(main);

    const x = document.createElement('button');
    x.type = 'button';
    x.className = 'sticky-toast-close';
    x.setAttribute('aria-label', t('btn.close'));
    x.title = t('btn.close');
    x.innerHTML = '&times;';
    x.addEventListener('click', close);
    el.appendChild(x);

    // Newest on top. The stack is anchored at the bottom and grows upward, so adding at
    // the bottom instead would shove the existing ones up — moving the one the reader was
    // reaching for. Arriving above them leaves everything already on screen where it is.
    stack.prepend(el);
    return close;
};

/**
 * Whether this user may write content here at all: a reader cannot, and neither can anyone
 * into a frozen Space. The server enforces both — this is so the cursor says no before the
 * drop, and so an upload control that could never work is not offered.
 *
 * Lives here rather than in file_tree because files_folder needs it too, and file_tree
 * already imports files_folder.
 */
export const canUpload = () => canEditContent() && !state.spaceReadOnly;

/**
 * Whether this person may create and change content — pages, lists, files, tags. False for
 * a reader and for a commenter, who may only post in chats (accounts.php). The body class
 * agrees: a commenter's body carries `role-reader` too, so CSS hides what it hides for one.
 */
export const canEditContent = () => window.WIKI_ROLE !== 'reader' && window.WIKI_ROLE !== 'commenter';
export const isCommenter = () => window.WIKI_ROLE === 'commenter';

/**
 * Chat slash commands a person may use. A reader posts nothing, so only `editorOnly` ones
 * are kept from them; a commenter may post but not start AI users or change the thread, so
 * they keep only the commands that stay within their own message.
 */
const COMMENTER_COMMANDS = new Set(['newTopic', 'me', 'aiUsers', 'jobs']);
export const chatCommandAllowed = (c) => isCommenter() ? COMMENTER_COMMANDS.has(c.name)
    : (!c.editorOnly || window.WIKI_ROLE !== 'reader');

/** A byte count for people: 1.2 MB, 340 KB. */
export const fmtBytes = (n) => n >= 1073741824 ? `${(n / 1073741824).toFixed(1)} GB`
    : n >= 1048576 ? `${(n / 1048576).toFixed(1)} MB` : n >= 1024 ? `${Math.round(n / 1024)} KB` : `${n} B`;

/**
 * Why a file cannot be uploaded to this wiki, or null when it can. The limit is what PHP
 * accepts (window.WIKI_MAX_UPLOAD, from index.php); checking it here saves sending a large
 * file only to have it refused, and says what the limit is instead of a status code.
 */
export const uploadTooLarge = (file) => {
    const max = Number(window.WIKI_MAX_UPLOAD || 0);
    if (!max || !file || file.size <= max) return null;
    return t('upload.too-large', { name: file.name, size: fmtBytes(file.size), max: fmtBytes(max) });
};

export const confirmModal = (title, { message = '', messageHtml = '', confirmLabel = 'Confirm', cancelLabel = 'Cancel', dangerous = false, icon = '', hideCancel = false } = {}) => new Promise(resolve => {
    const overlay = document.getElementById('confirm-modal');
    const titleEl = document.getElementById('confirm-modal-title');
    const iconEl = document.getElementById('confirm-modal-icon');
    const messageEl = document.getElementById('confirm-modal-message');
    const okBtn = document.getElementById('confirm-modal-ok');
    const cancelBtn = document.getElementById('confirm-modal-cancel');

    titleEl.textContent = title;
    iconEl.innerHTML = icon;
    iconEl.classList.toggle('hidden', !icon);
    // messageHtml is trusted markup built by callers (values escaped there); plain
    // message stays text-only. messageHtml wins when both are provided.
    if (messageHtml) messageEl.innerHTML = messageHtml;
    else messageEl.textContent = message;
    messageEl.classList.toggle('hidden', !message && !messageHtml);
    okBtn.textContent = confirmLabel;
    okBtn.className = `btn ${dangerous ? 'btn-danger' : 'btn-blue'}`;
    cancelBtn.textContent = cancelLabel;
    cancelBtn.classList.toggle('hidden', hideCancel);
    overlay.classList.remove('hidden');
    setTimeout(() => (dangerous ? cancelBtn : okBtn).focus(), 50);

    const close = value => {
        overlay.classList.add('hidden');
        cancelBtn.classList.remove('hidden'); // restore for next caller
        okBtn.removeEventListener('click', onOk);
        cancelBtn.removeEventListener('click', onCancel);
        document.removeEventListener('keydown', onKeydown);
        resolve(value);
    };

    const onOk = () => close(true);
    const onCancel = () => close(false);
    const onKeydown = e => {
        if (e.key === 'Enter' && !dangerous) { e.preventDefault(); close(true); }
        if (e.key === 'Escape') close(false);
    };

    okBtn.addEventListener('click', onOk);
    cancelBtn.addEventListener('click', onCancel);
    // Delay to avoid auto-repeat keydown from the keystroke that triggered the modal
    setTimeout(() => document.addEventListener('keydown', onKeydown), 300);
});

export const promptModal = (title, defaultValue = '', placeholder = '', icon = '') => new Promise(resolve => {
    const overlay = document.getElementById('input-modal');
    const titleEl = document.getElementById('input-modal-title');
    const iconEl = document.getElementById('input-modal-icon');
    const input = document.getElementById('input-modal-input');
    const okBtn = document.getElementById('input-modal-ok');
    const cancelBtn = document.getElementById('input-modal-cancel');

    titleEl.textContent = title;
    iconEl.innerHTML = icon;
    iconEl.classList.toggle('hidden', !icon);
    input.value = defaultValue;
    input.placeholder = placeholder;
    overlay.classList.remove('hidden');
    setTimeout(() => { input.focus(); input.select(); }, 50);

    const close = value => {
        overlay.classList.add('hidden');
        okBtn.removeEventListener('click', onOk);
        cancelBtn.removeEventListener('click', onCancel);
        input.removeEventListener('keydown', onKeydown);
        resolve(value);
    };

    const onOk = () => { const v = input.value.trim(); close(v || null); };
    const onCancel = () => close(null);
    const onKeydown = e => {
        if (e.key === 'Enter') { e.preventDefault(); const v = input.value.trim(); close(v || null); }
        if (e.key === 'Escape') close(null);
    };

    okBtn.addEventListener('click', onOk);
    cancelBtn.addEventListener('click', onCancel);
    input.addEventListener('keydown', onKeydown);
});

/**
 * Wrap the mentions in a chunk of HTML for display.
 *
 * Two sigils: `@Name` addresses a person, `#Name` addresses an AI user. Both render
 * the same way — the distinction is which type-ahead offers which list, and chats
 * written before the split (where everyone was `#Name`) must keep rendering as
 * mentions rather than going quietly plain.
 *
 * Order matters in the pattern. The entity branch is first so marked's numeric
 * entities — `&#39;` for an apostrophe — are not mangled into a "#39" mention. `@`
 * requires a boundary in front of it, so `someone@example.com` does not light up as
 * a mention of its domain; `#` needs no such guard because marked has already turned
 * every heading into a tag by the time this runs.
 *
 * Input must already be HTML (escaped text or marked's output) — this never escapes.
 */
const MENTION_RE = /(&#?\w+;)|(^|[\s(>])@([\w.-]*\w)|#([\w.-]*\w)/g;

export const highlightMentions = (html) =>
    String(html ?? '').replace(MENTION_RE, (match, entity, before, person, ai) => {
        if (entity !== undefined) return match;
        if (person !== undefined) return `${before}<span class="chat-mention">@${person}</span>`;
        return `<span class="chat-mention">#${ai}</span>`;
    });

/**
 * Write to the clipboard, with the `execCommand` path as a fallback.
 *
 * `navigator.clipboard` is undefined outside a secure context, and a wiki reached over
 * plain HTTP on a LAN hostname is an ordinary install here — so on exactly the deployments
 * where nothing else fails, a button whose only job is copying would never work at all.
 *
 * The reader's own selection is captured and put back: the selection toolbar
 * (modules/selection_actions) is driven by it, so copying a block must not clear what they
 * had highlighted as a side effect.
 */
export const writeClipboard = async (text) => {
    if (navigator.clipboard?.writeText) {
        try {
            await navigator.clipboard.writeText(text);
            return true;
        } catch { /* fall through — a denied permission or an insecure origin */ }
    }

    const ta = document.createElement('textarea');
    ta.value = text;
    ta.setAttribute('readonly', '');                 // no keyboard on iOS
    ta.style.cssText = 'position:fixed;top:0;left:-9999px;opacity:0';
    document.body.appendChild(ta);

    const sel  = document.getSelection();
    const prev = sel && sel.rangeCount ? sel.getRangeAt(0) : null;
    ta.select();
    let ok = false;
    try { ok = document.execCommand('copy'); } catch { ok = false; }
    ta.remove();
    if (sel && prev) { sel.removeAllRanges(); sel.addRange(prev); }
    return ok;
};

/**
 * The link a page uses for a file of its Space — an attachment (`Page.md.uploads/x.png`) or
 * a files-library file (`Media/x.png`): `getfile.php?path=<Space-relative>&space=<Space>`,
 * relative, as Insert → Image writes it. `(` and `)` are encoded as well, which
 * encodeURIComponent leaves alone: a `)` ends a Markdown link, and a library's
 * never-overwrite naming makes `photo (1).png`.
 */
export const getfileLink = (spacePath, space = state.currentSpace) => {
    const p = encodeURIComponent(spacePath).replace(/\(/g, '%28').replace(/\)/g, '%29');
    return `getfile.php?path=${p}${space ? `&space=${encodeURIComponent(space)}` : ''}`;
};
