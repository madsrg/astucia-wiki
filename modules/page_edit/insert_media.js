// Astucia Wiki — Copyright (C) 2026 Mads Rotwitt
// Free software under the GNU GPL v3 or later. See LICENSE for the full notice,
// or <https://www.gnu.org/licenses/>. Distributed WITHOUT ANY WARRANTY.
import { api } from '../core/api.js';
import { state } from '../core/state.js';
import { icons } from '../core/icons.js';
import { insertMarkdown, insertBlock } from './editor.js';
import { isHtmlPage, image as htmlImage } from './html_insert.js';
import { showToast, getfileLink } from '../core/utils.js';
import { imageMarkup } from './image_insert.js';
import { t } from '../i18n/index.js';

const IMAGE_EXTS = new Set(['jpg', 'jpeg', 'png', 'gif', 'webp', 'svg', 'bmp', 'avif']);
const isImageFile = (name) => IMAGE_EXTS.has(name.split('.').pop().toLowerCase());

// Build a filtered DOM file tree; returns <ul> or null if nothing matches.
const buildFilteredTree = (items, filterFn) => {
    const ul = document.createElement('ul');
    ul.className = 'file-tree';
    let hasAny = false;

    for (const item of items) {
        if (item.type === 'folder') {
            const subUl = buildFilteredTree(item.children || [], filterFn);
            if (!subUl) continue;
            const li = document.createElement('li');
            li.className = 'file-item';
            const div = document.createElement('div');
            div.className = 'file-item-content';
            div.dataset.type = 'folder';
            div.innerHTML = `<span class="file-item-name"><span class="folder-icon">${icons.folder}</span><span>${item.name}</span></span>`;
            subUl.style.display = 'none';
            div.addEventListener('click', () => {
                const collapsed = subUl.style.display === 'none';
                subUl.style.display = collapsed ? '' : 'none';
                div.querySelector('.folder-icon').innerHTML = collapsed ? icons.folderOpen : icons.folder;
            });
            li.appendChild(div);
            li.appendChild(subUl);
            ul.appendChild(li);
            hasAny = true;
        } else if (filterFn(item)) {
            const li = document.createElement('li');
            li.className = 'file-item';
            const div = document.createElement('div');
            div.className = 'file-item-content';
            const isDiagram = item.path?.endsWith('.drawio');
            const isList = item.path?.endsWith('.list');
            div.dataset.type = isDiagram ? 'diagram' : (isList ? 'list' : 'file');
            div.dataset.id = item.id || '';
            div.dataset.path = item.path || '';
            const displayName = (item.name || '').replace(/\.(md|drawio|list)$/, '');
            const icon = isDiagram ? icons.diagram : (isList ? icons.list : icons.file);
            div.innerHTML = `<span class="file-item-name">${icon}<span>${displayName}</span></span>`;
            li.appendChild(div);
            ul.appendChild(li);
            hasAny = true;
        }
    }
    return hasAny ? ul : null;
};

// ── A: Include Page ──────────────────────────────────────────────────────────

export const openIncludeLightbox = async () => {
    const result = await api.call('list');
    if (!result.success) return;
    const container = document.getElementById('include-file-tree');
    container.innerHTML = '';
    const tree = buildFilteredTree(result.data, item => item.path?.endsWith('.md'));
    if (tree) container.appendChild(tree);
    else container.innerHTML = '<p class="insert-empty-msg">No markdown pages found.</p>';
    document.getElementById('include-lightbox').classList.remove('hidden');
};

// ── B: Insert Image ──────────────────────────────────────────────────────────

// Space-relative path of the image chosen, from either source: a page attachment
// (`Page.md.uploads/x.png`) or a file in a files library (`Media/Photos/x.png`). Both are
// served by getfile.php the same way, so the insert below does not care which it was.
let selectedImagePath = null;
let imageSource = 'page';             // 'page' | 'library' — the dialog's two tabs
let libPath = '';                     // the library being browsed, Space-relative
let libSub  = '';                     // the folder inside it, library-relative

const selectImage = (path, name) => {
    document.querySelectorAll('.image-attachment-item').forEach(b => {
        b.classList.toggle('selected', b.dataset.path === path);
    });
    selectedImagePath = path;
    document.getElementById('selected-image-name').textContent = name;
    document.getElementById('insert-image-selected').classList.remove('hidden');
    document.getElementById('insert-image-confirm-btn').disabled = false;
};

const renderImageList = async (autoSelectPath = null) => {
    const listEl = document.getElementById('image-attachment-list');
    listEl.innerHTML = '';
    if (!state.currentPagePath) return;
    const result = await api.call('list_attachments', { page_path: state.currentPagePath });
    if (!result.success) return;
    const images = result.data.filter(isImageFile);
    if (images.length === 0) {
        const p = document.createElement('p');
        p.className = 'insert-empty-msg';
        p.textContent = t('img.no-attachments');
        listEl.appendChild(p);
        return;
    }
    images.forEach(filename => {
        const path = state.currentPagePath + '.uploads/' + filename;
        const btn = document.createElement('button');
        btn.type = 'button';
        btn.className = 'image-attachment-item';
        btn.textContent = filename;
        btn.dataset.path = path;
        btn.addEventListener('click', () => selectImage(path, filename));
        listEl.appendChild(btn);
        if (path === autoSelectPath) selectImage(path, filename);
    });
};

// ── Images from a files library ──────────────────────────────────────────────
//
// The second tab of Insert → Image: browse a files library of this Space and pick an image
// from it. The page links to the file where it is — nothing is copied — so the image is the
// library's: replacing it there changes it on the page, and deleting or renaming it breaks
// the page's image (Content Health checks only `![[…]]` embeds, so it will not say so). The libraries come from the file tree the sidebar
// already holds; their folders from list_folder_files, the files library's own listing.

/** The files libraries in the current Space, Space-relative, from the loaded tree. */
const librariesInTree = () => {
    const out = [];
    const walk = (items) => (items || []).forEach(i => {
        if (i.type === 'filesfolder') out.push(i.path);
        else if (i.children) walk(i.children);
    });
    walk(state.fullFileTree);
    return out.sort((a, b) => a.localeCompare(b, undefined, { sensitivity: 'base', numeric: true }));
};

const fileSrc = (spacePath) => getfileLink(spacePath);   // parentheses encoded — see utils

const el = (tag, cls, text) => {
    const e = document.createElement(tag);
    if (cls) e.className = cls;
    if (text != null) e.textContent = text;
    return e;
};

const renderLibrary = async () => {
    const pane = document.getElementById('insert-image-library');
    const libs = librariesInTree();
    pane.replaceChildren();
    if (!libs.length) { pane.appendChild(el('p', 'insert-empty-msg', t('img.no-libraries'))); return; }
    if (!libs.includes(libPath)) { libPath = libs[0]; libSub = ''; }

    const bar = el('div', 'insert-lib-bar');
    if (libs.length > 1) {
        const sel = el('select', 'form-control insert-lib-select');
        sel.setAttribute('aria-label', t('img.library-label'));
        libs.forEach(l => {
            const o = el('option', '', l);
            o.value = l;
            o.selected = l === libPath;
            sel.appendChild(o);
        });
        sel.addEventListener('change', () => { libPath = sel.value; libSub = ''; renderLibrary(); });
        bar.appendChild(sel);
    } else {
        bar.appendChild(el('strong', 'insert-lib-name', libPath));
    }
    if (libSub) bar.appendChild(el('span', 'insert-lib-sub', '/ ' + libSub));
    pane.appendChild(bar);

    const grid = el('div', 'insert-lib-grid');
    pane.appendChild(grid);
    const res = await api.call('list_folder_files', { folder_path: libPath, sub: libSub });
    if (!res?.success) { grid.appendChild(el('p', 'insert-empty-msg', res?.message || t('img.library-failed'))); return; }

    const open = (sub) => { libSub = sub; renderLibrary(); };
    if (libSub) {
        const up = el('button', 'insert-lib-item insert-lib-folder');
        up.type = 'button';
        up.innerHTML = icons.up;
        up.appendChild(el('span', 'insert-lib-label', '..'));
        up.title = t('folder.up');
        up.addEventListener('click', () => open(libSub.includes('/') ? libSub.slice(0, libSub.lastIndexOf('/')) : ''));
        grid.appendChild(up);
    }
    const entries = res.data || [];
    entries.filter(e => e.type === 'dir').forEach(d => {
        const b = el('button', 'insert-lib-item insert-lib-folder');
        b.type = 'button';
        b.innerHTML = icons.folder;
        b.appendChild(el('span', 'insert-lib-label', d.name));
        b.title = d.name;
        b.addEventListener('click', () => open(d.rel));
        grid.appendChild(b);
    });
    const images = entries.filter(e => e.type === 'file' && isImageFile(e.name));
    images.forEach(f => {
        const spacePath = libPath + '/' + f.rel;
        const b = el('button', 'insert-lib-item insert-lib-image image-attachment-item');
        b.type = 'button';
        b.dataset.path = spacePath;
        b.title = f.name;
        const img = el('img', 'insert-lib-thumb');
        img.src = fileSrc(spacePath);
        img.alt = '';
        img.loading = 'lazy';
        b.append(img, el('span', 'insert-lib-label', f.name));
        b.addEventListener('click', () => selectImage(spacePath, f.name));
        b.addEventListener('dblclick', () => { selectImage(spacePath, f.name); document.getElementById('insert-image-confirm-btn').click(); });
        grid.appendChild(b);
        if (spacePath === selectedImagePath) b.classList.add('selected');
    });
    if (!images.length && !entries.some(e => e.type === 'dir')) grid.appendChild(el('p', 'insert-empty-msg', t('img.library-no-images')));
};

/** Show one tab of the dialog: the page's attachments, or a files library. */
const showImageSource = async (src) => {
    imageSource = src;
    document.querySelectorAll('#insert-image-tabs [data-src]').forEach(b => {
        const on = b.dataset.src === src;
        b.classList.toggle('active', on);
        b.setAttribute('aria-selected', on ? 'true' : 'false');
    });
    document.getElementById('image-attachment-list').classList.toggle('hidden', src !== 'page');
    document.querySelector('#insert-image-lightbox .insert-image-upload')?.classList.toggle('hidden', src !== 'page');
    document.getElementById('insert-image-library').classList.toggle('hidden', src !== 'library');
    if (src === 'library') await renderLibrary(); else await renderImageList(selectedImagePath);
};

/** The tab bar and the library pane, made once, above the attachment list. */
const ensureImageTabs = () => {
    if (document.getElementById('insert-image-tabs')) return;
    const list = document.getElementById('image-attachment-list');
    const tabs = el('div', 'insert-image-tabs');
    tabs.id = 'insert-image-tabs';
    tabs.setAttribute('role', 'tablist');
    [['page', 'img.source-page'], ['library', 'img.source-library']].forEach(([src, key]) => {
        const b = el('button', 'insert-image-tab', t(key));
        b.type = 'button';
        b.dataset.src = src;
        b.setAttribute('role', 'tab');
        b.addEventListener('click', () => showImageSource(src));
        tabs.appendChild(b);
    });
    const pane = el('div', 'insert-image-library hidden');
    pane.id = 'insert-image-library';
    list.before(tabs);
    list.after(pane);
};

export const openImageLightbox = async () => {
    selectedImagePath = null;
    document.getElementById('insert-image-selected').classList.add('hidden');
    document.getElementById('insert-image-confirm-btn').disabled = true;
    document.getElementById('insert-image-width').value = '';
    document.getElementById('insert-image-height').value = '';
    ensureImageTabs();
    // The tabs only when there is a library to choose from; the last tab used otherwise.
    const hasLibs = librariesInTree().length > 0;
    document.getElementById('insert-image-tabs').classList.toggle('hidden', !hasLibs);
    await showImageSource(hasLibs ? imageSource : 'page');
    document.getElementById('insert-image-lightbox').classList.remove('hidden');
};

// ── C: Insert Diagram ────────────────────────────────────────────────────────

export const openDiagramInsertLightbox = async () => {
    const result = await api.call('list');
    if (!result.success) return;
    const container = document.getElementById('insert-diagram-tree');
    container.innerHTML = '';
    const tree = buildFilteredTree(result.data, item => item.path?.endsWith('.drawio'));
    if (tree) container.appendChild(tree);
    else container.innerHTML = '<p class="insert-empty-msg">No diagrams found.</p>';
    document.getElementById('insert-diagram-lightbox').classList.remove('hidden');
};

// ── D: Insert List ───────────────────────────────────────────────────────────

let pendingListId = null;

const showListViewPicker = async (id, path) => {
    pendingListId = id;
    const contentResult = await api.call('get', { file: path });
    if (!contentResult.success || !contentResult.data) return;
    const listData = JSON.parse(contentResult.data);
    const views = listData.views || [];
    const viewsEl = document.getElementById('insert-list-views');
    viewsEl.innerHTML = '';

    const makeOption = (value, label, checked) => {
        const lbl = document.createElement('label');
        lbl.className = 'insert-list-view-item';
        const radio = document.createElement('input');
        radio.type = 'radio';
        radio.name = 'insert-list-view';
        radio.value = value;
        radio.checked = checked;
        lbl.appendChild(radio);
        lbl.appendChild(document.createTextNode(' ' + label));
        viewsEl.appendChild(lbl);
    };

    makeOption('', t('list.all-items'), true);
    views.forEach(v => makeOption(v.name, v.name, false));

    document.getElementById('insert-list-step-1').classList.add('hidden');
    document.getElementById('insert-list-step-2').classList.remove('hidden');
};

export const openListInsertLightbox = async () => {
    const result = await api.call('list');
    if (!result.success) return;
    const container = document.getElementById('insert-list-tree');
    container.innerHTML = '';
    const tree = buildFilteredTree(result.data, item => item.path?.endsWith('.list'));
    if (tree) container.appendChild(tree);
    else container.innerHTML = '<p class="insert-empty-msg">No lists found.</p>';
    document.getElementById('insert-list-step-1').classList.remove('hidden');
    document.getElementById('insert-list-step-2').classList.add('hidden');
    document.getElementById('insert-list-lightbox').classList.remove('hidden');
};

// ── init ─────────────────────────────────────────────────────────────────────

export const init = () => {
    const closeEl = (id) => document.getElementById(id).classList.add('hidden');

    // A: Include Page
    const includeLightbox = document.getElementById('include-lightbox');
    document.getElementById('include-lightbox-close-btn').addEventListener('click', () => closeEl('include-lightbox'));
    includeLightbox.addEventListener('click', e => { if (e.target === includeLightbox) closeEl('include-lightbox'); });
    document.getElementById('include-file-tree').addEventListener('click', e => {
        const item = e.target.closest('[data-type="file"]');
        if (!item?.dataset.id) return;
        insertBlock(`{include:${item.dataset.id}}`);
        closeEl('include-lightbox');
    });

    // B: Insert Image
    const imageLightbox = document.getElementById('insert-image-lightbox');
    document.getElementById('insert-image-close-btn').addEventListener('click', () => closeEl('insert-image-lightbox'));
    imageLightbox.addEventListener('click', e => { if (e.target === imageLightbox) closeEl('insert-image-lightbox'); });

    const imageUploadInput = document.getElementById('image-upload-input');
    document.getElementById('upload-image-btn').addEventListener('click', () => imageUploadInput.click());
    imageUploadInput.addEventListener('change', async () => {
        const file = imageUploadInput.files[0];
        if (!file || !state.currentPagePath) return;
        const formData = new FormData();
        formData.append('file', file);
        formData.append('page_path', state.currentPagePath);
        const spaceQs = state.currentSpace ? `&space=${encodeURIComponent(state.currentSpace)}` : '';
        const resp = await fetch(`api.php?action=upload_attachment${spaceQs}`, { method: 'POST', body: formData });
        const result = await resp.json();
        if (result.success) {
            showToast(t('img.uploaded'), 'success');
            await renderImageList(state.currentPagePath + '.uploads/' + file.name);
        } else {
            showToast(result.message || t('img.upload-failed'), 'error');
        }
        imageUploadInput.value = '';
    });

    document.getElementById('insert-image-confirm-btn').addEventListener('click', () => {
        if (!selectedImagePath) return;
        const w = document.getElementById('insert-image-width').value.trim();
        const h = document.getElementById('insert-image-height').value.trim();
        const url = fileSrc(selectedImagePath);
        const filename = selectedImagePath.split('/').pop();
        if (isHtmlPage()) {
            htmlImage(url, filename, w, h);
            closeEl('insert-image-lightbox');
            return;
        }
        // imageMarkup — the rule paste and drag-and-drop use — escapes the name and the
        // sizes; this built the <img> from them raw.
        insertMarkdown(imageMarkup(url, filename, w, h));
        closeEl('insert-image-lightbox');
    });

    // C: Insert Diagram
    const diagramInsertLightbox = document.getElementById('insert-diagram-lightbox');
    document.getElementById('insert-diagram-close-btn').addEventListener('click', () => closeEl('insert-diagram-lightbox'));
    diagramInsertLightbox.addEventListener('click', e => { if (e.target === diagramInsertLightbox) closeEl('insert-diagram-lightbox'); });
    document.getElementById('insert-diagram-tree').addEventListener('click', e => {
        const item = e.target.closest('[data-type="diagram"]');
        if (!item?.dataset.id) return;
        insertBlock(`{diagram:${item.dataset.id}}`);
        closeEl('insert-diagram-lightbox');
    });

    // D: Insert List
    const listInsertLightbox = document.getElementById('insert-list-lightbox');
    document.getElementById('insert-list-close-btn').addEventListener('click', () => closeEl('insert-list-lightbox'));
    listInsertLightbox.addEventListener('click', e => { if (e.target === listInsertLightbox) closeEl('insert-list-lightbox'); });
    document.getElementById('insert-list-tree').addEventListener('click', e => {
        const item = e.target.closest('[data-type="list"]');
        if (!item?.dataset.id || !item?.dataset.path) return;
        showListViewPicker(item.dataset.id, item.dataset.path);
    });
    document.getElementById('insert-list-back-btn').addEventListener('click', () => {
        document.getElementById('insert-list-step-1').classList.remove('hidden');
        document.getElementById('insert-list-step-2').classList.add('hidden');
    });
    document.getElementById('insert-list-confirm-btn').addEventListener('click', () => {
        if (!pendingListId) return;
        const selected = document.querySelector('#insert-list-views input[name="insert-list-view"]:checked');
        const viewName = selected?.value ?? '';
        const tag = viewName ? `{list:${pendingListId}:${viewName}}` : `{list:${pendingListId}}`;
        insertBlock(tag);
        closeEl('insert-list-lightbox');
    });
};
