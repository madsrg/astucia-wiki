// Astucia Wiki — Copyright (C) 2026 Mads Rotwitt
// Free software under the GNU GPL v3 or later. See LICENSE for the full notice,
// or <https://www.gnu.org/licenses/>. Distributed WITHOUT ANY WARRANTY.
//
// Purge from a menu: the ⋯ menu of a chat opened as a page, and the button in the Page Chat
// panel's header. Both offer the same four choices and ask the same question `/purge` asks,
// then send the same request — pinned messages and a queued job's placeholder survive, as
// they do every purge (wiki_chat_purge_keep_last). Readers, commenters and read-only Spaces
// never see either control (styles.css), and the server refuses them anyway.
import { api } from './api.js';
import { confirmModal, showToast } from './utils.js';
import { t } from '../i18n/index.js';

/** How many of the newest messages each choice keeps; 0 is "All". */
export const PURGE_CHOICES = [0, 1, 5, 10];

export const purgeChoiceLabel = (keep) =>
    keep === 0 ? t('chat.purge-all') : t('chat.purge-keep', { n: keep });

/** One button per choice, `data-keep` on each, built with `className`. */
export const purgeChoiceButtons = (className) => PURGE_CHOICES.map(keep => {
    const b = document.createElement('button');
    b.type = 'button';
    b.className = className;
    b.dataset.keep = String(keep);
    b.textContent = purgeChoiceLabel(keep);
    return b;
});

/**
 * Ask, then purge. Returns the thread as it is afterwards, or null when the person said no
 * or the server refused (which has then been said in a toast).
 */
export const purgeChat = async (path, keep) => {
    const ok = await confirmModal(
        keep === 0 ? t('chat.cmd.purge-confirm-all') : t('chat.cmd.purge-confirm', { keep }),
        { confirmLabel: t('chat.cmd.purge-btn'), dangerous: true });
    if (!ok) return null;
    const res = await api.call('purge_chat_messages', { file: path, keep }, 'POST');
    if (!res.success) { showToast(res.message || t('chat.cmd.purge-fail'), 'error'); return null; }
    return res.data;
};
