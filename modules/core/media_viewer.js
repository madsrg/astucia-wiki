// Astucia Wiki — Copyright (C) 2026 Mads Rotwitt
// Free software under the GNU GPL v3 or later. See LICENSE for the full notice,
// or <https://www.gnu.org/licenses/>. Distributed WITHOUT ANY WARRANTY.
//
// An image or video shown over the wiki, instead of in a new browser tab.
//
// The files library's Open used to hand every file to a new tab. For a picture or a clip
// that is a context switch for a glance — and browsing a folder of photos meant a tab per
// photo. Here it opens over the listing, ← → step through the other images and videos of
// the same folder, and Esc puts you back where you were. A new tab and Download are still
// one click away in the header, for the file that needs them.
//
// Built on first use rather than living in index.php: nothing else needs the markup, and
// a module that owns its DOM cannot drift from it.
//
// Media is shown with <img> / <video> only. That is also the safe way to show an uploaded
// SVG: an image embed never runs its scripts, whatever getfile.php's headers say.
import { t } from '../i18n/index.js';

const IMAGE_EXT = ['png', 'jpg', 'jpeg', 'gif', 'webp', 'avif', 'bmp', 'svg', 'ico'];
// .mov is usually H.264 and plays in most browsers; when it does not, the error state
// below offers the new tab and the download instead.
const VIDEO_EXT = ['mp4', 'm4v', 'webm', 'ogv', 'mov'];

/** 'image' | 'video' | null, from the file name. */
export const mediaKind = (name) => {
    const ext = String(name || '').split('.').pop().toLowerCase();
    if (IMAGE_EXT.includes(ext)) return 'image';
    if (VIDEO_EXT.includes(ext)) return 'video';
    return null;
};

let root = null;          // the overlay, once built
let items = [];           // [{ name, url, downloadUrl }]
let index = 0;
let returnFocus = null;   // what had the focus before the viewer opened

const el = (tag, cls, text) => {
    const e = document.createElement(tag);
    if (cls) e.className = cls;
    if (text != null) e.textContent = text;
    return e;
};

const iconBtn = (cls, label, symbol) => {
    const b = el('button', 'media-viewer-btn ' + cls, symbol);
    b.type = 'button';
    b.title = label;
    b.setAttribute('aria-label', label);
    return b;
};

/** Stop a playing video and let go of its download — closing must end the stream. */
const releaseMedia = () => {
    const v = root?.querySelector('video');
    if (v) { v.pause(); v.removeAttribute('src'); v.load(); }
};

const build = () => {
    root = el('div', 'media-viewer hidden');
    root.id = 'media-viewer';
    root.setAttribute('role', 'dialog');
    root.setAttribute('aria-modal', 'true');

    const bar = el('div', 'media-viewer-bar');
    const name = el('span', 'media-viewer-name');
    const count = el('span', 'media-viewer-count');
    const tab = el('a', 'media-viewer-btn media-viewer-tab', t('media.open-tab'));
    tab.target = '_blank';
    tab.rel = 'noopener';
    const dl = el('a', 'media-viewer-btn media-viewer-download', t('media.download'));
    const close = iconBtn('media-viewer-close', t('media.close'), '✕');
    bar.append(name, count, tab, dl, close);

    const stage = el('div', 'media-viewer-stage');
    const prev = iconBtn('media-viewer-prev', t('media.prev'), '‹');
    const next = iconBtn('media-viewer-next', t('media.next'), '›');

    root.append(bar, stage, prev, next);
    document.body.appendChild(root);

    close.addEventListener('click', closeMediaViewer);
    prev.addEventListener('click', () => step(-1));
    next.addEventListener('click', () => step(1));
    // The dark area around the picture closes it, as a lightbox does; the picture, the
    // video's controls and the header do not.
    root.addEventListener('click', (e) => {
        if (e.target === root || e.target === stage) closeMediaViewer();
    });
};

const show = () => {
    releaseMedia();
    const item = items[index];
    const kind = mediaKind(item.name);
    root.setAttribute('aria-label', item.name);
    root.querySelector('.media-viewer-name').textContent = item.name;
    root.querySelector('.media-viewer-count').textContent = items.length > 1 ? `${index + 1} / ${items.length}` : '';
    root.querySelector('.media-viewer-tab').href = item.url;
    const dl = root.querySelector('.media-viewer-download');
    dl.href = item.downloadUrl;
    dl.setAttribute('download', item.name);
    root.querySelectorAll('.media-viewer-prev, .media-viewer-next')
        .forEach(b => b.classList.toggle('hidden', items.length < 2));

    const stage = root.querySelector('.media-viewer-stage');
    stage.replaceChildren();
    stage.classList.remove('media-viewer-failed');
    const failed = () => {
        stage.classList.add('media-viewer-failed');
        stage.replaceChildren(el('p', 'media-viewer-error', t('media.cannot-show')));
    };
    let media;
    if (kind === 'video') {
        media = el('video', 'media-viewer-media');
        media.controls = true;
        media.autoplay = true;      // opened by a click, so the browser allows it with sound
        media.playsInline = true;
        media.preload = 'metadata';
    } else {
        media = el('img', 'media-viewer-media');
        media.alt = item.name;
        media.decoding = 'async';
    }
    media.addEventListener('error', failed);
    media.src = item.url;
    stage.appendChild(media);
};

const step = (d) => {
    if (items.length < 2) return;
    index = (index + d + items.length) % items.length;
    show();
};

// Capture phase, so the page's own keys — the files list's Enter, the tabs' shortcuts —
// never see a key meant for the viewer.
const onKey = (e) => {
    if (!root || root.classList.contains('hidden')) return;
    if (e.key === 'Escape') { e.preventDefault(); e.stopPropagation(); closeMediaViewer(); return; }
    // ← → seek inside a focused video, as they do in any player; elsewhere they step.
    const inVideo = e.target instanceof HTMLVideoElement;
    if (!inVideo && (e.key === 'ArrowLeft' || e.key === 'ArrowRight')) {
        e.preventDefault(); e.stopPropagation();
        step(e.key === 'ArrowLeft' ? -1 : 1);
        return;
    }
    // Keep Tab inside the dialog: it is modal, and the listing behind it is covered.
    if (e.key === 'Tab') {
        const f = [...root.querySelectorAll('button:not(.hidden), a[href], video')];
        if (!f.length) return;
        const first = f[0], last = f[f.length - 1];
        if (e.shiftKey && document.activeElement === first) { e.preventDefault(); last.focus(); }
        else if (!e.shiftKey && document.activeElement === last) { e.preventDefault(); first.focus(); }
        else if (!root.contains(document.activeElement)) { e.preventDefault(); first.focus(); }
    }
};

/**
 * Show `list[start]`, with ← → over the rest of `list`.
 * Each item: { name, url (inline), downloadUrl }. Items that are not images or videos
 * are dropped, so a caller may pass a whole folder.
 */
export const openMediaViewer = (list, start = 0) => {
    const want = list[start];
    items = list.filter(i => mediaKind(i.name));
    if (!items.length) return;
    index = Math.max(0, items.indexOf(want));
    if (!root) build();
    returnFocus = document.activeElement;
    root.classList.remove('hidden');
    document.body.classList.add('media-viewer-open');
    document.addEventListener('keydown', onKey, true);
    show();
    root.querySelector('.media-viewer-close').focus();
};

export const closeMediaViewer = () => {
    if (!root || root.classList.contains('hidden')) return;
    releaseMedia();
    root.querySelector('.media-viewer-stage').replaceChildren();
    root.classList.add('hidden');
    document.body.classList.remove('media-viewer-open');
    document.removeEventListener('keydown', onKey, true);
    if (returnFocus && document.contains(returnFocus)) returnFocus.focus();
    returnFocus = null;
};
