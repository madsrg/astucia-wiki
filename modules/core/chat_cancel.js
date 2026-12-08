// Astucia Wiki — Copyright (C) 2026 Mads Rotwitt
// Free software under the GNU GPL v3 or later. See LICENSE for the full notice,
// or <https://www.gnu.org/licenses/>. Distributed WITHOUT ANY WARRANTY.
//
// Cancelling a request to an AI user, shared by the chat page and Page Chat.
//
// The usual reason to cancel is to change what was asked, so a cancel takes the request
// back: the server removes the person's message and the AI's placeholder from the thread
// and answers with the message's text (`restore_text`), which goes back into the composer
// (page_chat.php, wiki_chat_take_back). Somebody else's request — an administrator
// cancelling — leaves a "cancelled" notice instead and restores nothing.
//
// The "AI is working" modal can be cancelled before the browser has heard the reply's
// placeholder id: the message is sent with a `client_ref` of the browser's making, stored
// on the placeholder, and the cancel names that instead.
import { api } from './api.js';

/** A reference for a message being sent, to name its placeholder before its id is known. */
export const newClientRef = () =>
    Date.now().toString(36) + '-' + Math.random().toString(36).slice(2, 12);

const sleep = (ms) => new Promise(r => setTimeout(r, ms));

/**
 * Cancel the inline AI reply to a message — by placeholder `id`, or by the `ref` it was
 * sent with. Resolves to one of:
 *   { data, restoreText }  cancelled; `data` is the thread now, `restoreText` the message
 *                          to put back (null when it was not the canceller's own)
 *   { restoreText }        the message never reached the thread — put back what was typed
 *   { tooLate: true }      the answer was already there
 *   { error }              refused, with the server's reason
 */
export const cancelAiRequest = async ({ file, id = null, ref = null, typed = '' }) => {
    const params = { file };
    if (id) params.id = id;
    if (ref) params.ref = ref;
    let res = await api.call('cancel_pending_chat_message', params, 'POST');
    // A Cancel pressed the moment the message was sent can reach the server before the
    // message does. Once more, a moment later.
    if (!res?.success && ref && !id) {
        await sleep(1000);
        res = await api.call('cancel_pending_chat_message', params, 'POST');
    }
    if (res?.success) return { data: res.data, restoreText: res.restore_text ?? null };
    if (!ref) return { error: res?.message || '' };
    // Not pending: either the reply came first, or the message was never posted at all.
    // The placeholder keeps its `client_ref` once answered, which tells the two apart.
    const thread = await api.call('chat_messages', { file, limit: 200 });
    const posted = (thread?.messages || []).some(m => m.client_ref === ref);
    return posted ? { tooLate: true } : { restoreText: typed };
};

/**
 * Put a taken-back request into a composer. Something typed since is kept, after it —
 * a cancel must never cost the person what they are writing now. A Cancel that aborted
 * the send before it came back finds the text still in the box (it is cleared only once
 * the message is posted), and must not add it a second time.
 */
export const restoreToComposer = (textarea, text, resize) => {
    if (!textarea || !text) return;
    const now = textarea.value.trim();
    if (now === text.trim() || now.startsWith(text.trim() + '\n')) {
        textarea.focus();
        return;
    }
    textarea.value = now ? `${text}\n${textarea.value}` : text;
    resize?.(textarea);
    textarea.focus();
    textarea.setSelectionRange(text.length, text.length);
};
