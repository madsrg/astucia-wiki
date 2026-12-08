// Astucia Wiki — Copyright (C) 2026 Mads Rotwitt
// Free software under the GNU GPL v3 or later. See LICENSE for the full notice,
// or <https://www.gnu.org/licenses/>. Distributed WITHOUT ANY WARRANTY.
import { api } from '../core/api.js';
import { state } from '../core/state.js';
import { watch, rtTopic } from '../realtime/index.js';
import { paintAvatar, repaintAvatars } from '../core/avatars.js';
import { showToast, confirmModal, highlightMentions, externalizeLinks, continuesChatRun, chatCommandAllowed, isCommenter } from '../core/utils.js';
import { getUsers, getAiMentionables, getPeopleMentionables } from '../core/users.js';
import { getMcpServers } from '../core/mcp_servers.js';
import { skillTypeahead } from '../core/skills.js';
import { t } from '../i18n/index.js';
import { EMOJIS } from '../core/emojis.js';
import { openAiModal, closeAiModal, checkAiModal, startStatusPoll } from '../core/ai_modal.js';
import { newClientRef, cancelAiRequest, restoreToComposer } from '../core/chat_cancel.js';
import { aiStatusStep, jobStatusElementId, syncJobStatus, stopJobStatus, jobCancelButton } from '../core/ai_status.js';
import { getFocusAi, setFocusAi, renameFocusKey, applyFocus, createFocusChip, firstMentionedAi } from '../core/chat_focus.js';
import { treeEntry, revealAndSelectFile, refreshFileTree } from '../file_tree/index.js';
import { purgeChoiceButtons, purgeChat } from '../core/chat_purge.js';

const POLL_MS = 5000;
const POLL_SLOW_MS = 120000;   // the safety net while push is live; see modules/realtime
const CHAT_COMMANDS = [
    { name: 'newTopic',  description: t('chat.cmd.new-topic') },
    { name: 'me',        description: t('chat.cmd.me') },
    { name: 'topic',     description: t('chat.cmd.topic') },
    { name: 'purge',     description: t('chat.cmd.purge') },
    { name: 'summarize', description: t('chat.cmd.summarize') },
    { name: 'aiJob',     description: t('chat.cmd.ai-job'), editorOnly: true },
    { name: 'skill',     description: t('chat.cmd.skill') },
    { name: 'aiUsers',   description: t('chat.cmd.ai-users') },
    { name: 'jobs',      description: t('chat.cmd.jobs') },
    { name: 'aiTokenUsage', description: t('chat.cmd.ai-token-usage'), editorOnly: true },
    { name: 'debug',     description: t('chat.cmd.debug'), editorOnly: true },
];

let _stopWatch      = null;
let _lastMtime      = 0;
let _linkedMdMtime  = 0;
let _pcData         = null;
let _pcPath         = null; // path currently loaded in the panel
let _aiUids         = new Set();
let _focusChip      = null;

// ── Focus mode ──────────────────────────────────────────────────────────────

const updateFocus = () => { if (_focusChip) _focusChip.update(getFocusAi(_pcPath)); };

const setFocus = (name) => { setFocusAi(_pcPath, name); updateFocus(); };

// Clicking an AI's avatar or name focuses the chat on it.
const attachFocusClick = (el, msg) => {
    if (!_aiUids.has(msg.uid)) return;
    el.classList.add('chat-avatar-focusable');
    el.title = t('chat.focus.start', { name: msg.name });
    el.addEventListener('click', () => setFocus(msg.name));
};

// ── Helpers ───────────────────────────────────────────────────────────────────

const esc = s => String(s ?? '').replace(/&/g, '&amp;').replace(/</g, '&lt;').replace(/>/g, '&gt;');

const avatarColor = uid => {
    const p = ['#4a90d9','#7c3aed','#059669','#d97706','#dc2626','#0891b2','#9333ea','#b45309'];
    return p[(uid ?? 0) % p.length];
};

const formatTime = ts => {
    const d = new Date(ts), now = new Date();
    if (d.toDateString() === now.toDateString())
        return d.toLocaleTimeString([], { hour: '2-digit', minute: '2-digit' });
    return d.toLocaleDateString([], { month: 'short', day: 'numeric' }) + ' '
         + d.toLocaleTimeString([], { hour: '2-digit', minute: '2-digit' });
};

const renderText = (raw, isAi = false) => {
    if (isAi && typeof marked !== 'undefined') return highlightMentions(marked.parse(String(raw ?? '')));
    return highlightMentions(esc(raw));
};

const isNearBottom = el => el.scrollHeight - el.scrollTop - el.clientHeight < 80;

// ── Row builder ───────────────────────────────────────────────────────────────

const buildRow = (msg, grouped) => {
    if (msg.is_action) {
        const row = document.createElement('div');
        row.className = 'chat-action-row';
        row.dataset.id = msg.id;
        const span = document.createElement('span');
        span.className = 'chat-action-text';
        span.textContent = `* ${msg.name} ${msg.text} *`;
        row.appendChild(span);
        return row;
    }

    if (msg.is_new_topic) {
        const strippedText = msg.text.replace(/^\/newTopic\s*/i, '').trim();
        const divider = document.createElement('div');
        divider.className = 'chat-new-topic-divider';
        divider.dataset.id = msg.id;
        divider.innerHTML = `<span class="chat-new-topic-label">${t('chat.new-topic')}</span>`;
        if (!strippedText) return divider;
        const frag = document.createDocumentFragment();
        frag.appendChild(divider);
        frag.appendChild(buildRow({ ...msg, is_new_topic: false, text: strippedText }, false));
        return frag;
    }

    const currentUid  = window.WIKI_USER_UID ?? -1;
    const currentRole = window.WIKI_ROLE || '';
    const isMe = msg.uid === currentUid;

    const row = document.createElement('div');
    row.className = 'chat-row pc-row' + (isMe ? ' chat-row-mine' : '');
    row.dataset.id = msg.id;

    const avatarEl = document.createElement('div');
    if (!grouped) {
        // Same rule as the team chat: an AI is shown as an android, not an initial.
        const isAi = _aiUids.has(msg.uid);
        // A chosen avatar replaces the glyph or the initial; see modules/core/avatars.js.
        avatarEl.className = 'chat-avatar pc-avatar';
        paintAvatar(avatarEl, msg.uid, { isAi, colour: avatarColor(msg.uid), initial: (msg.name || '?')[0].toUpperCase() });
        attachFocusClick(avatarEl, msg);
    } else {
        avatarEl.className = 'chat-avatar-gap';
    }
    row.appendChild(avatarEl);

    const col = document.createElement('div');
    col.className = 'chat-col';

    if (!grouped) {
        const meta = document.createElement('div');
        meta.className = 'chat-meta';
        meta.innerHTML = `<span class="chat-name">${esc(msg.name)}</span><span class="chat-time">${formatTime(msg.timestamp)}</span>`;
        attachFocusClick(meta.querySelector('.chat-name'), msg);
        col.appendChild(meta);
    }

    const isAiMsg = _aiUids.has(msg.uid);
    const bubble = document.createElement('div');
    bubble.className = 'chat-bubble' + (isMe ? ' chat-bubble-mine' : '') + (isAiMsg ? ' chat-bubble-md' : '')
        + (msg.is_debug ? ' chat-bubble-debug' : ''); // /debug report — see api.php's is_debug filters

    // The wiki's reply when a switched-off AI user is mentioned: worded here, in the
    // reader's language, rather than taken from the stored English text.
    // A queued job cancelled before it started (cancel_agent_job).
    if (msg.notice === 'job_cancelled') {
        bubble.classList.add('chat-bubble-notice');
        bubble.textContent = msg.cancelled_by ? t('chat.job-cancelled-by', { name: msg.cancelled_by }) : t('chat.job-cancelled');
        col.appendChild(bubble);
        row.appendChild(col);
        return row;
    }

    if (msg.notice === 'ai_disabled' || msg.notice === 'ai_limit') {
        bubble.classList.add('chat-bubble-notice');
        // ai_limit: a daily token limit stopped the run before it started (ai_usage.php),
        // or — scope `paused` — an administrator has paused all AI users.
        const limitKey = { user: 'chat.ai-limit-user-reply', paused: 'chat.ai-paused-reply' }[msg.notice_scope] || 'chat.ai-limit-wiki-reply';
        bubble.textContent = msg.notice === 'ai_disabled' ? t('chat.ai-disabled-reply', { name: msg.name })
            : t(limitKey, { name: msg.name });
        col.appendChild(bubble);
        row.appendChild(col);
        return row;
    }

    if (msg.pending && msg.job_id) {
        // A queued job waits for the cron runner — minutes to hours — so the 5-minute
        // timeout below must not apply to it, exactly as in the full chat view. This
        // branch was missing here, so a background AI's placeholder in a Page Chat showed
        // "Working…" and then falsely reported a timeout while its job sat in the queue.
        // Once the runner starts, it reports what it is doing (core/ai_status.js); it
        // reads "Queued…" only while there is genuinely no run yet — and only then can it
        // be cancelled, by whoever asked or an administrator (jobCancelButton).
        const jobLabel = aiStatusStep(msg.ai_status) || t('chat.job-queued');
        bubble.innerHTML = `<span class="chat-pending-indicator chat-pending-queued">`
            + `<span class="chat-spinner"></span>`
            + `<span id="${jobStatusElementId(msg.id)}">${esc(jobLabel)}</span></span>`;
        const cancelJob = jobCancelButton(msg, () => _pcPath, (data, restoreText) => {
            _pcData = data;
            renderMessages(_pcData.messages || [], false);
            restoreToComposer(document.getElementById('pc-input'), restoreText, autoResize);
        });
        if (cancelJob) bubble.appendChild(cancelJob);
        col.appendChild(bubble);
        row.appendChild(col);
        return row;
    }

    if (msg.pending) {
        const age = Date.now() - new Date(msg.timestamp).getTime();
        const TIMEOUT_MS = 300_000;
        if (age >= TIMEOUT_MS) {
            bubble.innerHTML = `<span class="chat-pending-timeout">${t('chat.timeout')}</span>`;
        } else {
            bubble.innerHTML = `<span class="chat-pending-indicator"><span class="chat-spinner"></span>${t('chat.working')}</span>`;
            const cancelBtn = document.createElement('button');
            cancelBtn.className = 'btn btn-sm btn-secondary chat-pending-cancel';
            cancelBtn.textContent = t('btn.cancel');
            cancelBtn.addEventListener('click', async () => {
                cancelBtn.disabled = true;
                closeAiModal();
                await cancelInline({ id: msg.id });
                cancelBtn.disabled = false;
            });
            bubble.appendChild(cancelBtn);
            const capturedPath = _pcPath;
            setTimeout(() => {
                if (_pcPath === capturedPath && _pcData) renderMessages(_pcData.messages || [], false);
            }, TIMEOUT_MS - age + 500);
        }
        col.appendChild(bubble);
        row.appendChild(col);
        return row;
    }

    bubble.innerHTML = renderText(msg.text, isAiMsg);
    // A bubble is not under #viewer-content, so the page renderers' observer never
    // sees it — an AI's answer is full of links and needs the same rule as a page.
    externalizeLinks(bubble);

    if (isMe || currentRole === 'admin') {
        const del = document.createElement('button');
        del.className = 'chat-del-btn';
        del.title = t('chat.delete-title');
        del.innerHTML = '&times;';
        del.addEventListener('click', async () => {
            const ok = await confirmModal(t('chat.delete-confirm'), { confirmLabel: t('btn.delete'), dangerous: true });
            if (!ok) return;
            const res = await api.call('delete_chat_message', { file: _pcPath, id: msg.id }, 'POST');
            if (res.success) {
                _pcData = res.data;
                renderMessages(_pcData.messages || [], false);
            } else {
                showToast(res.message || t('chat.delete-failed'), 'error');
            }
        });
        bubble.appendChild(del);
    }

    col.appendChild(bubble);
    row.appendChild(col);
    return row;
};

// ── Render ────────────────────────────────────────────────────────────────────

const renderMessages = (messages, scrollToBottom = true) => {
    const container = document.getElementById('pc-messages');
    if (!container) return;
    container.innerHTML = '';
    // Before the early return below, so a thread that has emptied also stops the poll.
    syncJobStatus(_pcPath, messages);
    if (!messages.length) {
        container.innerHTML = `<p class="chat-empty">${t('chat.empty')}</p>`;
        return;
    }
    let prev = null;
    messages.forEach(msg => {
        container.appendChild(buildRow(msg, continuesChatRun(prev, msg)));
        prev = msg;
    });
    if (scrollToBottom) container.scrollTop = container.scrollHeight;
};

const appendMessages = (newMsgs, prev) => {
    const container = document.getElementById('pc-messages');
    if (!container) return;
    const placeholder = container.querySelector('.chat-empty');
    if (placeholder) placeholder.remove();
    const shouldScroll = isNearBottom(container);
    newMsgs.forEach(msg => {
        container.appendChild(buildRow(msg, continuesChatRun(prev, msg)));
        prev = msg;
    });
    if (shouldScroll) container.scrollTop = container.scrollHeight;
    checkAiModal(_pcData?.messages || []);
    syncJobStatus(_pcPath, _pcData?.messages || []);
};

// ── Polling ───────────────────────────────────────────────────────────────────

const stopPoll = () => {
    if (_stopWatch) { _stopWatch(); _stopWatch = null; }
};

const startPoll = (path, initialMtime = 0) => {
    _lastMtime = initialMtime;
    stopPoll();
    const linkedMd = path.replace(/\.chat$/, '.md');
    const pollOnce = async () => {
        if (_pcPath !== path) { stopPoll(); return; }
        const msgs  = _pcData?.messages || [];
        const maxId = msgs.length ? msgs[msgs.length - 1].id : 0;
        // See the same guard in modules/chat: a reply resolves its placeholder by
        // mutating it, which a since_id poll cannot see, so an outstanding placeholder
        // must always take the full refetch below.
        const awaitingReply = msgs.some(m => m.pending);
        const res   = await api.call('chat_messages', { file: path, since_id: maxId });
        if (!res.success) return;
        const newMsgs = res.messages || [];
        if (newMsgs.length && !awaitingReply) {
            _lastMtime = res.mtime || _lastMtime;
            const prev = msgs.length ? msgs[msgs.length - 1] : null;
            _pcData = { ..._pcData, messages: [...msgs, ...newMsgs] };
            appendMessages(newMsgs, prev);
        } else if ((res.mtime || 0) > _lastMtime || (newMsgs.length && awaitingReply)) {
            _lastMtime = res.mtime;
            const full = await api.call('get', { file: path });
            if (!full.success) return;
            try {
                const fullData = JSON.parse(full.data);
                _pcData = fullData;
                renderMessages(fullData.messages || [], false);
                checkAiModal(_pcData.messages || []);
            } catch { /* ignore parse errors */ }
        }
        // Check if the linked .md page was updated by the AI and refresh if so
        const mtRes = await api.call('file_mtime', { file: linkedMd });
        if (mtRes.success && mtRes.mtime > _linkedMdMtime) {
            _linkedMdMtime = mtRes.mtime;
            const pageView = await import('../page_view/index.js');
            await pageView.refreshPageContent();
            showToast(t('page-chat.page-updated'), 'info');
        }
    };

    // Two topics, because this poller does two jobs in one pass: the thread, and the page
    // beside it — an AI asked to edit the page writes it while you watch the reply arrive,
    // and that write is a page event, not a chat one.
    _stopWatch = watch(
        [rtTopic.chat(state.currentSpace, path), rtTopic.page(state.currentSpace, linkedMd)],
        pollOnce, { fast: POLL_MS, slow: POLL_SLOW_MS });
};

// ── Input / send ──────────────────────────────────────────────────────────────

/**
 * Cancel an AI request and take it back into the composer (core/chat_cancel.js) — from
 * the modal (by the reference the message was sent with) or the bubble's Cancel (by id).
 */
const cancelInline = async ({ id = null, ref = null, typed = '' } = {}) => {
    const file = _pcPath;
    const r = await cancelAiRequest({ file, id, ref, typed });
    if (_pcPath !== file) return;
    if (r.error !== undefined) { showToast(r.error || t('chat.cancel-failed'), 'error'); return; }
    if (r.tooLate) { showToast(t('chat.cancel-too-late'), 'info'); return; }
    if (r.data) { _pcData = r.data; renderMessages(_pcData.messages || [], false); }
    restoreToComposer(document.getElementById('pc-input'), r.restoreText, autoResize);
};

const autoResize = el => {
    el.style.height = 'auto';
    el.style.height = Math.min(el.scrollHeight, 100) + 'px';
};

const doSendNow = async () => {
    const textarea = document.getElementById('pc-input');
    const sendBtn  = document.getElementById('pc-send-btn');
    if (!textarea || !sendBtn || !_pcPath) return;
    let text = textarea.value.trim();
    if (!text) return;
    const typed = text;     // what goes back in the box if the message never arrives

    // "New Topic" checkbox: reset the AI's context for this message, exactly as
    // typing /newTopic does. Consume (uncheck) it on any real submit; only
    // prepend for normal messages — a slash command would be swallowed by the
    // prefix, and the user isn't starting a topic when running one.
    const newTopicChk = document.getElementById('pc-newtopic-chk');
    const wantNewTopic = newTopicChk?.checked;
    if (newTopicChk) newTopicChk.checked = false;
    if (wantNewTopic && !text.startsWith('/')) text = '/newTopic ' + text;

    if (text.startsWith('/')) {
        const spaceIdx = text.indexOf(' ');
        const cmd = (spaceIdx === -1 ? text : text.slice(0, spaceIdx)).toLowerCase();
        const arg = spaceIdx === -1 ? '' : text.slice(spaceIdx + 1).trim();
        if (cmd === '/topic') {
            if (!arg) { showToast(t('chat.cmd.topic-usage'), 'error'); return; }
            textarea.value = ''; autoResize(textarea);
            const res = await api.call('update_chat_topic', { file: _pcPath, topic: arg }, 'POST');
            if (res.success) { _pcData = res.data; renderMessages(_pcData.messages || [], false); }
            else showToast(res.message || t('chat.cmd.topic-fail'), 'error');
            return;
        }
        if (cmd === '/purge') {
            const noConfirm = /\b-y\b/i.test(arg);
            const keep = parseInt(arg.replace(/-y/gi, '').trim(), 10);
            if (isNaN(keep) || keep < 0) { showToast(t('chat.cmd.purge-usage'), 'error'); return; }
            if (!noConfirm) {
                const confirmMsg = keep === 0 ? t('chat.cmd.purge-confirm-all') : t('chat.cmd.purge-confirm', { keep });
                const ok = await confirmModal(confirmMsg, { confirmLabel: t('chat.cmd.purge-btn'), dangerous: true });
                if (!ok) return;
            }
            textarea.value = ''; autoResize(textarea);
            const res = await api.call('purge_chat_messages', { file: _pcPath, keep }, 'POST');
            if (res.success) { _pcData = res.data; renderMessages(_pcData.messages || [], false); }
            else showToast(res.message || t('chat.cmd.purge-fail'), 'error');
            return;
        }
        if (cmd === '/debug') {
            textarea.value = ''; autoResize(textarea);
            const res = await api.call('toggle_chat_debug', { file: _pcPath }, 'POST');
            if (!res.success) { showToast(res.message || t('chat.cmd.debug-fail'), 'error'); return; }
            _pcData = res.data;
            renderMessages(_pcData.messages || [], false);
            showToast(res.debug
                ? t('chat.cmd.debug-on')
                : (res.removed ? t('chat.cmd.debug-off-cleared', { count: res.removed }) : t('chat.cmd.debug-off')),
                res.debug ? 'success' : 'info');
            return;
        }
        if (cmd === '/skill' && !arg) { showToast(t('chat.cmd.skill-usage'), 'error'); return; }
        if (cmd === '/summarize') {
            textarea.value = '#';
            textarea.dispatchEvent(new Event('input'));
            textarea.selectionStart = textarea.selectionEnd = 1;
            textarea.focus();
            return;
        }
        if (cmd === '/aijob') {
            const { runAiJobCommand } = await import('../core/ai_job_command.js');
            await runAiJobCommand(arg, {
                chatPath: _pcPath, original: text, textarea, sendBtn,
                setText: (v) => { textarea.value = v; autoResize(textarea); },
                render:  (data) => { _pcData = data; renderMessages(_pcData.messages || [], true); },
            });
            return;
        }
        if (cmd === '/jobs') {
            textarea.value = ''; autoResize(textarea);
            const { showJobsOverview } = await import('../core/jobs_overview.js');
            await showJobsOverview();
            textarea.focus();
            return;
        }
        if (cmd === '/aitokenusage') {
            textarea.value = ''; autoResize(textarea);
            const { showAiUsageOverview } = await import('../core/ai_usage_overview.js');
            await showAiUsageOverview();
            textarea.focus();
            return;
        }
        if (cmd === '/aiusers') {
            textarea.value = ''; autoResize(textarea);
            const { showAiUsersOverview } = await import('../core/ai_users_overview.js');
            await showAiUsersOverview();
            textarea.focus();
            return;
        }
        // /me and /newTopic fall through to normal posting. A new topic resets
        // the AI's message context (server-side) but keeps the current AI focus,
        // so you stay in conversation with the same AI user after resetting.
    }

    const users = await getUsers();
    // A commenter starts no AI user (see modules/chat): the server's `ai_ignored` says why.
    const aiUsers = isCommenter() ? [] : users.filter(u => u.is_ai);
    // A switched-off AI still counts as *mentioned* — otherwise the thread's focused AI
    // would be put in front of a message addressed to somebody else — but it is never
    // focused or awaited. The server posts the message and answers with a notice.
    const mentionedAny = firstMentionedAi(text, aiUsers);   // the first one mentioned, as the server decides
    const explicitAi = mentionedAny && !mentionedAny.disabled ? mentionedAny : null;

    // Explicitly mentioning an AI focuses the chat on it; focus mode then
    // auto-routes later plain messages to the same AI without re-mentioning.
    if (explicitAi) setFocus(explicitAi.name);

    // The focus chip is drawn from persisted state; if it names an AI we can no
    // longer resolve (renamed/removed, or the user list failed to load), don't
    // silently post a plain message with no routing — tell the user instead.
    const focusName = isCommenter() ? null : getFocusAi(_pcPath);
    const focus = mentionedAny?.disabled ? { text, mentionedAi: null }
        : applyFocus(text, { chatPath: _pcPath, aiUsers: aiUsers.filter(u => !u.disabled), mentionedAi: explicitAi });
    if (focusName && !mentionedAny && !text.startsWith('/') && !focus.mentionedAi) {
        showToast(t('chat.focus.unavailable', { name: focusName }), 'error');
        return;
    }
    text = focus.text;
    const mentionedAi = focus.mentionedAi;

    let abortCtrl = null;
    // Names this message's AI placeholder before its id is known (core/chat_cancel.js).
    const clientRef = newClientRef();
    // A background AI is queued, not awaited (see modules/chat).
    if (mentionedAi && !mentionedAi.always_background) {
        abortCtrl = new AbortController();
        openAiModal(mentionedAi.name, () => {
            abortCtrl.abort();
            cancelInline({ ref: clientRef, typed });
        });
    }

    sendBtn.disabled = true;
    let res;
    try {
        res = await api.call('post_chat_message', { file: _pcPath, text, client_ref: clientRef }, 'POST', abortCtrl?.signal);
    } finally {
        sendBtn.disabled = false;
    }

    if (!res || res.aborted) { closeAiModal(); return; }

    if (res.success) {
        textarea.value = '';
        autoResize(textarea);
        _pcData = res.data;
        renderMessages(_pcData.messages || [], true);
        if (res.ai_ignored) showToast(t('chat.ai-ignored-commenter', { name: res.ai_ignored }), 'info');
        if (res.queued_job) {
            // Queued rather than answered inline: the runner fills the placeholder in
            // later, so there is nothing to wait on here. Same acknowledgement /aiJob
            // gives, because it is the same destination.
            showToast(res.queued_job.eta_minutes != null
                ? t('chat.cmd.aijob-accepted', { name: res.queued_job.ai_user, minutes: res.queued_job.eta_minutes })
                : t('chat.cmd.aijob-accepted-no-eta', { name: res.queued_job.ai_user }));
        } else if (res.async_ai) {
            const pendingMsg = (_pcData.messages || []).slice().reverse().find(m => m.pending);
            if (pendingMsg) startStatusPoll(_pcPath, pendingMsg.id);
        } else {
            closeAiModal();
        }
    } else {
        closeAiModal();
        showToast(res.message || t('page-chat.send-failed'), 'error');
    }
};

// One send at a time — a second Send or Enter while the first is still on its way posted the
// message twice, each copy starting its own AI run (see sendMessage in modules/chat).
let _pcSending = false;
const doSend = async () => {
    if (_pcSending) return;
    _pcSending = true;
    const btn = document.getElementById('pc-send-btn');
    if (btn) btn.disabled = true;
    try { await doSendNow(); }
    finally {
        _pcSending = false;
        const b = document.getElementById('pc-send-btn');
        if (b) b.disabled = false;
    }
};

const setupInput = () => {
    const textarea   = document.getElementById('pc-input');
    const sendBtn    = document.getElementById('pc-send-btn');
    const mentionPop = document.getElementById('pc-mention-popup');
    const emojiBtn   = document.getElementById('pc-emoji-btn');
    const emojiPicker = document.getElementById('pc-emoji-picker');
    if (!textarea || !sendBtn || !mentionPop) return;

    const inputArea = textarea.closest('.chat-input-area');
    if (inputArea) _focusChip = createFocusChip(inputArea, textarea, { onExit: () => setFocus(null) });

    if (emojiBtn && emojiPicker) {
        EMOJIS.forEach(e => {
            const btn = document.createElement('button');
            btn.className = 'chat-emoji-item';
            btn.textContent = e;
            btn.addEventListener('click', () => {
                const p = textarea.selectionStart;
                textarea.value = textarea.value.slice(0, p) + e + textarea.value.slice(p);
                textarea.selectionStart = textarea.selectionEnd = p + e.length;
                textarea.focus();
                emojiPicker.classList.add('hidden');
                autoResize(textarea);
            });
            emojiPicker.appendChild(btn);
        });
        emojiBtn.addEventListener('click', ev => { ev.stopPropagation(); emojiPicker.classList.toggle('hidden'); });
        document.addEventListener('click', ev => {
            if (!emojiPicker.contains(ev.target) && ev.target !== emojiBtn) emojiPicker.classList.add('hidden');
        });
    }

    let triggerStart = -1, triggerChar = '', selectedIdx = -1;
    const getItems = () => Array.from(mentionPop.querySelectorAll('.chat-mention-item'));
    const closePop = () => {
        mentionPop.classList.add('hidden');
        mentionPop.classList.remove('chat-mention-popup-cmd');
        triggerStart = -1; triggerChar = ''; selectedIdx = -1;
    };
    const setSelected = idx => {
        getItems().forEach((el, i) => el.classList.toggle('chat-mention-item-active', i === idx));
        selectedIdx = idx;
    };

    /**
     * One match left, and something typed to narrow it to that one: take it and close.
     *
     * The empty-query guard is what makes this usable — with a single AI user, "#" on its
     * own already has exactly one match, and without it the trigger character would
     * complete itself before you had typed anything. Names and commands have to match
     * exactly to do anything at all, so once only one candidate survives there is nothing
     * else the keystroke could have meant.
     *
     * `$typed` is the other half of that, and without it the completion could not be
     * undone. Backspacing over an inserted "@Alice " leaves "@Alice", which still has
     * exactly one match — so the next input event completed it straight back to
     * "@Alice ", and the name could not be deleted at all: every keystroke that shortened
     * it put it back. Completing is something a *keystroke* means, never something a
     * deletion means, so this only fires while text is being entered. The popup still
     * opens on the way back, which is the help that is wanted there.
     */
    const autoPick = (query, typed) => {
        const items = getItems();
        if (!typed || query === '' || items.length !== 1) return false;
        // The pools are fetched asynchronously; if a later keystroke has already changed
        // the query, this list is stale and inserting from it would clobber live input.
        const now = textarea.value.slice(triggerStart + triggerChar.length, textarea.selectionStart).toLowerCase();
        if (now !== query) return false;
        items[0].dispatchEvent(new MouseEvent('mousedown', { bubbles: true }));
        return true;
    };

    textarea.addEventListener('input', async (e) => {
        // An insertion, rather than a deletion, an undo or a reformat. Absent on a
        // programmatic or legacy event, which keeps the old behaviour rather than
        // silently switching completion off.
        const typed = !e.inputType || e.inputType.startsWith('insert');
        autoResize(textarea);
        const val = textarea.value, pos = textarea.selectionStart;

        // "/skill <name>": after the command, the space's skills are the completions.
        const sk = await skillTypeahead(val, pos, mentionPop, (name) => {
            const curPos = textarea.selectionStart;
            const insert = name + ' ';
            textarea.value = textarea.value.slice(0, triggerStart) + insert + textarea.value.slice(curPos);
            textarea.selectionStart = textarea.selectionEnd = triggerStart + insert.length;
            closePop();
        });
        if (sk) {
            if (!sk.count) { closePop(); return; }
            triggerStart = sk.start; triggerChar = ''; selectedIdx = -1;
            if (autoPick(sk.query, typed)) return;
            setSelected(0);
            mentionPop.classList.remove('hidden');
            return;
        }

        // "src:<slug>" is a word-prefix trigger (unlike the single-char # / triggers
        // below) — explicitly forces an AI reply to use only that MCP server's tools.
        let wordStart = pos - 1;
        while (wordStart >= 0 && val[wordStart] !== ' ' && val[wordStart] !== '\n') wordStart--;
        wordStart++;
        const word = val.slice(wordStart, pos);
        if (/^src:/i.test(word)) {
            triggerStart = wordStart; triggerChar = 'src:';
            const query = word.slice(4).toLowerCase();
            selectedIdx = -1;
            mentionPop.innerHTML = '';
            mentionPop.classList.add('chat-mention-popup-cmd');
            const servers = (await getMcpServers())
                .filter(s => s.slug.startsWith(query) || s.name.toLowerCase().startsWith(query))
                .slice(0, 6);
            if (!servers.length) { closePop(); return; }
            servers.forEach(s => {
                const item = document.createElement('div');
                item.className = 'chat-mention-item';
                const nameEl = document.createElement('span');
                nameEl.className = 'chat-cmd-name';
                nameEl.textContent = 'src:' + s.slug;
                const descEl = document.createElement('span');
                descEl.className = 'chat-cmd-desc';
                descEl.textContent = s.name;
                item.append(nameEl, descEl);
                item.addEventListener('mousedown', e => {
                    e.preventDefault();
                    const curPos = textarea.selectionStart;
                    const insert = 'src:' + s.slug + ' ';
                    textarea.value = textarea.value.slice(0, triggerStart) + insert + textarea.value.slice(curPos);
                    textarea.selectionStart = textarea.selectionEnd = triggerStart + insert.length;
                    closePop();
                });
                mentionPop.appendChild(item);
            });
            if (autoPick(query, typed)) return;
            setSelected(0);
            mentionPop.classList.remove('hidden');
            return;
        }

        let start = pos - 1;
        while (start >= 0 && !'#@/'.includes(val[start]) && val[start] !== ' ' && val[start] !== '\n') start--;
        if (start < 0 || !'#@/'.includes(val[start])) { closePop(); return; }
        if (val[start] === '/' && start !== 0) { closePop(); return; }
        triggerStart = start; triggerChar = val[start];
        const query = val.slice(start + 1, pos).toLowerCase();
        selectedIdx = -1;
        mentionPop.innerHTML = '';

        if (triggerChar === '#' || triggerChar === '@') {
            mentionPop.classList.remove('chat-mention-popup-cmd');
            // # reaches an AI, @ reaches a person — see modules/core/users.js.
            const pool = await (triggerChar === '#' ? getAiMentionables() : getPeopleMentionables());
            const matches = pool.filter(u => u.name.toLowerCase().startsWith(query)).slice(0, 6);
            if (!matches.length) { closePop(); return; }
            matches.forEach(u => {
                const item = document.createElement('div');
                item.className = 'chat-mention-item';
                item.textContent = triggerChar + u.name;
                item.addEventListener('mousedown', e => {
                    e.preventDefault();
                    const curPos = textarea.selectionStart;
                    const insert = triggerChar + u.name + ' ';
                    textarea.value = textarea.value.slice(0, triggerStart) + insert + textarea.value.slice(curPos);
                    textarea.selectionStart = textarea.selectionEnd = triggerStart + insert.length;
                    closePop();
                });
                mentionPop.appendChild(item);
            });
        } else {
            mentionPop.classList.add('chat-mention-popup-cmd');
            // editorOnly commands hit edit-guarded API actions, and a commenter starts no
            // AI user, so keep those out of an autocomplete where they could only ever fail.
            const matches = CHAT_COMMANDS.filter(c => c.name.toLowerCase().startsWith(query)
                && chatCommandAllowed(c));
            if (!matches.length) { closePop(); return; }
            matches.forEach(c => {
                const item = document.createElement('div');
                item.className = 'chat-mention-item';
                const nameEl = document.createElement('span');
                nameEl.className = 'chat-cmd-name';
                nameEl.textContent = '/' + c.name;
                const descEl = document.createElement('span');
                descEl.className = 'chat-cmd-desc';
                descEl.textContent = c.description;
                item.append(nameEl, descEl);
                item.addEventListener('mousedown', e => {
                    e.preventDefault();
                    const curPos = textarea.selectionStart;
                    const insert = '/' + c.name + ' ';
                    textarea.value = textarea.value.slice(0, triggerStart) + insert + textarea.value.slice(curPos);
                    textarea.selectionStart = textarea.selectionEnd = triggerStart + insert.length;
                    closePop();
                });
                mentionPop.appendChild(item);
            });
        }
        if (autoPick(query, typed)) return;
        setSelected(0);
        mentionPop.classList.remove('hidden');
    });

    textarea.addEventListener('blur', () => setTimeout(closePop, 150));
    textarea.addEventListener('keydown', e => {
        if (e.altKey && (e.code === 'KeyC' || e.key === 'c' || e.key === 'C')) { // toggle "New Topic"
            e.preventDefault();
            const chk = document.getElementById('pc-newtopic-chk');
            if (chk) chk.checked = !chk.checked;
            return;
        }
        if (!mentionPop.classList.contains('hidden')) {
            const items = getItems();
            if (e.key === 'ArrowDown') { e.preventDefault(); setSelected(Math.min(selectedIdx + 1, items.length - 1)); return; }
            if (e.key === 'ArrowUp')   { e.preventDefault(); setSelected(Math.max(selectedIdx - 1, 0)); return; }
            if (e.key === 'Tab' || e.key === 'Enter') {
                e.preventDefault();
                const active = selectedIdx >= 0 ? items[selectedIdx] : items[0];
                if (active) active.dispatchEvent(new MouseEvent('mousedown', { bubbles: true }));
                return;
            }
            if (e.key === 'Escape') { closePop(); return; }
        }
        if (e.key === 'Enter' && !e.shiftKey) { e.preventDefault(); doSend(); }
        else if (e.key === 'Escape' && !textarea.value && getFocusAi(_pcPath)) { e.preventDefault(); setFocus(null); }
    });

    sendBtn.addEventListener('click', doSend);
};

// ── Panel open/close ──────────────────────────────────────────────────────────

/**
 * Follow a page that has just been renamed.
 *
 * The server moves a page's thread with the page (page_chat.php), and a rename does not
 * reload the page — so without this the open panel keeps polling a path that no longer
 * exists, and the next message posted would recreate a thread under the *old* name. The
 * poller is restarted rather than patched: its realtime subscription is keyed on the
 * path, and `pollOnce` bails the moment `_pcPath` changes under it.
 *
 * The AI focus follows too. It is remembered per chat path, so leaving it behind would
 * quietly drop the reader back into "nobody is focused" on a thread they had set up.
 */
export const retargetPanel = (oldPagePath, newPagePath) => {
    const oldChat = String(oldPagePath || '').replace(/\.md$/i, '.chat');
    const newChat = String(newPagePath || '').replace(/\.md$/i, '.chat');
    if (!oldChat.endsWith('.chat') || oldChat === newChat) return;
    renameFocusKey(oldChat, newChat);
    if (_pcPath !== oldChat) return;   // that page's chat is not the one on screen
    stopPoll();
    _pcPath = newChat;
    state.pageChatPath = newChat;
    updateFocus();
    startPoll(newChat, _lastMtime);
};

/**
 * Delete the open page chat, from the panel's own header. The page stays. Through the
 * ordinary `delete` action, so the thread leaves the index, the search index and git as
 * any page does — and the tree refresh after it un-fills the page's chat button
 * (file_tree's syncPageChatButton). Readers and frozen Spaces never see the button
 * (the read-only list in styles.css); the server refuses them anyway.
 */
const _deletePageChat = async () => {
    const chatPath = _pcPath;
    if (!chatPath) return;
    if (!await confirmModal(t('page-chat.delete-confirm'), { confirmLabel: t('btn.delete'), dangerous: true })) return;
    // Stop polling first: the next poll would otherwise ask for a thread that is gone.
    closePanel();
    const res = await api.call('delete', { path: chatPath }, 'POST');
    if (!res.success) { showToast(res.message || t('page-chat.delete-failed'), 'error'); return; }
    await refreshFileTree();
    showToast(t('page-chat.deleted'), 'success');
};

export const closePanel = () => {
    stopPoll();
    closeAiModal();
    stopJobStatus();
    _pcPath = null;
    updateFocus();
    _linkedMdMtime = 0;
    state.pageChatPath = null;
    const panel = document.getElementById('page-chat-panel');
    if (panel) panel.classList.remove('open');
    _updateChatBtnState(false);
    document.getElementById('pc-page-input-area')?.classList.add('hidden');
    // Restore meta row when closing on an md page that isn't in edit mode
    if (state.currentPagePath?.endsWith('.md') && !state.isEditing) {
        document.getElementById('page-meta-row')?.classList.remove('hidden');
    }
};

const _updateChatBtnState = (isOpen) => {
    const btn = document.getElementById('page-chat-btn');
    if (btn) btn.classList.toggle('toc-btn-active', isOpen);
};

const _expandSidebarIfCollapsed = () => {
    const container = document.querySelector('.app-container');
    if (!container?.classList.contains('sidebar-collapsed')) return 0;
    const btn = document.getElementById('sidebar-toggle-btn');
    container.classList.remove('sidebar-collapsed');
    if (btn) {
        btn.innerHTML = '&#x2039;';
        btn.title = t('nav.collapse');
    }
    localStorage.setItem('sidebarCollapsed', 'false');
    return 220; // ms — sidebar CSS transition is 0.2s
};

const _matchSidebarWidth = () => {
    const sidebar = document.querySelector('.sidebar');
    const panel   = document.getElementById('page-chat-panel');
    if (sidebar && panel) panel.style.width = sidebar.offsetWidth + 'px';
};

/**
 * On a phone there is no room beside the page: the panel would cover it at the width of
 * the menu drawer, and its composer lives in the meta row mobile hides. So on mobile a
 * page chat is only ever the thread opened as a page in the main area, and
 * `#chat-dock-btn` on it switches back to the page. Every way into the panel comes through
 * loadAndOpen(), so this is decided once, here.
 */
const _mobile = () => !!state.isMobile;

const _openThreadAsPage = async (chatPath) => {
    const entry = treeEntry(chatPath);
    const { loadPage } = await import('../page_view/index.js');
    await loadPage(chatPath, entry?.id, entry?.tags || []);
    revealAndSelectFile(chatPath);
};

// The composer a "Quote in chat" / "Ask AI" lands in: the panel's, or on mobile the
// thread page's own.
const _composer = () => document.getElementById(_mobile() ? 'chat-input' : 'pc-input');

const loadAndOpen = async (chatPath) => {
    if (_mobile()) { await _openThreadAsPage(chatPath); return; }
    const delay = _expandSidebarIfCollapsed();
    if (delay) await new Promise(r => setTimeout(r, delay));
    _matchSidebarWidth();

    _pcPath = chatPath;
    state.pageChatPath = chatPath;

    // Snapshot the linked .md mtime so we only react to changes made after the panel opens
    const linkedMd = chatPath.replace(/\.chat$/, '.md');
    const mtRes = await api.call('file_mtime', { file: linkedMd });
    _linkedMdMtime = mtRes.mtime || 0;

    // Cache AI user UIDs so renderText can render their messages as Markdown
    const users = await getUsers();
    _aiUids = new Set(users.filter(u => u.is_ai).map(u => u.uid));
    updateFocus();

    // Swap meta row (attachments/tags) for the page chat input
    document.getElementById('page-meta-row')?.classList.add('hidden');
    document.getElementById('pc-page-input-area')?.classList.remove('hidden');

    const panel = document.getElementById('page-chat-panel');
    if (panel) {
        panel.classList.add('open');
        const titleEl = document.getElementById('pc-panel-title');
        if (titleEl) titleEl.textContent = chatPath.split('/').pop().replace(/\.chat$/, '');
    }
    _updateChatBtnState(true);

    const container = document.getElementById('pc-messages');
    if (container) container.innerHTML = `<p class="chat-empty" style="opacity:.5">Loading…</p>`;

    const res = await api.call('chat_messages', { file: chatPath });
    if (!res.success) { showToast(res.message || t('page-chat.load-failed'), 'error'); return; }

    _pcData = { messages: res.messages || [], topic: res.topic || '' };
    renderMessages(_pcData.messages, true);
    startPoll(chatPath, res.mtime || 0);
    document.getElementById('pc-input')?.focus();
};

const createAndOpen = async (chatPath) => {
    const res = await api.call('create_chat', { path: chatPath, topic: '', git_commit: '0' }, 'POST');
    if (!res.success) { showToast(res.message || t('page-chat.create-failed'), 'error'); _pendingComposer = null; return; }
    // The thread is an indexed page like any other and belongs in the tree at once. Every
    // other creator in the wiki refreshes (modules/new_items does it four times); this one
    // did not, so a new thread was invisible until the tree's own poll came round — 15 s
    // idle, and up to 5 minutes while the realtime hub is live.
    //
    // Not cosmetic, either: `treeEntry()` reads the *rendered* tree for a page's id, so
    // until the refresh happened `#pc-expand-btn` opened the thread as a page with no id
    // at all. No revealAndSelectFile, though — the panel sits beside the page you are
    // reading, and that page is still what the sidebar should be pointing at.
    await refreshFileTree();
    await loadAndOpen(chatPath);
    if (_pendingComposer) { const cb = _pendingComposer; _pendingComposer = null; cb(); }
};

// ── Confirm lightbox ──────────────────────────────────────────────────────────

const showCreateConfirm = (chatPath) => {
    const lb = document.getElementById('page-chat-confirm-lightbox');
    if (!lb) return;

    // The message names the file inside a sentence, so the whole sentence is one
    // translatable string with the name substituted as bold markup.
    const msgEl = document.getElementById('pcl-message');
    if (msgEl) msgEl.innerHTML = t('page-chat.create-msg',
        { name: `<strong id="pcl-chat-name">${esc(chatPath.split('/').pop())}</strong>` });

    const confirmBtn = document.getElementById('pcl-confirm-btn');
    const cancelBtn  = document.getElementById('pcl-cancel-btn');
    const closeBtn   = document.getElementById('pcl-close-btn');

    // Replace buttons to remove stale listeners
    const fresh = (el) => { const c = el.cloneNode(true); el.parentNode.replaceChild(c, el); return c; };
    const fc = fresh(confirmBtn), fl = fresh(cancelBtn), fx = fresh(closeBtn);

    const close = () => lb.classList.add('hidden');
    const cancel = () => { _pendingComposer = null; close(); };
    fc.addEventListener('click', async () => { close(); await createAndOpen(chatPath); });
    fl.addEventListener('click', cancel);
    fx.addEventListener('click', cancel);
    lb.onclick = e => { if (e.target === lb) cancel(); };

    lb.classList.remove('hidden');
};

// ── Public API ────────────────────────────────────────────────────────────────

export const openPageChat = async (pagePath) => {
    // Toggle: if the panel is already showing this page's chat, close it
    const chatPath = pagePath.replace(/\.md$/i, '.chat');
    if (_pcPath === chatPath) { closePanel(); return; }

    const res = await api.call('exists', { file: chatPath });
    if (res.exists) {
        await loadAndOpen(chatPath);
    } else {
        showCreateConfirm(chatPath);
    }
};

// ── Selection-toolbar helpers (Quote in Chat / Ask AI about this) ──────────────

// A callback to run against the composer once a just-created chat has opened.
let _pendingComposer = null;

const _asQuote = (text) => '> ' + text.trim().replace(/\r?\n/g, '\n> ');

// Insert text at the end of the composer (blank line before existing content) and focus.
const _insertComposer = (text) => {
    const ta = _composer();
    if (!ta) return;
    ta.value = ta.value.trim() ? ta.value.replace(/\s+$/, '') + '\n\n' + text : text;
    ta.selectionStart = ta.selectionEnd = ta.value.length;
    autoResize(ta);
    ta.focus();
};

// Ensure the current page's chat is open, then run cb() with the composer ready.
// Reuses the standard "create if none exists" confirm flow.
const _ensureChatThen = async (cb) => {
    const path = state.currentPagePath;
    if (!path || !/\.md$/i.test(path)) { showToast(t('select.only-md'), 'error'); return; }
    const chatPath = path.replace(/\.md$/i, '.chat');
    if (_pcPath === chatPath) { cb(); return; }
    const res = await api.call('exists', { file: chatPath });
    if (res.exists) { await loadAndOpen(chatPath); cb(); }
    else { _pendingComposer = cb; showCreateConfirm(chatPath); }
};

// Insert the selected text as a Markdown blockquote into the page chat composer.
export const quoteSelectionInChat = (text) => {
    if (!text || !text.trim()) return;
    _ensureChatThen(() => _insertComposer(_asQuote(text) + '\n\n'));
};

// Prefill the composer with the quoted selection + an @mention of an AI user, cursor
// placed for the user to type their question (they send when ready).
export const askAiAboutSelection = async (text) => {
    if (!text || !text.trim()) return;
    const users = await getUsers();
    const ais = users.filter(u => u.is_ai && !u.disabled);
    if (!ais.length) { showToast(t('select.no-ai'), 'error'); return; }
    const chatPath = (state.currentPagePath || '').replace(/\.md$/i, '.chat');
    const focused = getFocusAi(chatPath);
    const name = (focused && ais.some(a => a.name === focused)) ? focused : ais[0].name;
    _ensureChatThen(() => {
        const ta = _composer();
        if (!ta) return;
        ta.value = _asQuote(text) + '\n\n#' + name + ' ';
        ta.selectionStart = ta.selectionEnd = ta.value.length;
        autoResize(ta);
        ta.focus();
    });
};

// ── Init ──────────────────────────────────────────────────────────────────────

/**
 * The same thread, the other way round.
 *
 * A page chat has two presentations — a panel beside its page, and the thread opened as
 * an ordinary page in the main area — and until now each was reachable only from where
 * it started: the button on a Markdown page, or clicking the `.chat` in the tree. These
 * two handlers are the swap, one in each direction.
 *
 * `loadPage()` needs the id and tags, which is why both go through `treeEntry()`: the
 * tree's own click handler reads them off the same nodes, so this is the established way
 * to navigate to a path the user did not click.
 *
 * The imports are dynamic because page_view imports *this* module dynamically for the
 * same reason — the two know about each other, and only a dynamic edge in both
 * directions keeps that from being a cycle.
 */
const _openAsPage = async () => {
    const path = _pcPath;
    if (!path) return;
    const entry = treeEntry(path);
    const { loadPage } = await import('../page_view/index.js');
    closePanel();                                  // loadPage would anyway; this is explicit
    await loadPage(path, entry?.id, entry?.tags || []);
    revealAndSelectFile(path);
};

const _showBesidePage = async () => {
    const chatPath = state.currentPagePath;
    if (!/\.chat$/i.test(chatPath || '')) return;
    const mdPath = chatPath.replace(/\.chat$/i, '.md');
    const entry  = treeEntry(mdPath);
    // The button is hidden when there is no page to show it beside, so this is only
    // reachable if the tree changed under us — navigating to a page that is not there
    // would be worse than doing nothing.
    if (!entry) return;
    const { loadPage } = await import('../page_view/index.js');
    await loadPage(mdPath, entry.id, entry.tags);
    revealAndSelectFile(mdPath);
    // On mobile the button is "back to the page": the page alone, since there is no
    // panel to show the thread in beside it.
    if (_mobile()) return;
    // loadPage closed the panel, so this opens rather than toggling shut.
    await openPageChat(mdPath);
};

// The panel header's Purge button: a small menu of the same choices as the ⋯ menu's.
const wirePurgeButton = () => {
    const btn  = document.getElementById('pc-purge-btn');
    const menu = document.getElementById('pc-purge-menu');
    if (!btn || !menu) return;
    const close = () => { menu.classList.add('hidden'); btn.setAttribute('aria-expanded', 'false'); };
    btn.addEventListener('click', (e) => {
        e.stopPropagation();
        if (!menu.classList.contains('hidden')) { close(); return; }
        menu.replaceChildren(...purgeChoiceButtons('file-actions-menu-item'));
        menu.classList.remove('hidden');
        btn.setAttribute('aria-expanded', 'true');
    });
    menu.addEventListener('click', async (e) => {
        e.stopPropagation();
        const choice = e.target.closest('[data-keep]');
        if (!choice) return;
        close();
        const path = _pcPath;
        if (!path) return;
        const data = await purgeChat(path, Number(choice.dataset.keep));
        if (data && _pcPath === path) { _pcData = data; renderMessages(_pcData.messages || [], false); }
    });
    document.addEventListener('click', close);
};

export const init = () => {
    wirePurgeButton();
    // Same as modules/chat: a changed user list repaints the avatars already drawn.
    window.addEventListener('wiki:users', (e) => {
        _aiUids = new Set((e.detail || []).filter(u => u.is_ai).map(u => u.uid));
        repaintAvatars(document.getElementById('pc-messages'), uid => _aiUids.has(uid), avatarColor);
    });
    document.getElementById('pc-close-btn')?.addEventListener('click', closePanel);
    document.getElementById('pc-expand-btn')?.addEventListener('click', _openAsPage);
    document.getElementById('pc-delete-btn')?.addEventListener('click', _deletePageChat);
    document.getElementById('chat-dock-btn')?.addEventListener('click', _showBesidePage);

    document.getElementById('page-chat-btn')?.addEventListener('click', () => {
        if (state.currentPagePath?.endsWith('.md')) {
            openPageChat(state.currentPagePath);
        }
    });

    setupInput();
};
