// Astucia Wiki — Copyright (C) 2026 Mads Rotwitt
// Free software under the GNU GPL v3 or later. See LICENSE for the full notice,
// or <https://www.gnu.org/licenses/>. Distributed WITHOUT ANY WARRANTY.
import { api } from '../core/api.js';
import { icons } from '../core/icons.js';
import { state } from '../core/state.js';
import { hidePageControls } from '../core/page_chrome.js';
import { watch, rtTopic } from '../realtime/index.js';
import { loadFilesFolder, loadFolderView, isFolderViewActive } from '../files_folder/index.js';
import { showToast, canUpload } from '../core/utils.js';
import { t } from '../i18n/index.js';
import { foldPageChats, pageOfChat, chatBadgeHtml } from '../core/page_chats.js';

// ── Large folders ─────────────────────────────────────────────────────────────
//
// A folder holding more than TREE_FOLDER_CAP pages is not drawn page by page in the
// sidebar: its subfolders still are (they are the structure you navigate by), but its
// pages are replaced by one "N items — browse…" row that opens the folder listing in the
// main area, which pages and filters them. 2,000 rows in a 250px sidebar is a list nobody
// can use, and every tree refresh rebuilt all of them.
//
// The *data* is still the whole tree (`state.fullFileTree`): 10,000 pages is ~100 KB
// gzipped and a few ms to parse, so only the drawing is capped. Code that read a page's
// id and tags off its tree row therefore falls back to that data (see treeEntry), and the
// open page is pinned into its folder (see revealAndSelectFile) so the selection still
// shows. Pickers that render with renderTree() are not capped — a link dialog that hid
// pages would make them unlinkable.
export const TREE_FOLDER_CAP = 100;

const isDirItem = (i) => i.type === 'folder' || i.type === 'filesfolder';
const pageCount = (items) => (items || []).reduce((n, i) => n + (isDirItem(i) ? 0 : 1), 0);
/** Does the sidebar draw this folder's pages as one "browse…" row? */
export const isBigFolder = (items) => pageCount(items) > TREE_FOLDER_CAP;

const escAttr = (s) => String(s ?? '').replace(/[&<>"']/g, c => ({ '&': '&amp;', '<': '&lt;', '>': '&gt;', '"': '&quot;', "'": '&#39;' }[c]));

/** The row standing in for a large folder's pages, in the tree or the browse pane. */
const bigFolderRow = (folderPath, n, cls) => {
    const li = document.createElement('li');
    li.className = cls === 'file-item-content' ? 'file-item tree-more-item' : 'tree-more-item';
    li.innerHTML = `
        <div class="${cls} tree-more" data-path="${escAttr(folderPath)}" data-type="bigfolder" data-id="" data-tags="[]" title="${escAttr(t('tree.big-folder-title'))}">
            <span class="file-item-name">
                <span class="folder-icon">${icons.list}</span>
                <span>${escAttr(t('tree.big-folder', { n: n.toLocaleString() }))}</span>
            </span>
        </div>`;
    return li;
};

/**
 * @param {object} [opts]
 *   cap         draw a large folder's pages as one "browse…" row (the sidebar only)
 *   folderPath  the folder `items` belong to — '' for the space root
 */
export const renderTree = (items, parentElement, { cap = false, folderPath = '' } = {}) => {
    const ul = document.createElement('ul');
    // A page's chat is a badge on the page, not a row of its own (core/page_chats.js).
    items = foldPageChats(items);
    const big = cap && isBigFolder(items);
    (big ? items.filter(isDirItem) : items).forEach(item => {
        const li = document.createElement('li');
        li.className = 'file-item';
        const isDiagram = item.name.endsWith('.drawio');
        const isList    = item.name.endsWith('.list');
        const isChat    = item.name.endsWith('.chat');
        const isSearch  = item.name.endsWith('.search');
        const isJson    = item.name.endsWith('.json');
        const displayName = item.name.replace(/\.(md|drawio|list|chat|search|json)$/, '');

        let icon = icons.file;
        if (item.type === 'folder') icon = icons.folder;
        if (item.type === 'filesfolder') icon = icons.filesFolder;
        if (isDiagram) icon = icons.diagram;
        if (isList)    icon = icons.list;
        if (isChat)    icon = icons.chat;
        if (isSearch)  icon = icons.search;
        if (isJson)    icon = icons.json;
        if (item.generator) icon = icons.generator;

        const itemType = isDiagram ? 'diagram' : (isList ? 'list' : (isChat ? 'chat' : (isSearch ? 'search' : item.type)));
        li.innerHTML = `
            <div class="file-item-content" data-path="${item.path}" data-type="${itemType}" data-id="${item.id || ''}" data-tags='${JSON.stringify(item.tags || [])}'${item.hasChat ? ` data-has-chat="1" title="${escAttr(t('tree.has-chat'))}"` : ''}>
                <span class="file-item-name">
                    <span class="folder-icon${item.hasChat ? ' has-page-chat' : ''}">${icon}${item.hasChat ? chatBadgeHtml() : ''}</span>
                    <span>${displayName}</span>
                </span>
            </div>
        `;
        // A large folder says how many pages it holds, since they are not listed under it.
        if (cap && item.type === 'folder' && isBigFolder(item.children)) {
            const count = document.createElement('span');
            count.className = 'tree-count';
            count.textContent = pageCount(item.children).toLocaleString();
            li.querySelector('.file-item-name').appendChild(count);
        }
        if (item.type === 'folder' && item.children && item.children.length > 0) {
            const childrenUl = renderTree(item.children, li, { cap, folderPath: item.path });
            childrenUl.style.display = 'none';
            li.appendChild(childrenUl);
        }
        ul.appendChild(li);
    });
    if (big) ul.appendChild(bigFolderRow(folderPath, pageCount(items), 'file-item-content'));
    parentElement.appendChild(ul);
    return ul;
};

/** A path's own entry in the loaded tree data, or null. */
const treeItem = (path) => {
    const parent = path.includes('/') ? path.slice(0, path.lastIndexOf('/')) : '';
    return findItemsByPath(parent).find(i => i.path === path) || null;
};

/**
 * What the tree knows about a path: its page id and tags, or null when it has no node.
 *
 * Read out of the rendered tree rather than fetched, because the tree's own click
 * handler is where `loadPage()` gets these from — `data-id` / `data-tags` on the node.
 * The whole tree is in the DOM (collapsing is CSS), so a node exists for every file,
 * which is the same assumption `revealAndSelectFile()` already makes.
 *
 * Returning null is the useful answer as much as the id is: it is how a caller asks
 * "is there a page here at all", which is what decides whether a `.chat` can be shown
 * beside a page or is a thread of its own.
 */
export const treeEntry = (path) => {
    if (!path) return null;
    const el = document.querySelector(`#file-navigator [data-path="${CSS.escape(path)}"]:not([data-type="bigfolder"])`);
    if (!el) {
        // A page inside a large folder has no row unless it is the one pinned there, and a
        // page chat never has one (it is a badge on its page); the tree data holds both
        // either way. The id comes back as a string, as a dataset would.
        const item = treeItem(path);
        return item ? { id: item.id != null ? String(item.id) : '', tags: item.tags || [] } : null;
    }
    let tags = [];
    try { tags = JSON.parse(el.dataset.tags || '[]'); } catch { tags = []; }
    return { id: el.dataset.id, tags };
};

export const findItemsByPath = (path) => {
    if (!path) return state.fullFileTree;
    let currentItems = state.fullFileTree;
    const parts = path.split('/');
    for (const part of parts) {
        const found = currentItems.find(item => item.type === 'folder' && item.name === part);
        if (found && found.children) {
            currentItems = found.children;
        } else {
            return [];
        }
    }
    return currentItems;
};

/** Whether a folder exists in the loaded tree — findItemsByPath() answers [] for a folder
 *  that is gone and for one that is merely empty, so it cannot tell. */
const folderExists = (path) => {
    let items = state.fullFileTree;
    for (const part of (path || '').split('/').filter(Boolean)) {
        const found = (items || []).find(i => i.type === 'folder' && i.name === part);
        if (!found) return false;
        items = found.children || [];
    }
    return true;
};

// Where the browse pane currently is. Kept because a file dropped on the pane's empty
// space belongs in the folder being browsed, and only this function is told which.
let _browsePath = '';

export const renderBrowsePane = (items, currentPath) => {
    _browsePath = currentPath || '';
    const fileBrowser = document.getElementById('file-browser');
    fileBrowser.innerHTML = '';
    const ul = document.createElement('ul');

    if (currentPath) {
        const parentPath = currentPath.substring(0, currentPath.lastIndexOf('/'));
        const li = document.createElement('li');
        li.innerHTML = `
            <div class="browse-item-content" data-path="${parentPath}" data-type="up">
                <span class="file-item-name">
                    <span class="folder-icon">${icons.up}</span>
                    <span>..</span>
                </span>
            </div>
        `;
        ul.appendChild(li);
    }

    // A large folder lists its subfolders and the open page, then one "browse…" row —
    // the same cap as the tree.
    items = foldPageChats(items);   // a page's chat is a badge on the page (core/page_chats.js)
    const big = isBigFolder(items);
    (big ? items.filter(i => isDirItem(i) || i.path === state.currentPagePath) : items).forEach(item => {
        const li = document.createElement('li');
        const isDiagram = item.name.endsWith('.drawio');
        const isList    = item.name.endsWith('.list');
        const isChat    = item.name.endsWith('.chat');
        const isSearch  = item.name.endsWith('.search');
        const isJson    = item.name.endsWith('.json');
        const displayName = item.name.replace(/\.(md|drawio|list|chat|search|json)$/, '');
        // A page chat open in the main area marks its page, the row it is folded into.
        const isActive = state.currentPagePath
            && (item.path === state.currentPagePath || item.path === pageOfChat(state.currentPagePath));

        let icon = icons.file;
        if (item.type === 'folder') icon = icons.folder;
        if (item.type === 'filesfolder') icon = icons.filesFolder;
        if (isDiagram) icon = icons.diagram;
        if (isList)    icon = icons.list;
        if (isChat)    icon = icons.chat;
        if (isJson)    icon = icons.json;
        if (isSearch)  icon = icons.search;
        if (item.generator) icon = icons.generator;

        const bType = isDiagram ? 'diagram' : (isList ? 'list' : (isChat ? 'chat' : (isSearch ? 'search' : item.type)));
        li.innerHTML = `
            <div class="browse-item-content ${isActive ? 'active' : ''}" data-path="${item.path}" data-type="${bType}" data-id="${item.id || ''}" data-tags='${JSON.stringify(item.tags || [])}'${item.hasChat ? ` data-has-chat="1" title="${escAttr(t('tree.has-chat'))}"` : ''}>
                <span class="file-item-name">
                    <span class="folder-icon${item.hasChat ? ' has-page-chat' : ''}">${icon}${item.hasChat ? chatBadgeHtml() : ''}</span>
                    <span>${displayName}</span>
                </span>
                ${item.type === 'folder' ? '<span class="folder-arrow">></span>' : ''}
            </div>
        `;
        ul.appendChild(li);
    });
    if (big) ul.appendChild(bigFolderRow(currentPath || '', pageCount(items), 'browse-item-content'));
    fileBrowser.appendChild(ul);
};

export const revealAndSelectFile = (path) => {
    document.querySelectorAll('#file-navigator .file-item.active').forEach(el => el.classList.remove('active'));
    // A page pinned into a large folder belongs to the selection that put it there.
    document.querySelectorAll('#file-navigator .tree-pinned').forEach(el => {
        if (el.querySelector('.file-item-content')?.dataset.path !== path) el.remove();
    });
    if (!path) return;
    // A page chat has no row of its own: its page's row is the one to mark.
    const page = pageOfChat(path);
    if (page && treeItem(page)) path = page;

    let activeEl = document.querySelector(`#file-navigator [data-path="${CSS.escape(path)}"]:not([data-type="bigfolder"])`);
    if (!activeEl) {
        // Inside a large folder: draw just this page above the folder's "browse…" row, so
        // the open page is still marked in the tree.
        const parent = path.includes('/') ? path.slice(0, path.lastIndexOf('/')) : '';
        const more = document.querySelector(`#file-navigator [data-type="bigfolder"][data-path="${CSS.escape(parent)}"]`);
        const item = more && treeItem(path);
        if (item) {
            const holder = document.createElement('div');
            renderTree([item], holder);
            const li = holder.querySelector('li');
            li.classList.add('tree-pinned');
            more.closest('li').before(li);
            activeEl = li.querySelector('.file-item-content');
        }
    }
    if (activeEl) {
        const fileItem = activeEl.closest('.file-item');
        if (fileItem) {
            fileItem.classList.add('active');
            let current = fileItem.parentElement.closest('.file-item');
            while (current) {
                const parentFolderContent = current.querySelector('.file-item-content');
                if (parentFolderContent && parentFolderContent.dataset.type === 'folder') {
                    const childUl = current.querySelector('ul');
                    const iconEl = parentFolderContent.querySelector('.folder-icon');
                    if (childUl) {
                        childUl.style.display = 'block';
                        iconEl.innerHTML = icons.folderOpen;
                    }
                }
                current = current.parentElement.closest('.file-item');
            }
        }
    }
};

/**
 * The main area for a folder selected in the *tree*: an empty viewer under the folder's
 * path. Extracted from the tree click handler because collapsing the sidebar swaps this
 * for the folder listing and expanding it swaps back (see syncFolderPane below).
 */
export const showFolderPlaceholder = (path) => {
    state.currentPagePath = path;
    state.currentPageType = 'folder';
    // The space root has no path and cannot be picked in the tree — only by expanding the
    // sidebar out of the root listing — so name it after the space rather than blank.
    document.getElementById('current-page-title').textContent = path || state.currentSpace || '';
    // Clearing the viewer only reads as "cleared" if the viewer is the pane on screen.
    // Arriving from a files library or a folder listing otherwise left that listing up
    // under the new title.
    document.getElementById('viewer-container').classList.remove('hidden');
    document.getElementById('files-folder-container').classList.add('hidden');
    document.getElementById('viewer-content').innerHTML = '';
    document.getElementById('diagram-viewer').innerHTML = '';
    hidePageControls();
    document.getElementById('page-actions-group').classList.remove('hidden');
    document.getElementById('move-btn').classList.remove('hidden');
};

/**
 * Keeps the main area in step with the sidebar while a *folder* is selected. A folder has
 * two presentations — the tree's empty viewer and the collapsed-sidebar folder listing —
 * and which one is right depends on whether the tree is on screen, so toggling the
 * sidebar has to swap between them. Call this after any change to `sidebar-collapsed`.
 * A no-op for anything that is not a folder.
 */
export const syncFolderPane = async (collapsed) => {
    if (state.currentPageType !== 'folder') return;
    const path = state.currentPagePath || '';
    // A large folder is shown as its listing either way: its pages are not in the tree.
    if (collapsed || isBigFolder(findItemsByPath(path))) {
        await loadFolderView(path);
    } else {
        showFolderPlaceholder(path);
        renderBrowsePane(findItemsByPath(path), path);
        revealAndSelectFile(path);
    }
};

// Callbacks injected by script.js to avoid circular imports
let _onGenerateTagCloud = null;
let _onLoadPage = null;

/**
 * Mark the open page's chat button when the page has a chat. The tree data is where that
 * is known — a page chat is a `.chat` beside the `.md` (core/page_chats.js) — so this runs
 * whenever the page changes and whenever the tree does: a thread created from the panel,
 * by an AI or a workflow, or in another browser shows up without reloading the page.
 */
export const syncPageChatButton = () => {
    const btn = document.getElementById('page-chat-btn');
    if (!btn) return;
    const p = state.currentPagePath || '';
    const has = state.currentPageType === 'md' && /\.md$/i.test(p) && !!treeItem(p.replace(/\.md$/i, '.chat'));
    btn.classList.toggle('has-page-chat', has);
    // Through data-i18n-title, so a language switch keeps the right wording.
    btn.dataset.i18nTitle = has ? 'page-chat.open-btn-has' : 'page-chat.open-btn';
    btn.title = t(btn.dataset.i18nTitle);
};

export const refreshFileTree = async () => {
    const fileNavigator = document.getElementById('file-navigator');
    const result = await api.call('list');
    if (result.success) {
        // The tree is rebuilt from scratch, so the folders the reader had open and the mark
        // on the open page are taken across it. Only the background poll used to do this;
        // every other caller (a save, a rename, a page chat, a tag) collapsed the tree.
        const expanded = getExpandedFolders();
        state.fullFileTree = result.data;
        fileNavigator.innerHTML = '';
        renderTree(state.fullFileTree, fileNavigator, { cap: true });
        restoreExpandedFolders(expanded);
        if (state.currentPagePath) revealAndSelectFile(state.currentPagePath);
        // Redrawn where the reader was browsing, not at the root: a refresh comes from any
        // change in the Space — a push for a page someone else saved, a tag, a poll — and
        // resetting it here sent the folder pane back to the top while a page in a folder
        // was open. A folder that has gone since falls back to the nearest one still there.
        let browseAt = _browsePath;
        while (browseAt && !folderExists(browseAt)) browseAt = browseAt.includes('/') ? browseAt.slice(0, browseAt.lastIndexOf('/')) : '';
        renderBrowsePane(findItemsByPath(browseAt), browseAt);
        if (_onGenerateTagCloud) _onGenerateTagCloud();
        // Tags travel in the tree, so a refresh is how this browser learns of a tag change
        // made in another one. Announced rather than imported: modules/tags already imports
        // this module, and it owns the open page's tag strip.
        document.dispatchEvent(new CustomEvent('wiki:treerefresh'));
        syncPageChatButton();   // a thread created or deleted anywhere shows on the open page
        // The folder listing is drawn from this tree, so it has to be repainted with it —
        // otherwise a folder created from the listing's own New menu, or one that appeared
        // from an external change, shows up only after navigating away and back.
        if (isFolderViewActive()) await loadFolderView(state.currentPagePath || '');
    }
};

// ── Background tree polling ───────────────────────────────────────────────────

const TREE_POLL_MS = 15000;
const TREE_POLL_SLOW_MS = 300000;   // safety net while push is live; see modules/realtime
let _stopTreeWatch    = null;
let _lastTreeStamp = '';

const getExpandedFolders = () => {
    const paths = new Set();
    document.querySelectorAll('#file-navigator .file-item-content[data-type="folder"]').forEach(el => {
        const childUl = el.parentElement.querySelector('ul');
        if (childUl && childUl.style.display !== 'none') paths.add(el.dataset.path);
    });
    return paths;
};

const restoreExpandedFolders = (paths) => {
    paths.forEach(path => {
        const el = document.querySelector(`#file-navigator [data-path="${CSS.escape(path)}"][data-type="folder"]`);
        if (!el) return;
        const childUl = el.parentElement.querySelector('ul');
        const iconEl  = el.querySelector('.folder-icon');
        if (childUl) { childUl.style.display = 'block'; if (iconEl) iconEl.innerHTML = icons.folderOpen; }
    });
};

export const stopTreePolling = () => {
    if (_stopTreeWatch) { _stopTreeWatch(); _stopTreeWatch = null; }
    _lastTreeStamp = '';
};

export const startTreePolling = (space) => {
    stopTreePolling();
    const pollOnce = async () => {
        const res = await api.call('tree_mtime', { space: space || '' });
        if (!res.success) return;
        // mtime *and* size: two index writes in one second share an mtime, and the second
        // would otherwise be missed until some later, unrelated change.
        const stamp = `${res.mtime || 0}:${res.size ?? ''}`;
        if (_lastTreeStamp && stamp !== _lastTreeStamp) {
            await refreshFileTree();   // keeps the open folders and the selection itself
        }
        _lastTreeStamp = stamp;
    };
    // The tree event fires for a create, delete, rename, tag change or external reconcile — the same
    // set that moves tree_mtime, which this still reads to decide whether anything changed.
    _stopTreeWatch = watch(rtTopic.tree(space), pollOnce,
                       { fast: TREE_POLL_MS, slow: TREE_POLL_SLOW_MS });
};


// ── Drag-and-drop upload ──────────────────────────────────────────────────────
//
// Drop .md files on a folder to add them as pages. Restricted to Markdown on purpose:
// the server accepts nothing else, so the two ends agree and a mis-drop is refused with
// a reason rather than half-working.
//
// Both panes are wired by delegation on their container, so nodes re-rendered by a tree
// refresh are covered without re-binding anything.

const MD_FILE = /\.md$/i;


/**
 * The folder a drop lands in: a folder under the pointer wins; a file resolves to the
 * folder holding it, so dropping "next to" a page does the obvious thing; otherwise the
 * pane's own location. Returns null for a files library, which takes uploads of its own
 * kind and not pages.
 */
const dropFolderFor = (e, pane) => {
    const el = e.target.closest(pane === 'tree' ? '.file-item-content' : '.browse-item-content');
    if (!el) return pane === 'browse' ? _browsePath : '';
    const path = el.dataset.path || '';
    switch (el.dataset.type) {
        case 'filesfolder': return null;
        case 'bigfolder':   // the row stands for the folder's pages, so it is the folder
        case 'folder':
        case 'up':          return path;
        default:            return path.includes('/') ? path.slice(0, path.lastIndexOf('/')) : '';
    }
};

export const uploadDroppedFiles = async (files, folder) => {
    const pages  = files.filter(f => MD_FILE.test(f.name));
    const others = files.length - pages.length;
    if (!pages.length) {
        showToast(t('tree.drop-none'), 'error');
        return;
    }
    showToast(t('tree.drop-uploading', { n: pages.length }), 'info');

    let done = 0, renamed = 0, failed = 0;
    for (const file of pages) {
        // One request per file: it keeps each upload inside PHP's upload_max_filesize
        // rather than summing them into post_max_size, and one failure does not take
        // the rest of the drop with it.
        const res = await api.call('upload_page', { file, folder }, 'POST');
        if (res?.success) { done++; if (res.renamed) renamed++; }
        else failed++;
    }

    await refreshFileTree();

    const parts = [];
    if (done)    parts.push(t('tree.drop-done', { n: done }));
    if (renamed) parts.push(t('tree.drop-renamed', { n: renamed }));
    if (others)  parts.push(t('tree.drop-skipped', { n: others }));
    if (failed)  parts.push(t('tree.drop-failed', { n: failed }));
    showToast(parts.join(' · '), failed ? 'error' : 'info');
};

const wireDropZone = (container, pane) => {
    let hovered = null;
    const clear = () => {
        hovered?.classList.remove('drop-target');
        container.classList.remove('drop-target-root');
        hovered = null;
    };

    container.addEventListener('dragover', (e) => {
        // Only file drags, and only when this user could actually write here. Without
        // preventDefault the browser navigates away to the dropped file.
        if (!canUpload() || ![...(e.dataTransfer?.types || [])].includes('Files')) return;
        e.preventDefault();
        const folder = dropFolderFor(e, pane);
        if (folder === null) { e.dataTransfer.dropEffect = 'none'; clear(); return; }
        e.dataTransfer.dropEffect = 'copy';

        const el = e.target.closest('.file-item-content, .browse-item-content');
        const highlight = (el && el.dataset.type === 'folder') ? el : null;
        if (highlight !== hovered) {
            hovered?.classList.remove('drop-target');
            hovered = highlight;
            hovered?.classList.add('drop-target');
        }
        // Nothing specific under the pointer: the whole pane is the target, so say so.
        container.classList.toggle('drop-target-root', !hovered);
    });

    container.addEventListener('dragleave', (e) => {
        if (!container.contains(e.relatedTarget)) clear();
    });

    container.addEventListener('drop', async (e) => {
        if (![...(e.dataTransfer?.types || [])].includes('Files')) return;
        e.preventDefault();
        const folder = dropFolderFor(e, pane);
        clear();
        if (!canUpload()) return;
        if (folder === null) { showToast(t('tree.drop-filesfolder'), 'error'); return; }
        const files = [...(e.dataTransfer.files || [])];
        if (files.length) await uploadDroppedFiles(files, folder);
    });
};

// Ctrl/Cmd+click gives the page a tab of its own instead of reusing the preview slot —
// the same gesture that opens a link in a new tab in the browser around us.
const openIntent = (e) => ((e.ctrlKey || e.metaKey) ? 'permanent' : 'preview');

export const init = ({ onLoadPage, onGenerateTagCloud }) => {
    _onLoadPage = onLoadPage;
    _onGenerateTagCloud = onGenerateTagCloud;

    const fileNavigator = document.getElementById('file-navigator');
    const fileBrowser = document.getElementById('file-browser');

    wireDropZone(fileNavigator, 'tree');
    wireDropZone(fileBrowser, 'browse');

    // --- Browse pane clicks ---
    fileBrowser.addEventListener('click', (e) => {
        const target = e.target.closest('.browse-item-content');
        if (!target) return;
        const path = target.dataset.path;
        const type = target.dataset.type;
        if (type === 'bigfolder') {
            loadFolderView(path);
        } else if (type === 'folder' || type === 'up') {
            renderBrowsePane(findItemsByPath(path), path);
            revealAndSelectFile(path);
        } else if (type === 'filesfolder') {
            loadFilesFolder(path);
            revealAndSelectFile(path);
        } else {
            const id = target.dataset.id;
            const tags = JSON.parse(target.dataset.tags || '[]');
            _onLoadPage(path, id, tags, { intent: openIntent(e) });
            revealAndSelectFile(path);
        }
    });

    // --- Tree pane clicks ---
    fileNavigator.addEventListener('click', (e) => {
        const contentTarget = e.target.closest('.file-item-content');
        if (!contentTarget) return;

        const path = contentTarget.dataset.path;
        const type = contentTarget.dataset.type;
        const id = contentTarget.dataset.id;
        const tags = JSON.parse(contentTarget.dataset.tags);

        if (type === 'bigfolder') {
            // The folder is what gets selected, not this row; loadFolderView marks it.
            loadFolderView(path);
            return;
        }

        document.querySelectorAll('#file-navigator .file-item.active').forEach(el => el.classList.remove('active'));
        contentTarget.closest('.file-item').classList.add('active');

        if (type === 'file' || type === 'diagram' || type === 'list' || type === 'chat' || type === 'search') {
            _onLoadPage(path, id, tags, { intent: openIntent(e) });
        } else if (type === 'filesfolder') {
            loadFilesFolder(path);
        } else if (type === 'folder') {
            const big = isBigFolder(findItemsByPath(path));
            // A large folder's pages are not in the tree, so its listing is what the main
            // area shows; any other folder keeps the empty viewer under its path.
            if (!big) showFolderPlaceholder(path);

            const childUl = contentTarget.parentElement.querySelector('ul');
            const iconEl = contentTarget.querySelector('.folder-icon');
            if (childUl) {
                const isHidden = childUl.style.display === 'none';
                childUl.style.display = isHidden ? 'block' : 'none';
                iconEl.innerHTML = isHidden ? icons.folderOpen : icons.folder;
            }

            if (big) loadFolderView(path);
            else renderBrowsePane(findItemsByPath(path), path);
        }
    });
};
