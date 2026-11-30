// Astucia Wiki — Copyright (C) 2026 Mads Rotwitt
// Free software under the GNU GPL v3 or later. See LICENSE for the full notice,
// or <https://www.gnu.org/licenses/>. Distributed WITHOUT ANY WARRANTY.
/**
 * What pasting and dragging an image into a page share: the size question, asked before
 * anything is uploaded, and the markup rule — the same as Insert → Image.
 */
import { confirmModal } from '../core/utils.js';
import { escAttr } from './html_insert.js';
import { t } from '../i18n/index.js';

const esc = (s) => String(s ?? '').replace(/&/g, '&amp;').replace(/</g, '&lt;').replace(/>/g, '&gt;').replace(/"/g, '&quot;');

/**
 * The markup for one image — the same rule as Insert → Image: a plain Markdown image when no
 * size is given, an <img> with width/height when one is, and always an <img> on an HTML page.
 */
export const imageMarkup = (src, name, w = '', h = '', html = false) => {
    if (html || w || h) {
        return `<img src="${escAttr(src)}" alt="${escAttr(name)}"`
            + (w ? ` width="${escAttr(w)}"` : '') + (h ? ` height="${escAttr(h)}"` : '') + '>';
    }
    return `![${String(name).replace(/[[\]]/g, '')}](${src})`;
};


/**
 * One question for every image pasted or dropped at once. Resolves to {w, h}, or null for
 * Cancel. `names: false` for a paste: a clipboard image has no name of its own (the browser
 * calls every one "image.png"), so listing it says nothing.
 */
export const askSize = async (files, { names: showNames = true } = {}) => {
    const names = !showNames ? '' : files.slice(0, 5).map(f => `<li>${esc(f.name)}</li>`).join('')
        + (files.length > 5 ? `<li>${esc(t('img.drop-more', { n: files.length - 5 }))}</li>` : '');
    const ok = await confirmModal(t('img.drop-title', { n: files.length }), {
        messageHtml: `${names ? `<ul class="image-drop-names">${names}</ul>` : ''}
            <div class="insert-image-dims image-drop-dims">
                <label><span>${esc(t('img.width'))}</span><input type="number" id="drop-image-width" placeholder="auto" min="1" class="form-control insert-dim-input"></label>
                <label><span>${esc(t('img.height'))}</span><input type="number" id="drop-image-height" placeholder="auto" min="1" class="form-control insert-dim-input"></label>
            </div>
            <p class="form-hint">${esc(t(files.length > 1 ? 'img.drop-size-hint' : 'img.size-hint'))}</p>`,
        confirmLabel: t('img.insert-btn'),
    });
    if (!ok) return null;
    const val = (id) => {
        const n = parseInt(document.getElementById(id)?.value || '', 10);
        return n > 0 ? String(n) : '';
    };
    return { w: val('drop-image-width'), h: val('drop-image-height') };
};

