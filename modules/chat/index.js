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
import { getFocusAi, setFocusAi, applyFocus, createFocusChip, firstMentionedAi } from '../core/chat_focus.js';
import { openSaveMessageDialog } from '../chat_save/index.js';
import { purgeChoiceButtons, purgeChat } from '../core/chat_purge.js';

const REACTIONS  = ['👍','👎','❤️','😂','😮','🎉','🔥'];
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
// Readers can't queue jobs and commenters can't start AI users (the API refuses them too —
// this only keeps commands out of an autocomplete where they would never work).
const availableCommands = () => CHAT_COMMANDS.filter(chatCommandAllowed);
const POLL_MS = 5000;
// While the push channel is live the timer stays, slowed to a safety net: an SSE stream can
// die silently through a proxy, and a poller that stopped entirely would never notice.
const POLL_SLOW_MS = 120000;

let stopWatch     = null;
let _chatPath     = null;
let _hasMore      = false;
let _minVisibleId = null;
let _lastMtime    = 0;
let _loadingMore  = false;
let _aiUids       = new Set();
let _focusChip    = null;

// ── Focus mode ──────────────────────────────────────────────────────────────

const updateFocus = () => { if (_focusChip) _focusChip.update(getFocusAi(_chatPath)); };

const setFocus = (name) => { setFocusAi(_chatPath, name); updateFocus(); };

// Clicking an AI's avatar or name focuses the chat on it.
const attachFocusClick = (el, msg) => {
    if (!_aiUids.has(msg.uid)) return;
    el.classList.add('chat-avatar-focusable');
    el.title = t('chat.focus.start', { name: msg.name });
    el.addEventListener('click', () => setFocus(msg.name));
};

// ── Helpers ───────────────────────────────────────────────────────────────────

const escHtml = (s) => String(s ?? '').replace(/&/g,'&amp;').replace(/</g,'&lt;').replace(/>/g,'&gt;');

const formatTime = (ts) => {
    const d = new Date(ts);
    const now = new Date();
    const isToday = d.toDateString() === now.toDateString();
    if (isToday) return d.toLocaleTimeString([], { hour: '2-digit', minute: '2-digit' });
    return d.toLocaleDateString([], { month: 'short', day: 'numeric' })
        + ' ' + d.toLocaleTimeString([], { hour: '2-digit', minute: '2-digit' });
};

const avatarColor = (uid) => {
    const palette = ['#4a90d9','#7c3aed','#059669','#d97706','#dc2626','#0891b2','#9333ea','#b45309'];
    return palette[(uid ?? 0) % palette.length];
};

const renderText = (raw, isAi = false) => {
    if (isAi && typeof marked !== 'undefined') return highlightMentions(marked.parse(String(raw ?? '')));
    return highlightMentions(escHtml(raw));
};

const isNearBottom = (el) => el.scrollHeight - el.scrollTop - el.clientHeight < 80;


// ── Reaction picker (shared singleton) ───────────────────────────────────────

let _reactionPicker = null;

const getReactionPicker = () => {
    if (_reactionPicker) return _reactionPicker;
    const picker = document.createElement('div');
    picker.className = 'chat-reaction-picker hidden';
    REACTIONS.forEach(e => {
        const btn = document.createElement('button');
        btn.className = 'chat-reaction-pick-btn';
        btn.textContent = e;
        btn.title = e;
        picker.appendChild(btn);
    });
    document.body.appendChild(picker);
    document.addEventListener('click', () => picker.classList.add('hidden'));
    _reactionPicker = picker;
    return picker;
};

const showReactionPicker = (msgId, anchorEl) => {
    const picker = getReactionPicker();
    const rect   = anchorEl.getBoundingClientRect();
    picker.style.top  = (rect.bottom + 4) + 'px';
    picker.style.left = Math.min(rect.left, window.innerWidth - 260) + 'px';
    picker.classList.remove('hidden');
    picker.querySelectorAll('.chat-reaction-pick-btn').forEach((btn, i) => {
        btn.onclick = (e) => {
            e.stopPropagation();
            picker.classList.add('hidden');
            toggleReaction(msgId, REACTIONS[i]);
        };
    });
};

const toggleReaction = async (msgId, emoji) => {
    const res = await api.call('toggle_reaction', { file: _chatPath, id: msgId, emoji }, 'POST');
    if (res.success) {
        const msgEl    = document.getElementById('chat-messages');
        const atBottom = msgEl ? isNearBottom(msgEl) : true;
        const savedTop = msgEl ? msgEl.scrollTop : 0;
        renderChatView(_applyFullDataToWindow(res.data), _hasMore, false);
        if (msgEl) msgEl.scrollTop = atBottom ? msgEl.scrollHeight : savedTop;
    } else showToast(res.message || t('chat.react-failed'), 'error');
};

const buildReactionBar = (msg) => {
    const raw = msg.reactions;
    const reactions = (raw && !Array.isArray(raw)) ? raw : {};
    const currentUid = window.WIKI_USER_UID ?? -1;
    const bar = document.createElement('div');
    bar.className = 'chat-reaction-bar';
    for (const [emoji, uids] of Object.entries(reactions)) {
        if (!Array.isArray(uids) || !uids.length) continue;
        const isMine = uids.includes(currentUid);
        const pill = document.createElement('button');
        pill.className = 'chat-reaction-pill' + (isMine ? ' chat-reaction-pill-mine' : '');
        pill.textContent = `${emoji} ${uids.length}`;
        pill.title = `${uids.length} reaction${uids.length !== 1 ? 's' : ''}`;
        pill.addEventListener('click', () => toggleReaction(msg.id, emoji));
        bar.appendChild(pill);
    }
    return bar;
};

// The hover-only action buttons (reply, copy, save, append, add-reaction; pin is added
// by the caller). Returned in their own container so it can be floated as an
// overlay — revealing it on hover then never changes the message layout (no jump,
// no permanently reserved space). See .chat-actions in styles.css.
const buildMsgActions = (msg) => {
    const actions = document.createElement('div');
    actions.className = 'chat-actions';

    const replyBtn = document.createElement('button');
    replyBtn.className = 'chat-reply-btn';
    replyBtn.title = t('chat.reply-title', { name: msg.name || t('chat.this-message') });
    replyBtn.innerHTML = '<svg xmlns="http://www.w3.org/2000/svg" width="13" height="13" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2.5" stroke-linecap="round" stroke-linejoin="round"><polyline points="9 17 4 12 9 7"/><path d="M20 18v-2a4 4 0 0 0-4-4H4"/></svg>';
    replyBtn.addEventListener('click', () => {
        const textarea = document.getElementById('chat-input');
        if (!textarea) return;
        // The sigil has to be the one that actually reaches this author.
        const mention = (aiUsers.some(u => u.name === msg.name) ? '#' : '@') + (msg.name || '') + ' ';
        textarea.value = textarea.value ? textarea.value.trimEnd() + ' ' + mention : mention;
        textarea.selectionStart = textarea.selectionEnd = textarea.value.length;
        textarea.focus();
        autoResize(textarea);
    });
    actions.appendChild(replyBtn);

    const copyBtn = document.createElement('button');
    copyBtn.className = 'chat-copy-btn';
    copyBtn.title = t('chat.copy-title');
    copyBtn.innerHTML = '<svg xmlns="http://www.w3.org/2000/svg" width="13" height="13" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2.5" stroke-linecap="round" stroke-linejoin="round"><rect x="9" y="9" width="13" height="13" rx="2"/><path d="M5 15H4a2 2 0 0 1-2-2V4a2 2 0 0 1 2-2h9a2 2 0 0 1 2 2v1"/></svg>';
    copyBtn.addEventListener('click', async () => {
        try {
            await navigator.clipboard.writeText(msg.text || '');
            showToast(t('select.copied'), 'success');
        } catch {
            showToast(t('select.copy-failed'), 'error');
        }
    });
    actions.appendChild(copyBtn);

    const saveBtn = document.createElement('button');
    saveBtn.className = 'chat-save-btn';
    saveBtn.title = t('chat.save.action-save');
    saveBtn.innerHTML = '<svg xmlns="http://www.w3.org/2000/svg" width="13" height="13" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2.5" stroke-linecap="round" stroke-linejoin="round"><path d="M14 2H6a2 2 0 0 0-2 2v16a2 2 0 0 0 2 2h12a2 2 0 0 0 2-2V8z"/><polyline points="14 2 14 8 20 8"/><line x1="12" y1="18" x2="12" y2="12"/><line x1="9" y1="15" x2="15" y2="15"/></svg>';
    saveBtn.addEventListener('click', () => openSaveMessageDialog(msg.text, 'create'));
    actions.appendChild(saveBtn);

    const appendBtn = document.createElement('button');
    appendBtn.className = 'chat-save-btn';
    appendBtn.title = t('chat.save.action-append');
    appendBtn.innerHTML = '<svg xmlns="http://www.w3.org/2000/svg" width="13" height="13" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2.5" stroke-linecap="round" stroke-linejoin="round"><path d="M14 2H6a2 2 0 0 0-2 2v16a2 2 0 0 0 2 2h12a2 2 0 0 0 2-2V8z"/><polyline points="14 2 14 8 20 8"/><line x1="12" y1="18" x2="12" y2="12"/><polyline points="9.5 15.5 12 18 14.5 15.5"/></svg>';
    appendBtn.addEventListener('click', () => openSaveMessageDialog(msg.text, 'append'));
    actions.appendChild(appendBtn);

    const addBtn = document.createElement('button');
    addBtn.className = 'chat-reaction-add-btn';
    addBtn.textContent = '😊';
    addBtn.title = t('chat.reaction-title');
    addBtn.addEventListener('click', (e) => { e.stopPropagation(); showReactionPicker(msg.id, addBtn); });
    actions.appendChild(addBtn);
    return actions;
};

// ── Sticky area ───────────────────────────────────────────────────────────────

const buildStickyArea = (messages) => {
    const area = document.getElementById('chat-sticky-area');
    if (!area) return;
    const sticky = messages.filter(m => m.sticky);
    if (!sticky.length) { area.classList.add('hidden'); area.innerHTML = ''; return; }
    const currentUid  = window.WIKI_USER_UID ?? -1;
    const currentRole = window.WIKI_ROLE || '';
    area.classList.remove('hidden');
    area.innerHTML = '';
    sticky.forEach(msg => {
        const row = document.createElement('div');
        row.className = 'chat-sticky-row';
        const text = msg.text.length > 100 ? msg.text.slice(0, 100) + '…' : msg.text;
        row.innerHTML = `<span class="chat-sticky-icon">📌</span><span class="chat-sticky-author">${escHtml(msg.name)}</span><span class="chat-sticky-text">${escHtml(text)}</span>`;
        if (msg.uid === currentUid || currentRole === 'admin') {
            const close = document.createElement('button');
            close.className = 'chat-sticky-close';
            close.title = t('chat.unpin-title');
            close.innerHTML = '&times;';
            close.addEventListener('click', async () => {
                const res = await api.call('toggle_sticky', { file: _chatPath, id: msg.id }, 'POST');
                if (res.success) renderChatView(_applyFullDataToWindow(res.data), _hasMore, false);
                else showToast(res.message || t('chat.unpin-failed'), 'error');
            });
            row.appendChild(close);
        }
        area.appendChild(row);
    });
};

// ── Row builder (shared by full render and append) ────────────────────────────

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
    const isMe     = msg.uid === currentUid;
    const isSticky = msg.sticky === true;

    const row = document.createElement('div');
    row.className = 'chat-row' + (isMe ? ' chat-row-mine' : '');
    row.dataset.id = msg.id;

    const avatarEl = document.createElement('div');
    if (!grouped) {
        // An AI gets the android silhouette instead of an initial: scanning a thread, the
        // question is which replies a person did not write, and a letter does not answer
        // it. The colour still distinguishes one AI user from another.
        const isAi = _aiUids.has(msg.uid);
        // A chosen avatar replaces the glyph or the initial; see modules/core/avatars.js.
        avatarEl.className = 'chat-avatar';
        paintAvatar(avatarEl, msg.uid, { isAi, colour: avatarColor(msg.uid), initial: (msg.name || '?').charAt(0).toUpperCase() });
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
        meta.innerHTML = `<span class="chat-name">${escHtml(msg.name)}</span><span class="chat-time">${formatTime(msg.timestamp)}</span>`;
        attachFocusClick(meta.querySelector('.chat-name'), msg);
        col.appendChild(meta);
    }

    const bubble = document.createElement('div');
    const isAiMsg = _aiUids.has(msg.uid);
    let bubbleClass = 'chat-bubble' + (isMe ? ' chat-bubble-mine' : '') + (isAiMsg ? ' chat-bubble-md' : '');
    if (isSticky) bubbleClass += ' chat-bubble-sticky';
    // A /debug report: rendered like an AI message (it is a Markdown table) but on
    // its own background, so it reads as instrumentation rather than conversation.
    // The server also keeps these out of the AI's context window.
    if (msg.is_debug) bubbleClass += ' chat-bubble-debug';
    bubble.className = bubbleClass;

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
        // A queued /aiJob waits for the cron runner — minutes to hours — so the
        // 5-minute timeout below must not apply to it (the server's stale sweep
        // skips these for the same reason).
        //
        // Once the runner picks it up it reports what it is doing, and this bubble is the
        // only place that shows: an AI user set to always run in the background gets no
        // modal. `ai_status` comes down with the message so the first paint is already
        // right; syncJobStatus() then keeps it current. Until the runner starts there is
        // no status at all, which is exactly when "Queued…" is the true answer.
        const jobLabel = aiStatusStep(msg.ai_status) || t('chat.job-queued');
        bubble.innerHTML = `<span class="chat-pending-indicator chat-pending-queued">`
            + `<span class="chat-spinner"></span>`
            + `<span id="${jobStatusElementId(msg.id)}">${escHtml(jobLabel)}</span></span>`;
        const cancelJob = jobCancelButton(msg, () => _chatPath, (data, restoreText) => {
            takeBackRender(data);
            restoreToComposer(document.getElementById('chat-input'), restoreText, autoResize);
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
            // Flip to timeout state when the deadline passes, but only if still on this chat
            const capturedPath = _chatPath;
            setTimeout(() => {
                if (_chatPath === capturedPath && state.currentChatData) {
                    renderChatView(state.currentChatData);
                }
            }, TIMEOUT_MS - age + 500);
        }
        col.appendChild(bubble);
        row.appendChild(col);
        return row;
    }

    bubble.innerHTML = renderText(msg.text, _aiUids.has(msg.uid));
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
            const res = await api.call('delete_chat_message', { file: _chatPath, id: msg.id }, 'POST');
            if (res.success) {
                const msgEl    = document.getElementById('chat-messages');
                const atBottom = msgEl ? isNearBottom(msgEl) : true;
                const savedTop = msgEl ? msgEl.scrollTop : 0;
                renderChatView(_applyFullDataToWindow(res.data), _hasMore, false);
                if (msgEl) msgEl.scrollTop = atBottom ? msgEl.scrollHeight : savedTop;
            } else showToast(res.message || t('chat.delete-failed'), 'error');
        });
        bubble.appendChild(del);
    }

    // Hover action toolbar — floated as an overlay (see .chat-actions) so it never
    // shifts the message layout when revealed. Lives inside the bubble so it is
    // positioned relative to it, but only shows on .chat-col hover.
    const actions = buildMsgActions(msg);
    if (isMe || currentRole === 'admin') {
        const pin = document.createElement('button');
        pin.className = 'chat-pin-btn' + (isSticky ? ' chat-pin-btn-active' : '');
        pin.title = isSticky ? t('chat.unpin-title') : t('chat.pin-title');
        pin.textContent = '📌';
        pin.addEventListener('click', async () => {
            const res = await api.call('toggle_sticky', { file: _chatPath, id: msg.id }, 'POST');
            if (res.success) renderChatView(_applyFullDataToWindow(res.data), _hasMore, false);
            else showToast(res.message || t('chat.pin-failed'), 'error');
        });
        actions.appendChild(pin);
    }
    bubble.appendChild(actions);

    col.appendChild(bubble);
    col.appendChild(buildReactionBar(msg));
    row.appendChild(col);
    return row;
};

// ── Topic bar ─────────────────────────────────────────────────────────────────

const updateTopicBar = (topic) => {
    const bar  = document.getElementById('chat-topic-bar');
    const text = document.getElementById('chat-topic-text');
    if (!bar || !text) return;
    if (topic) {
        text.textContent = topic;
        bar.classList.remove('hidden');
    } else {
        bar.classList.add('hidden');
    }
};

// ── Pagination helpers ────────────────────────────────────────────────────────

const _applyFullDataToWindow = (fullData) => {
    const allMsgs = fullData.messages || [];
    const allById = new Map(allMsgs.map(m => [m.id, m]));
    const curMsgs = state.currentChatData?.messages || [];
    const maxId   = curMsgs.length ? curMsgs[curMsgs.length - 1].id : 0;
    const updated = curMsgs.filter(m => allById.has(m.id)).map(m => allById.get(m.id));
    const added   = allMsgs.filter(m => m.id > maxId);
    state.currentChatData = { ...fullData, messages: [...updated, ...added] };
    return state.currentChatData;
};

const _buildLoadMoreBtn = () => {
    const btn = document.createElement('button');
    btn.id = 'chat-load-more-btn';
    btn.className = 'btn btn-sm btn-secondary chat-load-more-btn';
    btn.textContent = t('chat.load-older');
    btn.addEventListener('click', _loadOlderMessages);
    return btn;
};

const _loadOlderMessages = async () => {
    if (_loadingMore || _minVisibleId === null) return;
    _loadingMore = true;

    const btn = document.getElementById('chat-load-more-btn');
    if (btn) { btn.disabled = true; btn.textContent = t('chat.loading-older'); }

    const container = document.getElementById('chat-messages');
    const savedScrollHeight = container.scrollHeight;

    const res = await api.call('chat_messages', { file: _chatPath, before_id: _minVisibleId });
    _loadingMore = false;

    if (!res.success) {
        showToast(res.message || t('chat.load-older-failed'), 'error');
        if (btn) { btn.disabled = false; btn.textContent = t('chat.load-older'); }
        return;
    }

    if (btn) btn.remove();

    const msgs = res.messages || [];
    if (!msgs.length) { _hasMore = false; return; }

    _minVisibleId = msgs[0].id;
    _hasMore = res.has_more;

    const insertRef = container.firstChild;
    if (res.has_more) container.insertBefore(_buildLoadMoreBtn(), insertRef);

    let prev = null;
    msgs.forEach((msg, i) => {
        container.insertBefore(buildRow(msg, i > 0 && continuesChatRun(prev, msg)), insertRef);
        prev = msg;
    });

    container.scrollTop = container.scrollHeight - savedScrollHeight;

    const existingIds = new Set((state.currentChatData?.messages || []).map(m => m.id));
    state.currentChatData = {
        ...state.currentChatData,
        messages: [...msgs.filter(m => !existingIds.has(m.id)), ...(state.currentChatData?.messages || [])],
    };
};

// ── Render (full) ─────────────────────────────────────────────────────────────

export const renderChatView = (data, hasMore = false, scrollToBottom = true) => {
    const container = document.getElementById('chat-messages');
    if (!container) return;

    _hasMore = hasMore;
    updateTopicBar(data.topic || '');
    const messages = data.messages || [];
    buildStickyArea(messages);
    // Before the early return below, so a thread that has emptied also stops the poll.
    syncJobStatus(_chatPath, messages);

    _minVisibleId = messages.length ? messages[0].id : null;
    container.innerHTML = '';

    if (hasMore) container.appendChild(_buildLoadMoreBtn());

    if (!messages.length && !hasMore) {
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

// ── Append new messages only ──────────────────────────────────────────────────

const appendNewMessages = (newMsgs, prev) => {
    const container = document.getElementById('chat-messages');
    if (!container) return;

    const placeholder = container.querySelector('.chat-empty');
    if (placeholder) placeholder.remove();

    const shouldScroll = isNearBottom(container);

    newMsgs.forEach(msg => {
        container.appendChild(buildRow(msg, continuesChatRun(prev, msg)));
        prev = msg;
    });

    if (shouldScroll) container.scrollTop = container.scrollHeight;
    checkAiModal(state.currentChatData?.messages || []);
    syncJobStatus(_chatPath, state.currentChatData?.messages || []);
};

// ── Polling ───────────────────────────────────────────────────────────────────

export const stopPolling = () => {
    if (stopWatch) { stopWatch(); stopWatch = null; }
    _chatPath = null;
    updateFocus();
    closeAiModal();
    stopJobStatus();
};

export const startPolling = (path, initialMtime = 0) => {
    _lastMtime = initialMtime;
    stopPolling();
    _chatPath = path;
    updateFocus();
    const pollOnce = async () => {
        // Stop if a different non-folder page is opened; folder clicks don't unload the chat
        if (state.currentPageType !== 'folder' && state.currentPagePath !== path) { stopPolling(); return; }

        const current = state.currentChatData?.messages || [];
        const maxId   = current.length ? current[current.length - 1].id : 0;
        // An AI reply resolves its placeholder by mutating that message in place, so it
        // never shows up in a since_id result. If the same write also appends a new
        // message — a /debug report does — the incremental path below would append that
        // and return, leaving the placeholder pending with no later write to correct it:
        // a spinner that never stops. While a placeholder is outstanding, always take
        // the full refetch, which sees mutations too.
        const awaitingReply = current.some(m => m.pending);

        const res = await api.call('chat_messages', { file: path, since_id: maxId });
        if (!res.success) return;

        const newMsgs = res.messages || [];
        const mtime   = res.mtime || 0;

        if (newMsgs.length && !awaitingReply) {
            _lastMtime = mtime;
            const prev = current.length ? current[current.length - 1] : null;
            state.currentChatData = { ...state.currentChatData, messages: [...current, ...newMsgs] };
            appendNewMessages(newMsgs, prev);
            return;
        }

        if (mtime > _lastMtime || (newMsgs.length && awaitingReply)) {
            _lastMtime = mtime;
            const full = await api.call('get', { file: path });
            if (!full.success) return;
            let fullData;
            try { fullData = JSON.parse(full.data); } catch { return; }
            const msgEl    = document.getElementById('chat-messages');
            const atBottom = msgEl ? isNearBottom(msgEl) : true;
            const savedTop = msgEl ? msgEl.scrollTop : 0;
            renderChatView(_applyFullDataToWindow(fullData), _hasMore, false);
            if (msgEl) msgEl.scrollTop = atBottom ? msgEl.scrollHeight : savedTop;
            checkAiModal(state.currentChatData?.messages || []);
        }
    };

    // The same body, two triggers: push makes it immediate, the timer is the safety net.
    stopWatch = watch(rtTopic.chat(state.currentSpace, path), pollOnce,
                      { fast: POLL_MS, slow: POLL_SLOW_MS });
};

// ── Mention + command autocomplete ────────────────────────────────────────────

const setupMentionAutocomplete = (textarea, popup) => {
    let triggerStart = -1;
    let triggerChar  = '';
    let selectedIdx  = -1;

    const getItems = () => Array.from(popup.querySelectorAll('.chat-mention-item'));

    const setSelected = (idx) => {
        const items = getItems();
        items.forEach((el, i) => el.classList.toggle('chat-mention-item-active', i === idx));
        selectedIdx = idx;
        if (idx >= 0 && items[idx]) items[idx].scrollIntoView({ block: 'nearest' });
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

    const insertSelected = () => {
        const active = selectedIdx >= 0 ? getItems()[selectedIdx] : getItems()[0];
        if (!active) return false;
        active.dispatchEvent(new MouseEvent('mousedown', { bubbles: true }));
        return true;
    };

    const closePop = () => {
        popup.classList.add('hidden');
        popup.classList.remove('chat-mention-popup-cmd');
        selectedIdx  = -1;
        triggerStart = -1;
        triggerChar  = '';
    };

    textarea.addEventListener('input', async (e) => {
        // An insertion, rather than a deletion, an undo or a reformat. Absent on a
        // programmatic or legacy event, which keeps the old behaviour rather than
        // silently switching completion off.
        const typed = !e.inputType || e.inputType.startsWith('insert');
        const val = textarea.value;
        const pos = textarea.selectionStart;

        // "/skill <name>": after the command, the space's skills are the completions.
        const sk = await skillTypeahead(val, pos, popup, (name) => {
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
            popup.classList.remove('hidden');
            return;
        }

        // "src:<slug>" is a word-prefix trigger (unlike the single-char # / triggers
        // below) — explicitly forces an AI reply to use only that MCP server's tools.
        let wordStart = pos - 1;
        while (wordStart >= 0 && val[wordStart] !== ' ' && val[wordStart] !== '\n') wordStart--;
        wordStart++;
        const word = val.slice(wordStart, pos);
        if (/^src:/i.test(word)) {
            triggerStart = wordStart;
            triggerChar  = 'src:';
            const query  = word.slice(4).toLowerCase();
            selectedIdx  = -1;
            popup.innerHTML = '';
            popup.classList.add('chat-mention-popup-cmd');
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
                item.addEventListener('mousedown', (e) => {
                    e.preventDefault();
                    const curPos = textarea.selectionStart;
                    const insert = 'src:' + s.slug + ' ';
                    textarea.value = textarea.value.slice(0, triggerStart) + insert + textarea.value.slice(curPos);
                    textarea.selectionStart = textarea.selectionEnd = triggerStart + insert.length;
                    closePop();
                });
                popup.appendChild(item);
            });
            if (autoPick(query, typed)) return;
            setSelected(0);
            popup.classList.remove('hidden');
            return;
        }

        let start = pos - 1;
        while (start >= 0 && !'#@/'.includes(val[start]) && val[start] !== ' ' && val[start] !== '\n') start--;
        if (start < 0 || !'#@/'.includes(val[start])) { closePop(); return; }
        // slash commands must be at the very start of the message
        if (val[start] === '/' && start !== 0) { closePop(); return; }

        triggerStart = start;
        triggerChar  = val[start];
        const query  = val.slice(start + 1, pos).toLowerCase();
        selectedIdx  = -1;
        popup.innerHTML = '';

        if (triggerChar === '#' || triggerChar === '@') {
            popup.classList.remove('chat-mention-popup-cmd');
            // One sigil, one kind of user: # reaches an AI, @ reaches a person. This
            // also retires the /aiJob special case — that line's mention slot only ever
            // accepted an AI user, and now the sigil itself says so.
            const pool = await (triggerChar === '#' ? getAiMentionables() : getPeopleMentionables());
            const matches = pool.filter(u => u.name.toLowerCase().startsWith(query)).slice(0, 6);
            if (!matches.length) { closePop(); return; }
            matches.forEach(u => {
                const item = document.createElement('div');
                item.className = 'chat-mention-item';
                item.textContent = triggerChar + u.name;
                item.addEventListener('mousedown', (e) => {
                    e.preventDefault();
                    const curPos = textarea.selectionStart;
                    const insert = triggerChar + u.name + ' ';
                    textarea.value = textarea.value.slice(0, triggerStart) + insert + textarea.value.slice(curPos);
                    textarea.selectionStart = textarea.selectionEnd = triggerStart + insert.length;
                    closePop();
                });
                popup.appendChild(item);
            });
        } else {
            popup.classList.add('chat-mention-popup-cmd');
            const matches = availableCommands().filter(c => c.name.toLowerCase().startsWith(query));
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
                item.addEventListener('mousedown', (e) => {
                    e.preventDefault();
                    const curPos = textarea.selectionStart;
                    const insert = '/' + c.name + ' ';
                    textarea.value = textarea.value.slice(0, triggerStart) + insert + textarea.value.slice(curPos);
                    textarea.selectionStart = textarea.selectionEnd = triggerStart + insert.length;
                    closePop();
                });
                popup.appendChild(item);
            });
        }
        if (autoPick(query, typed)) return;
        setSelected(0);
        popup.classList.remove('hidden');
    });

    textarea.addEventListener('blur', () => setTimeout(closePop, 150));

    textarea.addEventListener('keydown', (e) => {
        if (popup.classList.contains('hidden')) return;
        const items = getItems();
        if (e.key === 'ArrowDown') {
            e.preventDefault();
            setSelected(Math.min(selectedIdx + 1, items.length - 1));
        } else if (e.key === 'ArrowUp') {
            e.preventDefault();
            setSelected(Math.max(selectedIdx - 1, 0));
        } else if (e.key === 'Tab' || e.key === 'Enter') {
            e.preventDefault();
            e.stopImmediatePropagation();
            insertSelected();
        } else if (e.key === 'Escape') {
            closePop();
        }
    });
};

// ── Auto-resize textarea ──────────────────────────────────────────────────────

/**
 * Cancel an AI request and take it back into the composer (core/chat_cancel.js) — from
 * the "AI is working" modal, by the reference the message was sent with.
 */
const cancelInline = async ({ id = null, ref = null, typed = '' } = {}) => {
    const file = _chatPath;
    const r = await cancelAiRequest({ file, id, ref, typed });
    if (_chatPath !== file) return;
    if (r.error !== undefined) { showToast(r.error || t('chat.cancel-failed'), 'error'); return; }
    if (r.tooLate) { showToast(t('chat.cancel-too-late'), 'info'); return; }
    if (r.data) takeBackRender(r.data);
    restoreToComposer(document.getElementById('chat-input'), r.restoreText, autoResize);
};

/** Redraw after a cancel removed messages, keeping the reader's place. */
const takeBackRender = (data) => {
    const msgEl    = document.getElementById('chat-messages');
    const atBottom = msgEl ? isNearBottom(msgEl) : true;
    const savedTop = msgEl ? msgEl.scrollTop : 0;
    renderChatView(_applyFullDataToWindow(data), _hasMore, false);
    if (msgEl) msgEl.scrollTop = atBottom ? msgEl.scrollHeight : savedTop;
};

const autoResize = (el) => {
    el.style.height = 'auto';
    el.style.height = Math.min(el.scrollHeight, 120) + 'px';
};

// ── Init (runs once at page load) ─────────────────────────────────────────────

// ⋯ menu → Purge, for a thread opened as a page. The item unfolds its choices in place
// rather than closing the menu; a choice closes it (the menu's own click handler) and asks.
const wirePurgeMenu = () => {
    const btn = document.getElementById('chat-purge-btn');
    const sub = document.getElementById('chat-purge-sub');
    if (!btn || !sub) return;
    const fold = () => { sub.classList.add('hidden'); btn.setAttribute('aria-expanded', 'false'); };
    btn.addEventListener('click', (e) => {
        e.stopPropagation();
        if (!sub.classList.contains('hidden')) { fold(); return; }
        sub.replaceChildren(...purgeChoiceButtons('file-actions-menu-item file-actions-submenu-item'));
        sub.classList.remove('hidden');
        btn.setAttribute('aria-expanded', 'true');
    });
    sub.addEventListener('click', async (e) => {
        const choice = e.target.closest('[data-keep]');
        if (!choice) return;
        fold();
        const path = state.currentPagePath;
        if (state.currentPageType !== 'chat' || !path) return;
        const data = await purgeChat(path, Number(choice.dataset.keep));
        if (data && state.currentPagePath === path) renderChatView(_applyFullDataToWindow(data), _hasMore, false);
    });
    // Opening the menu again starts with the choices folded.
    document.getElementById('file-actions-menu-btn')?.addEventListener('click', fold);
};

export const init = () => {
    wirePurgeMenu();
    const sendBtn     = document.getElementById('chat-send-btn');
    const textarea    = document.getElementById('chat-input');
    const emojiBtn    = document.getElementById('chat-emoji-btn');
    const emojiPicker = document.getElementById('chat-emoji-picker');
    const mentionPop  = document.getElementById('chat-mention-popup');
    const newTopicChk = document.getElementById('chat-newtopic-chk');
    if (!sendBtn) return;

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

    emojiBtn.addEventListener('click', (ev) => { ev.stopPropagation(); emojiPicker.classList.toggle('hidden'); });
    document.addEventListener('click', (ev) => {
        if (!emojiPicker.contains(ev.target) && ev.target !== emojiBtn) emojiPicker.classList.add('hidden');
    });

    setupMentionAutocomplete(textarea, mentionPop);
    textarea.addEventListener('input', () => autoResize(textarea));

    const inputArea = textarea.closest('.chat-input-area');
    if (inputArea) _focusChip = createFocusChip(inputArea, textarea, { onExit: () => setFocus(null) });

    const sendMessageNow = async () => {
        let text = textarea.value.trim();
        if (!text) return;
        const typed = text;     // what goes back in the box if the message never arrives

        // "New Topic" checkbox: reset the AI's context for this message, exactly as
        // typing /newTopic does. Consume (uncheck) it on any real submit; only
        // prepend for normal messages — a slash command would be swallowed by the
        // prefix, and the user isn't starting a topic when running one.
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
                const res = await api.call('update_chat_topic', { file: _chatPath, topic: arg }, 'POST');
                if (res.success) renderChatView(_applyFullDataToWindow(res.data), _hasMore, false);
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
                const res = await api.call('purge_chat_messages', { file: _chatPath, keep }, 'POST');
                if (res.success) renderChatView(_applyFullDataToWindow(res.data), _hasMore, false);
                else showToast(res.message || t('chat.cmd.purge-fail'), 'error');
                return;
            }
            if (cmd === '/debug') {
                textarea.value = ''; autoResize(textarea);
                const res = await api.call('toggle_chat_debug', { file: _chatPath }, 'POST');
                if (!res.success) { showToast(res.message || t('chat.cmd.debug-fail'), 'error'); return; }
                renderChatView(_applyFullDataToWindow(res.data), _hasMore, false);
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
                    chatPath: _chatPath, original: text, textarea, sendBtn,
                    setText: (v) => { textarea.value = v; autoResize(textarea); },
                    render:  (data) => renderChatView(_applyFullDataToWindow(data), _hasMore, true),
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

        // Detect AI user mention so we can show a waiting modal
        const users       = await getUsers();
        // A commenter cannot start an AI user: nothing is focused or awaited, the message
        // posts as written, and the server's `ai_ignored` brings the toast that says why.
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
        const focusName   = isCommenter() ? null : getFocusAi(_chatPath);
        const focus = mentionedAny?.disabled ? { text, mentionedAi: null }
            : applyFocus(text, { chatPath: _chatPath, aiUsers: aiUsers.filter(u => !u.disabled), mentionedAi: explicitAi });
        if (focusName && !mentionedAny && !text.startsWith('/') && !focus.mentionedAi) {
            showToast(t('chat.focus.unavailable', { name: focusName }), 'error');
            return;
        }
        text = focus.text;
        const mentionedAi = focus.mentionedAi;
        const hasAiMention = !!mentionedAi;

        let abortCtrl = null;
        // Names this message's AI placeholder before its id is known (core/chat_cancel.js).
        const clientRef = newClientRef();

        // A background AI is queued, not awaited — opening the waiting modal would only
        // flash it up and take it away again when the ETA comes back.
        if (hasAiMention && !mentionedAi.always_background) {
            abortCtrl = new AbortController();
            openAiModal(mentionedAi.name, () => {
            abortCtrl.abort();
            cancelInline({ ref: clientRef, typed });
        });
        }

        sendBtn.disabled = true;
        let res;
        try {
            res = await api.call('post_chat_message', { file: _chatPath, text, client_ref: clientRef }, 'POST', abortCtrl?.signal);
        } finally {
            sendBtn.disabled = false;
        }

        if (!res || res.aborted) { closeAiModal(); return; }

        if (res.success) {
            textarea.value = '';
            autoResize(textarea);
            renderChatView(_applyFullDataToWindow(res.data), _hasMore, true);
            if (res.ai_ignored) showToast(t('chat.ai-ignored-commenter', { name: res.ai_ignored }), 'info');
            // async_ai: server used fastcgi_finish_request — AI runs in background, keep
            // modal open until polling resolves the pending message.
            // No async_ai: AI already ran synchronously — close modal now.
            if (res.queued_job) {
                // Queued rather than answered inline: the runner fills the placeholder in
                // later, so there is nothing to wait on here. Same acknowledgement /aiJob
                // gives, because it is the same destination.
                showToast(res.queued_job.eta_minutes != null
                        ? t('chat.cmd.aijob-accepted', { name: res.queued_job.ai_user, minutes: res.queued_job.eta_minutes })
                        : t('chat.cmd.aijob-accepted-no-eta', { name: res.queued_job.ai_user }));
            } else if (res.async_ai) {
                const pendingMsg = (res.data?.messages || []).slice().reverse().find(m => m.pending);
                if (pendingMsg) startStatusPoll(_chatPath, pendingMsg.id);
            } else {
                closeAiModal();
            }
        } else {
            closeAiModal();
            showToast(res.message || t('chat.send-failed'), 'error');
        }
    };

    // One send at a time. A send can take a while — the user list loads first, and a
    // background AI user's job is queued before the reply comes back, with no waiting
    // modal — and pressing Send or Enter again meanwhile posted the message twice, each
    // copy starting its own AI run. The button was disabled only around the request itself,
    // and Enter never looked at it.
    let sending = false;
    const sendMessage = async () => {
        if (sending) return;
        sending = true;
        sendBtn.disabled = true;
        try { await sendMessageNow(); }
        finally { sending = false; sendBtn.disabled = false; }
    };

    sendBtn.addEventListener('click', sendMessage);
    textarea.addEventListener('keydown', (e) => {
        if (e.altKey && (e.code === 'KeyC' || e.key === 'c' || e.key === 'C')) { // toggle "New Topic"
            e.preventDefault();
            if (newTopicChk) newTopicChk.checked = !newTopicChk.checked;
            return;
        }
        if (e.key === 'Enter' && !e.shiftKey) {
            if (!mentionPop.classList.contains('hidden')) return; // let autocomplete handle it
            e.preventDefault();
            sendMessage();
        } else if (e.key === 'Escape' && mentionPop.classList.contains('hidden') && !textarea.value && getFocusAi(_chatPath)) {
            e.preventDefault();
            setFocus(null);
        }
    });

    // Warm the cache and build the AI UID set for Markdown rendering
    getUsers().then(users => {
        _aiUids = new Set(users.filter(u => u.is_ai).map(u => u.uid));
    });
    // The user list changed (an avatar was set here, or a poll saw users.json move):
    // follow it, and repaint the avatars already on screen.
    window.addEventListener('wiki:users', (e) => {
        _aiUids = new Set((e.detail || []).filter(u => u.is_ai).map(u => u.uid));
        repaintAvatars(document.getElementById('chat-messages'), uid => _aiUids.has(uid), avatarColor);
    });

    // ── Topic lightbox ─────────────────────────────────────────────────────────
    const topicLightbox  = document.getElementById('chat-topic-lightbox');
    const topicInput     = document.getElementById('chat-topic-input');
    const topicSaveBtn   = document.getElementById('chat-topic-save-btn');
    const topicCancelBtn = document.getElementById('chat-topic-cancel-btn');
    const topicCloseBtn  = document.getElementById('chat-topic-close-btn');
    const topicEmojiBtn  = document.getElementById('chat-topic-emoji-btn');
    const topicEmojiPicker = document.getElementById('chat-topic-emoji-picker');

    if (topicLightbox) {
        EMOJIS.forEach(e => {
            const btn = document.createElement('button');
            btn.className = 'chat-emoji-item';
            btn.textContent = e;
            btn.addEventListener('click', () => {
                const p = topicInput.selectionStart;
                topicInput.value = topicInput.value.slice(0, p) + e + topicInput.value.slice(p);
                topicInput.selectionStart = topicInput.selectionEnd = p + e.length;
                topicInput.focus();
                topicEmojiPicker.classList.add('hidden');
            });
            topicEmojiPicker.appendChild(btn);
        });

        topicEmojiBtn.addEventListener('click', (ev) => {
            ev.stopPropagation();
            topicEmojiPicker.classList.toggle('hidden');
        });
        document.addEventListener('click', (ev) => {
            if (!topicEmojiPicker.contains(ev.target) && ev.target !== topicEmojiBtn) {
                topicEmojiPicker.classList.add('hidden');
            }
        });

        const closeTopicLightbox = () => topicLightbox.classList.add('hidden');

        // ── Auto-purge ──────────────────────────────────────────────────────
        // Options are fixed server-side (WIKI_CHAT_POLICIES); this list mirrors them and
        // the server refuses anything else, so a stale client cannot install a policy the
        // wiki cannot explain.
        // 'inherit' first, and it is what an unconfigured thread shows — not a preference
        // but the truth: a thread with no setting of its own follows the wiki default, and
        // showing "Off" there would misreport current behaviour whenever a default is set.
        // It is also the only way *back* to following the default once something explicit
        // has been chosen.
        const RETENTION = ['inherit', '', 'count:100', 'count:200', 'count:300', 'days:30', 'days:90', 'days:180'];
        const retSelect = document.getElementById('chat-retention-select');
        const retEffect = document.getElementById('chat-retention-effect');

        const fillRetention = () => {
            if (!retSelect || retSelect.options.length) return;
            RETENTION.forEach(v => {
                const o = document.createElement('option');
                o.value = v;
                o.textContent = v === 'inherit'
                    ? t('chat-topic.retention.inherit')
                    : t('chat-topic.retention.' + (v === '' ? 'off' : v.replace(':', '-')));
                retSelect.appendChild(o);
            });
        };

        // Auto-purge deletes silently and permanently, so the dialog says what the chosen
        // rule would do to *this* thread before it is saved.
        // Name the wiki default on the inherit option — "Use the wiki default" alone does
        // not tell you whether that means keeping everything or trimming to 100.
        const labelInherit = (def) => {
            const opt = retSelect?.querySelector('option[value="inherit"]');
            if (!opt) return;
            const named = def === ''
                ? t('chat-topic.retention.off')
                : t('chat-topic.retention.' + def.replace(':', '-'));
            opt.textContent = t('chat-topic.retention.inherit-named', { policy: named });
        };

        const showEffect = async () => {
            if (!retSelect || !retEffect) return;
            const policy = retSelect.value;
            retEffect.textContent = '…';
            const res = await api.call('chat_retention_preview', { file: _chatPath, policy });
            if (!res.success) { retEffect.textContent = ''; return; }
            labelInherit(res.default ?? '');
            if (res.resolved === '') {
                retEffect.textContent = policy === 'inherit'
                    ? t('chat-topic.retention.inherit-off-hint')
                    : t('chat-topic.retention.off-hint');
                return;
            }
            retEffect.textContent = res.removes > 0
                ? t('chat-topic.retention.effect', { n: res.removes, keep: res.keeps })
                : t('chat-topic.retention.effect-none');
        };

        const saveTopic = async () => {
            const topic = topicInput.value.trim();
            topicSaveBtn.disabled = true;
            const res = await api.call('update_chat_topic', { file: _chatPath, topic }, 'POST');
            if (!res.success) {
                topicSaveBtn.disabled = false;
                showToast(res.message || t('chat.cmd.topic-fail'), 'error');
                return;
            }
            state.currentChatData = res.data;
            updateTopicBar(topic);

            // Saved second and only when changed, so an unrelated topic edit never trims
            // a thread as a side effect.
            const policy  = retSelect ? retSelect.value : 'inherit';
            const current = state.currentChatData?.retention ?? null;   // null = inheriting
            if (retSelect && policy !== (current === null ? 'inherit' : current)) {
                const r = await api.call('set_chat_retention', { file: _chatPath, policy }, 'POST');
                if (r.success) {
                    state.currentChatData = r.data;
                    if (r.removed > 0) {
                        renderChatView(_applyFullDataToWindow(r.data), _hasMore, true);
                        showToast(t('chat-topic.retention.purged', { n: r.removed }), 'info');
                    }
                } else {
                    showToast(r.message || t('chat-topic.retention.failed'), 'error');
                }
            }
            topicSaveBtn.disabled = false;
            closeTopicLightbox();
        };

        topicSaveBtn.addEventListener('click', saveTopic);
        topicCancelBtn.addEventListener('click', closeTopicLightbox);
        topicCloseBtn.addEventListener('click', closeTopicLightbox);
        topicLightbox.addEventListener('click', (e) => { if (e.target === topicLightbox) closeTopicLightbox(); });
        topicInput.addEventListener('keydown', (e) => {
            if (e.key === 'Escape') closeTopicLightbox();
        });

        const topicBtn = document.getElementById('chat-topic-btn');
        if (topicBtn) {
            topicBtn.addEventListener('click', () => {
                topicInput.value = state.currentChatData?.topic || '';
                fillRetention();
                if (retSelect) {
                    const cur = state.currentChatData?.retention ?? null;
                    retSelect.value = cur === null ? 'inherit' : cur;
                    labelInherit(state.currentChatData?.retentionDefault ?? '');
                    showEffect();
                }
                topicEmojiPicker.classList.add('hidden');
                topicLightbox.classList.remove('hidden');
                setTimeout(() => topicInput.focus(), 50);
            });
            retSelect?.addEventListener('change', showEffect);
        }
    }
};
