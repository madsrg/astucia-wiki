// Astucia Wiki — Copyright (C) 2026 Mads Rotwitt
// Free software under the GNU GPL v3 or later. See LICENSE for the full notice,
// or <https://www.gnu.org/licenses/>. Distributed WITHOUT ANY WARRANTY.
/**
 * Dragging images from the desktop onto a Markdown page — in edit mode and in read mode.
 *
 * Asks for the size first (Width/Height, as Insert → Image does; blank = original size, one
 * answer for every image dropped together), so Cancel uploads nothing. Then each image is
 * uploaded as an attachment of the page — the paste path's `uploadImageAttachment()`, keeping
 * the file's own name and never replacing one (photo.jpg, photo2.jpg …) — and linked:
 *
 * - **Edit mode**: at the caret of the editor it was dropped on (the classic textarea or the
 *   inline editor's block), like a paste. Nothing is saved; Save does that.
 * - **Read mode**: appended to the end of the page and saved at once (the user's choice,
 *   2026-11-30 — the rendered page has no caret and no reliable map back to the Markdown).
 *   Saved on the body and rev fetched just before, so a change made since the page was
 *   opened is kept, and one made in the instant between is refused rather than overwritten.
 *
 * Not offered where the page cannot be changed: a reader, a read-only Space, a generated page.
 * A drag that carries no image is left to the browser, as a paste with no image is.
 */
import { state } from '../core/state.js';
import { api } from '../core/api.js';
import { showToast } from '../core/utils.js';
import { insertMarkdown } from './editor.js';
import { isHtmlPage } from './html_insert.js';
import { askSize, imageMarkup } from './image_insert.js';
import { uploadImageAttachment } from './paste_image.js';
import { renderAttachments } from '../attachments/index.js';
import { t } from '../i18n/index.js';

const isEditorTextarea = (el) => el instanceof HTMLTextAreaElement
    && (el.id === 'editor-container' || !!el.closest('.wiki-block.inline-block-editing'));

/** Whether this page may be changed by this person here — the same lines the UI draws. */
const pageWritable = () => state.currentPageType === 'md' && !!state.currentPagePath
    && !document.body.classList.contains('role-reader')
    && !document.body.classList.contains('space-readonly')
    && !document.body.classList.contains('page-generated');

const dragHasImage = (dt) => [...(dt?.items ?? [])].some(i => i.kind === 'file' && i.type.startsWith('image/'));
const droppedImages = (dt) => [...(dt?.files ?? [])].filter(f => f.type.startsWith('image/'));

/** Where a drop at this element would go: the editor's textarea, the read view, or nowhere. */
const dropTarget = (el) => {
    if (!pageWritable()) return null;
    if (state.isEditing) return isEditorTextarea(el) ? el : null;
    return el?.closest?.('#viewer-content') || null;
};

// The outline, cleared a moment after the last dragover — `dragleave` fires for every child
// the pointer crosses, so it cannot say when the drag has really left.
let _marked = null;
let _unmarkTimer = null;
const mark = (el) => {
    if (_marked !== el) { _marked?.classList.remove('image-drop-target'); _marked = el; el.classList.add('image-drop-target'); }
    clearTimeout(_unmarkTimer);
    _unmarkTimer = setTimeout(unmark, 150);
};
const unmark = () => { _marked?.classList.remove('image-drop-target'); _marked = null; };

/** Upload every file; resolves to the markup of each one uploaded, in order. */
const uploadAll = async (files, pagePath, space, size, html) => {
    const spaceQs = space ? `&space=${encodeURIComponent(space)}` : '';
    const out = [];
    for (const file of files) {
        let result;
        try { result = await uploadImageAttachment(file, file.name || 'image.png', pagePath, space); }
        catch { result = { success: false }; }
        if (!result.success) { showToast(result.message || t('img.upload-failed'), 'error'); break; }
        const src = `getfile.php?path=${encodeURIComponent(`${pagePath}.uploads/${result.filename}`)}${spaceQs}`;
        out.push(imageMarkup(src, result.filename, size.w, size.h, html));
    }
    return out;
};

const dropIntoEditor = async (textarea, files) => {
    const pagePath = state.currentPagePath;
    const space    = state.currentSpace;
    const size = await askSize(files);
    if (!size) return;
    showToast(t('img.pasting'));
    const marks = await uploadAll(files, pagePath, space, size, isHtmlPage());
    if (!marks.length) return;
    // Navigated away, or left edit mode, while uploading: the link must not land elsewhere.
    if (state.currentPagePath !== pagePath || !state.isEditing) return;
    textarea.focus();
    insertMarkdown(marks.join('\n'));
    showToast(t('img.uploaded'), 'success');
    renderAttachments();
};

const dropIntoPage = async (files) => {
    const pagePath = state.currentPagePath;
    const space    = state.currentSpace;
    const size = await askSize(files);
    if (!size) return;
    showToast(t('img.pasting'));
    const marks = await uploadAll(files, pagePath, space, size, isHtmlPage());
    if (!marks.length) return;
    if (state.currentPagePath !== pagePath || state.isEditing) {
        showToast(t('img.drop-not-added'), 'error');   // uploaded, but the page moved on
        return;
    }
    // The body as it is on disk now, and its rev: appending to what this view loaded would
    // drop a change made since, and the rev makes a change made in between a refusal.
    const cur = await api.call('get', { file: pagePath });
    if (!cur.success) { showToast(cur.message || t('img.drop-save-failed'), 'error'); return; }
    const body = String(cur.data ?? '').replace(/\s+$/, '');
    state.currentPageRev = cur.rev ?? state.currentPageRev;
    const { postPageSave } = await import('../core/save_conflict.js');
    let res;
    try { res = await postPageSave(pagePath, (body ? body + '\n\n' : '') + marks.join('\n\n') + '\n'); }
    catch { res = { ok: false, data: {} }; }
    if (!res.ok) {
        showToast(res.conflict ? t('img.drop-conflict') : (res.data?.message || t('img.drop-save-failed')), 'error');
        renderAttachments();
        return;
    }
    const { rebaselineFileWatch, refreshPageContent } = await import('../page_view/index.js');
    rebaselineFileWatch(pagePath, res.data.lastUpdated, res.data.size, res.data.rev);
    await refreshPageContent();
    renderAttachments();
    showToast(t('img.drop-added', { n: marks.length }), 'success');
};

// While editing, an image let go anywhere else on the page — another block in inline mode, the
// toolbar — would be opened by the browser in place of the wiki, taking the unsaved edit with
// it. Those drops are refused with a hint instead of left to the browser.
const guardedWhileEditing = (el) => state.isEditing && pageWritable() && !!el?.closest?.('.editor-wrapper');

const onDragOver = (e) => {
    if (!dragHasImage(e.dataTransfer)) return;
    const target = dropTarget(e.target);
    if (!target) {
        if (guardedWhileEditing(e.target)) { e.preventDefault(); e.dataTransfer.dropEffect = 'none'; }
        return;
    }
    e.preventDefault();               // accept the drop; the browser would open the file
    e.dataTransfer.dropEffect = 'copy';
    mark(target);
};

const onDrop = (e) => {
    if (!e.dataTransfer?.files?.length) return;
    const files = droppedImages(e.dataTransfer);
    if (!files.length) return;
    const target = dropTarget(e.target);
    if (!target) {
        if (guardedWhileEditing(e.target)) { e.preventDefault(); showToast(t('img.drop-onto-editor'), 'info'); }
        return;
    }
    e.preventDefault();
    unmark();
    if (state.isEditing) dropIntoEditor(target, files);
    else dropIntoPage(files);
};

export const init = () => {
    document.addEventListener('dragover', onDragOver);
    document.addEventListener('drop', onDrop);
};
