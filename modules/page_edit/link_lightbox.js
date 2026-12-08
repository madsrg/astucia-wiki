// Astucia Wiki — Copyright (C) 2026 Mads Rotwitt
// Free software under the GNU GPL v3 or later. See LICENSE for the full notice,
// or <https://www.gnu.org/licenses/>. Distributed WITHOUT ANY WARRANTY.
import { api } from '../core/api.js';
import { state } from '../core/state.js';
import { icons } from '../core/icons.js';
import { renderTree } from '../file_tree/index.js';
import { insertMarkdown, insertBlock } from './editor.js';
import { isHtmlPage, link as htmlLink } from './html_insert.js';
import { t } from '../i18n/index.js';

const closeLinkLightbox = () => {
    document.getElementById('link-lightbox').classList.add('hidden');
};

const closeExternalLinkLightbox = () => {
    document.getElementById('external-link-lightbox').classList.add('hidden');
};

const loadLinkTree = async (space) => {
    const linkFileTree = document.getElementById('link-file-tree');
    linkFileTree.innerHTML = '<em style="color:var(--text-muted);padding:0.5rem">Loading…</em>';
    const result = await api.call('list', { space });
    if (result.success) {
        linkFileTree.innerHTML = '';
        renderTree(result.data, linkFileTree);
        if (state.linkInsertionMode === 'include') onlyMarkdown(linkFileTree);
    }
};

const isMarkdown = (el) => el.dataset.type === 'file' && /\.md$/i.test(el.dataset.path || '');

/**
 * Include page (Alt+P): leave only Markdown pages, and the folders that lead to one.
 * {include:ID} pastes the page's text in, which for a chat, list, JSON page, diagram or
 * saved search is its raw data. Folders are pruned bottom-up — a folder holding nothing
 * that can be included is a dead end in this dialog.
 */
const onlyMarkdown = (root) => {
    const items = [...root.querySelectorAll('li')].reverse();   // children before parents
    for (const li of items) {
        const c = li.querySelector(':scope > .file-item-content');
        if (!c) continue;
        const keep = c.dataset.type === 'folder' ? !!li.querySelector('li') : isMarkdown(c);
        if (!keep) li.remove();
    }
    if (!root.querySelector('li')) {
        const em = document.createElement('em');
        em.style.cssText = 'color:var(--text-muted);padding:0.5rem';
        em.textContent = t('link.no-includable');
        root.replaceChildren(em);
    }
};

export const openLinkLightbox = async () => {
    const spaceSelect = document.getElementById('link-space-select');
    const spaceGroup  = document.getElementById('link-space-group');

    const spacesResult = await api.call('list_spaces');
    if (spacesResult.success && Array.isArray(spacesResult.data) && spacesResult.data.length > 1) {
        spaceSelect.innerHTML = '';
        spacesResult.data.forEach(s => {
            const opt = document.createElement('option');
            opt.value = s;
            opt.textContent = s;
            if (s === state.currentSpace) opt.selected = true;
            spaceSelect.appendChild(opt);
        });
        spaceGroup.classList.remove('hidden');
    } else {
        spaceGroup.classList.add('hidden');
    }

    document.getElementById('link-lightbox').classList.remove('hidden');
    await loadLinkTree(state.currentSpace);
};

export const openExternalLinkLightbox = () => {
    const editor = document.getElementById('editor-container');
    const selectedText = editor.value.substring(editor.selectionStart, editor.selectionEnd);
    document.getElementById('external-link-text').value = selectedText;
    document.getElementById('external-link-url').value = '';
    document.getElementById('external-link-lightbox').classList.remove('hidden');
    document.getElementById('external-link-url').focus();
};

export const init = () => {
    const linkLightbox     = document.getElementById('link-lightbox');
    const linkLightboxCloseBtn = document.getElementById('link-lightbox-close-btn');
    const linkFileTree     = document.getElementById('link-file-tree');
    const spaceSelect      = document.getElementById('link-space-select');
    const editor           = document.getElementById('editor-container');

    spaceSelect.addEventListener('change', () => loadLinkTree(spaceSelect.value));

    linkFileTree.addEventListener('click', (e) => {
        const contentTarget = e.target.closest('.file-item-content');
        if (!contentTarget) return;

        const type = contentTarget.dataset.type;
        const id   = contentTarget.dataset.id;

        // The tree's node types (file_tree, not currentPageType): Markdown and JSON pages
        // are 'file', the other page files have their own. Any page can be linked to by id;
        // only a Markdown page can be included (onlyMarkdown hides the rest in that mode).
        // Clicking one of those used to do nothing at all, in either mode.
        const linkable = ['file', 'chat', 'list', 'diagram', 'search'].includes(type);
        if (linkable && id && (state.linkInsertionMode !== 'include' || isMarkdown(contentTarget))) {
            if (state.linkInsertionMode === 'include') {
                insertBlock(`{include:${id}}`);
            } else {
                const selected = editor.value.substring(editor.selectionStart, editor.selectionEnd);
                const linkText = selected || contentTarget.querySelector('span:last-child').textContent.trim();
                const selectedSpace = spaceSelect.value || state.currentSpace;
                const spaceSuffix = selectedSpace ? `&space=${encodeURIComponent(selectedSpace)}` : '';
                if (isHtmlPage()) htmlLink(`?pageid=${id}${spaceSuffix}`, linkText, !!selected);
                else insertMarkdown(`[${linkText}](?pageid=${id}${spaceSuffix})`);
            }
            closeLinkLightbox();
        } else if (type === 'folder') {
            const childUl = contentTarget.parentElement.querySelector('ul');
            const iconEl  = contentTarget.querySelector('.folder-icon');
            if (childUl) {
                const isHidden = childUl.style.display === 'none';
                childUl.style.display = isHidden ? 'block' : 'none';
                iconEl.innerHTML = isHidden ? icons.folderOpen : icons.folder;
            }
        }
    });

    linkLightboxCloseBtn.addEventListener('click', closeLinkLightbox);
    linkLightbox.addEventListener('click', (e) => {
        if (e.target === linkLightbox) closeLinkLightbox();
    });

    // External link lightbox
    const extLightbox   = document.getElementById('external-link-lightbox');
    const extCloseBtn   = document.getElementById('external-link-close-btn');
    const extUrlInput   = document.getElementById('external-link-url');
    const extTextInput  = document.getElementById('external-link-text');
    const extInsertBtn  = document.getElementById('external-link-insert-btn');

    const doInsertExternal = () => {
        const url  = extUrlInput.value.trim();
        const text = extTextInput.value.trim() || url;
        if (!url) return;
        if (isHtmlPage()) htmlLink(url, text);
        else insertMarkdown(`[${text}](${url})`);
        closeExternalLinkLightbox();
    };

    extInsertBtn.addEventListener('click', doInsertExternal);
    extCloseBtn.addEventListener('click', closeExternalLinkLightbox);
    extLightbox.addEventListener('click', (e) => { if (e.target === extLightbox) closeExternalLinkLightbox(); });

    extUrlInput.addEventListener('keydown', (e) => {
        if (e.key === 'Enter')  { e.preventDefault(); doInsertExternal(); }
        if (e.key === 'Escape') closeExternalLinkLightbox();
    });
    extTextInput.addEventListener('keydown', (e) => {
        if (e.key === 'Enter')  { e.preventDefault(); doInsertExternal(); }
        if (e.key === 'Escape') closeExternalLinkLightbox();
    });
};
