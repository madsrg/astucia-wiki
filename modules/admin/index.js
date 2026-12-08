// Astucia Wiki — Copyright (C) 2026 Mads Rotwitt
// Free software under the GNU GPL v3 or later. See LICENSE for the full notice,
// or <https://www.gnu.org/licenses/>. Distributed WITHOUT ANY WARRANTY.
import { api } from '../core/api.js';
import { state } from '../core/state.js';
import { icons } from '../core/icons.js';
import { showToast, confirmModal } from '../core/utils.js';
import { invalidateUsers } from '../core/users.js';
import { avatarCircleHtml, avatarPickerHtml, wireAvatarPicker } from '../core/avatars.js';
import { invalidateMcpServers } from '../core/mcp_servers.js';
import { t, getLanguage } from '../i18n/index.js';
import { isLive, subscribe, rtTopic } from '../realtime/index.js';
import { loadWorkflows, initWorkflows } from './workflows.js';
import { loadGenerators } from './generators.js';
import { loadProvisioning, setKnownClaims } from './provisioning.js';
import { openPagePicker } from './page_picker.js';
import { loadTaxonomyPane } from './taxonomy.js';
import { loadSkills, initSkills } from './skills.js';
import { loadRetentionPane } from './retention.js';

// ── State ─────────────────────────────────────────────────────────────────────

let users        = [];
let adminPwLinks = false;
let provLoaded   = false;   // the automatic-access editor, loaded with the first request list   // can this wiki email set-password links (APP_BASE_URL + mail)?
let requests     = [];
let aiUsers      = [];
let apiAccounts  = [];
let allSpaces    = []; // loaded once when admin lightbox opens
let isDirty     = false;
const ROLES     = ['admin', 'editor', 'commenter', 'reader'];
const AI_ROLES  = ['editor', 'commenter', 'reader'];
const ME_SUB    = () => window.WIKI_USER_SUB || '';

const escHtml = (s) => String(s ?? '').replace(/&/g,'&amp;').replace(/</g,'&lt;').replace(/>/g,'&gt;').replace(/"/g,'&quot;');

// ── Helpers ───────────────────────────────────────────────────────────────────

const markDirty = (dirty = true) => {
    isDirty = dirty;
    document.getElementById('admin-dirty-notice')?.classList.toggle('hidden', !dirty);
    const btn = document.getElementById('admin-save-btn');
    if (btn) btn.disabled = !dirty;
};

const updateRequestsBadge = () => {
    const badge = document.getElementById('admin-requests-badge');
    if (!badge) return;
    const pending = requests.filter(r => r.status === 'pending').length;
    if (pending > 0) {
        badge.textContent = pending;
        badge.classList.remove('hidden');
    } else {
        badge.classList.add('hidden');
    }
};

const TAB_GROUPS = {
    users:      ['users', 'requests', 'api'],
    ai:         ['ai', 'llm', 'jobs', 'oneoff', 'mcp', 'skills'],
    monitoring: ['logs', 'errorlog', 'audit', 'diagnostics', 'realtime', 'sysinfo'],
    content:    ['reindex', 'deleted', 'retention', 'metadata', 'maps', 'taxonomy', 'workflows', 'generators'],
};
const lastTabInGroup = { users: 'users', ai: 'ai', monitoring: 'logs', content: 'reindex' };

const switchGroup = (groupName) => {
    document.querySelectorAll('.admin-group').forEach(g =>
        g.classList.toggle('active', g.dataset.group === groupName));
    // A tab marked unavailable (the Requests tab on a wiki without SSO) stays hidden: this
    // used to show every tab of the group, undoing the mode's hide on the first switch.
    document.querySelectorAll('.admin-tab').forEach(tab =>
        tab.classList.toggle('hidden', tab.dataset.group !== groupName || tab.dataset.unavailable === '1'));
    switchTab(lastTabInGroup[groupName] || TAB_GROUPS[groupName][0]);
};

// The load the last switchTab started for its pane, so a caller can wait for the list before
// drawing a form over it (openAdminAt) — otherwise the list, arriving later, replaces the form.
let tabLoad = Promise.resolve();

const switchTab = (name) => {
    tabLoad = Promise.resolve();
    document.querySelectorAll('.admin-tab').forEach(tb =>
        tb.classList.toggle('active', tb.dataset.tab === name));
    document.querySelectorAll('.admin-pane').forEach(p =>
        p.classList.toggle('hidden', p.id !== `admin-pane-${name}`));
    document.getElementById('admin-footer-users')?.classList.toggle('hidden',        name !== 'users');
    document.getElementById('admin-footer-requests')?.classList.toggle('hidden',     name !== 'requests');
    document.getElementById('admin-footer-logs')?.classList.toggle('hidden',         name !== 'logs');
    document.getElementById('admin-footer-errorlog')?.classList.toggle('hidden',      name !== 'errorlog');
    document.getElementById('admin-footer-diagnostics')?.classList.toggle('hidden',  name !== 'diagnostics');
    document.getElementById('admin-footer-ai')?.classList.toggle('hidden',           name !== 'ai');
    document.getElementById('admin-footer-api')?.classList.toggle('hidden',           name !== 'api');
    document.getElementById('admin-footer-jobs')?.classList.toggle('hidden',         name !== 'jobs');
    document.getElementById('admin-footer-oneoff')?.classList.toggle('hidden',       name !== 'oneoff');
    document.getElementById('admin-footer-mcp')?.classList.toggle('hidden',          name !== 'mcp');
    document.getElementById('admin-footer-llm')?.classList.toggle('hidden',          name !== 'llm');
    document.getElementById('admin-footer-deleted')?.classList.toggle('hidden',      name !== 'deleted');
    document.getElementById('admin-footer-reindex')?.classList.toggle('hidden',      name !== 'reindex');
    document.getElementById('admin-footer-workflows')?.classList.toggle('hidden',    name !== 'workflows');
    document.getElementById('admin-footer-skills')?.classList.toggle('hidden',       name !== 'skills');
    const activeTab = document.querySelector(`.admin-tab[data-tab="${name}"]`);
    if (activeTab?.dataset.group) lastTabInGroup[activeTab.dataset.group] = name;
    if (name === 'logs')        loadLogFiles();
    if (name === 'audit')       loadAuditPane();
    if (name === 'requests')    loadRequests();
    if (name === 'errorlog')    loadErrorLogFiles();
    if (name === 'diagnostics') loadDiagnostics();
    if (name === 'realtime')    loadRealtimeStatus();
    if (name === 'sysinfo')     loadSystemInfo();
    if (name === 'ai')          tabLoad = loadAiUsers();
    if (name === 'api')         loadApiAccounts();
    if (name === 'jobs')        loadAgentJobs();
    if (name === 'oneoff')      tabLoad = loadOneoffJobs();
    if (name === 'deleted')     loadDeletedPages();
    if (name === 'reindex')     loadReindexPane();
    if (name === 'retention')   loadRetentionPane();
    if (name === 'metadata')    loadMetadataPane();
    if (name === 'maps')        loadMapsPane();
    if (name === 'mcp')         loadMcpServers();
    if (name === 'llm')         tabLoad = loadLlmConnections();
    if (name === 'workflows')   tabLoad = loadWorkflows();
    if (name === 'generators')  loadGenerators();
    if (name === 'taxonomy')    loadTaxonomyPane();
    if (name === 'skills')      loadSkills();
};


// ── System prompt gallery ─────────────────────────────────────────────────────
//
// Picking one **copies its text** into the prompt box. It is a starting point that the
// administrator then edits, not a subscription — an upstream change must never alter how
// somebody's AI user behaves without them touching it. That is also why the confirm below
// warns before replacing a prompt that already has content.

const openPromptGallery = async () => {
    const ta = document.getElementById('ai-f-prompt');
    if (!ta) return;

    const res = await api.call('admin_prompt_gallery');
    if (!res.success || !res.prompts?.length) {
        showToast(res.message || t('admin.ai.gallery-failed'), 'error');
        return;
    }

    // Where the list came from is worth saying: an admin looking at a short or old list
    // should be able to tell "the vendor publishes this" from "we could not reach it".
    const note = { remote: 'admin.ai.gallery-src-remote', cache: 'admin.ai.gallery-src-cache',
                   'cache-stale': 'admin.ai.gallery-src-stale', bundled: 'admin.ai.gallery-src-bundled' }[res.source];

    const html = `<div class="gallery-list">` + res.prompts.map((p, i) => `
        <button type="button" class="gallery-item" data-i="${i}">
            <span class="gallery-item-title">${escHtml(p.title)}</span>
            ${p.description ? `<span class="gallery-item-desc">${escHtml(p.description)}</span>` : ''}
        </button>`).join('') +
        `</div><p class="gallery-source">${escHtml(t(note))}${res.updated ? ' · ' + escHtml(res.updated) : ''}</p>`;

    const host = document.getElementById('confirm-modal-message');
    const onPick = async (e) => {
        const btn = e.target.closest('.gallery-item');
        if (!btn) return;
        e.preventDefault();
        const p = res.prompts[Number(btn.dataset.i)];
        if (!p) return;
        // Replacing text somebody wrote is the one destructive thing this dialog can do.
        if (ta.value.trim() && !await confirmModal(t('admin.ai.gallery-replace-title'), {
                message: t('admin.ai.gallery-replace', { title: p.title }),
                confirmLabel: t('admin.ai.gallery-replace-ok'), dangerous: true })) return;
        document.getElementById('confirm-modal-ok')?.click();
        ta.value = p.prompt;
        ta.dispatchEvent(new Event('input'));
        ta.focus();
        showToast(t('admin.ai.gallery-applied', { title: p.title }), 'success');
    };
    host?.addEventListener('click', onPick);
    try {
        await confirmModal(t('admin.ai.gallery-title'), {
            messageHtml: html, confirmLabel: t('btn.close'), hideCancel: true,
        });
    } finally {
        host?.removeEventListener('click', onPick);
    }
};

// Chat retention and Mentions live in the Retention policies tab — see retention.js.

// ── Page Metadata tab (Content) ───────────────────────────────────────────────
//
// Reading a page's `---` front matter and preserving it across a save are unconditional —
// a file's own metadata is its own, and losing it would be a bug rather than a setting.
// What *is* a choice is whether an LLM sees it: a block can carry instructions addressed
// to a model ("status: draft — do not publish"), which is useful when it is intended and
// prompt injection when it is not. Off by default, therefore, and an explicit decision.

const loadMetadataPane = async () => {
    const box  = document.getElementById('admin-fm-expose-ai');
    const save = document.getElementById('admin-fm-save');
    if (!box || !save) return;

    if (!save.dataset.bound) {
        save.dataset.bound = '1';
        save.addEventListener('click', async () => {
            save.disabled = true;
            const res = await api.call('admin_frontmatter_settings',
                                       { expose_ai: box.checked ? '1' : '0' }, 'POST');
            save.disabled = false;
            if (res.success) box.checked = !!res.expose_ai;
            showToast(res.success ? t('admin.metadata.saved') : (res.message || t('admin.metadata.failed')),
                      res.success ? 'success' : 'error');
        });
    }
    const res = await api.call('admin_frontmatter_settings');
    if (res.success) box.checked = !!res.expose_ai;
};

// ── Maps tab (Content) ────────────────────────────────────────────────────────
//
// ```map blocks in pages (modules/maps, maps.php). On by default, with OpenStreetMap's
// services; an admin can switch maps off, or point the address lookup and the tiles at a
// server of their own — a blank field is the built-in default, shown as its placeholder.

const MAP_TYPES = ['streets', 'satellite', 'topo'];

const loadMapsPane = async () => {
    const enabled = document.getElementById('admin-maps-enabled');
    const geocoder = document.getElementById('admin-maps-geocoder');
    const tilesBox = document.getElementById('admin-maps-tiles');
    const save = document.getElementById('admin-maps-save');
    if (!enabled || !save) return;

    const res = await api.call('admin_map_settings');
    if (!res.success) { showToast(res.message || t('admin.maps.failed'), 'error'); return; }
    const fill = (st) => {
        enabled.checked = !!st.enabled;
        geocoder.value = st.geocoder || '';
        MAP_TYPES.forEach(type => {
            document.getElementById(`admin-maps-tile-${type}`).value = st.tiles?.[type]?.url || '';
            document.getElementById(`admin-maps-attr-${type}`).value = st.tiles?.[type]?.attribution || '';
        });
    };
    geocoder.placeholder = res.defaults?.geocoder || '';

    if (!tilesBox.dataset.built) {
        tilesBox.dataset.built = '1';
        MAP_TYPES.forEach(type => {
            const g = document.createElement('div');
            g.className = 'form-group';
            const lab = document.createElement('label');
            lab.className = 'form-label';
            lab.htmlFor = `admin-maps-tile-${type}`;
            lab.textContent = t('admin.maps.tiles', { type: t(`map.type-${type}`) });
            const url = document.createElement('input');
            Object.assign(url, { type: 'text', id: `admin-maps-tile-${type}`, className: 'form-control', spellcheck: false,
                                 placeholder: res.defaults?.tiles?.[type] || '' });
            const attr = document.createElement('input');
            Object.assign(attr, { type: 'text', id: `admin-maps-attr-${type}`, className: 'form-control admin-maps-attr',
                                  placeholder: t('admin.maps.attribution-ph') });
            g.append(lab, url, attr);
            tilesBox.appendChild(g);
        });
        const hint = document.createElement('p');
        hint.className = 'pref-hint';
        hint.textContent = t('admin.maps.tiles-hint');
        tilesBox.appendChild(hint);
    }
    fill(res.settings || {});

    if (!save.dataset.bound) {
        save.dataset.bound = '1';
        save.addEventListener('click', async () => {
            const settings = { enabled: enabled.checked, geocoder: geocoder.value.trim(), tiles: {} };
            MAP_TYPES.forEach(type => {
                settings.tiles[type] = {
                    url: document.getElementById(`admin-maps-tile-${type}`).value.trim(),
                    attribution: document.getElementById(`admin-maps-attr-${type}`).value.trim(),
                };
            });
            save.disabled = true;
            const r = await api.call('admin_map_settings', { settings: JSON.stringify(settings) }, 'POST');
            save.disabled = false;
            if (r.success) fill(r.settings);
            // Pages read the map settings at load (window.WIKI_MAPS), so say when they apply.
            showToast(r.success ? t('admin.maps.saved') : (r.message || t('admin.maps.failed')),
                      r.success ? 'success' : 'error');
        });
    }
};

// ── Audit Log tab ─────────────────────────────────────────────────────────────
//
// Off by default, so the pane is as much about the switch as the entries. The date list
// comes from the files that exist rather than a calendar: a day with no changes has no
// file, and offering it would suggest the log had been cleared.

const AUDIT_ACTION_CLASS = {
    create: 'audit-create', update: 'audit-update', delete: 'audit-delete',
    rename: 'audit-rename', copy: 'audit-copy', tag: 'audit-tag',
    attach: 'audit-attach', detach: 'audit-detach', restore: 'audit-restore',
};

const renderAuditEntries = (rows) => {
    const box = document.getElementById('admin-audit-entries');
    if (!box) return;
    if (!rows.length) { box.innerHTML = `<p class="admin-empty">${escHtml(t('admin.audit.none'))}</p>`; return; }
    const table = document.createElement('table');
    table.className = 'admin-table audit-table';
    table.innerHTML = `<thead><tr>
        <th>${escHtml(t('admin.audit.col-time'))}</th>
        <th>${escHtml(t('admin.audit.col-user'))}</th>
        <th>${escHtml(t('admin.audit.col-source'))}</th>
        <th>${escHtml(t('admin.audit.col-action'))}</th>
        <th>${escHtml(t('admin.audit.col-page'))}</th>
    </tr></thead>`;
    const tbody = document.createElement('tbody');
    tbody.innerHTML = rows.map((r, i) => {
        const failed = r.status !== 'success';
        // Four columns, each answering one question: when, who, what, to which page.
        // The Space belongs with the page rather than in a column of its own — together
        // they are one identity — and everything else that used to sit in a "detail"
        // column is a property of the actor or of the page, so it lives with whichever
        // it describes. On an ordinary web edit that leaves nothing extra to show, which
        // is itself the useful signal: nothing unusual about this one.
        const page = r.object
            ? [
                r.space ? `<span class="sr-space-badge">${escHtml(r.space)}</span>` : '',
                escHtml(r.object),
                r.object_new ? `<span class="audit-arrow">→</span> ${escHtml(r.object_new)}` : '',
                // The id is the durable identifier: a title changes, and after a rename it
                // is the only thing tying the two lines together.
                r.object_id ? `<span class="audit-id">#${escHtml(r.object_id)}</span>` : '',
              ].filter(Boolean).join(' ')
            : '<span class="ai-users-empty">—</span>';
        // Why it did not happen belongs with the page it did not happen to.
        const reason = failed && r.reason ? `<div class="audit-reason">${escHtml(r.reason)}</div>` : '';
        // Where it came from earns a column of its own: it is short, repetitive and worth
        // scanning down. The requester qualifies it — an agent job is "on behalf of" —
        // so it belongs in the same cell rather than beside the name.
        const source = [
            r.via ? `<span class="audit-via">${escHtml(r.via)}</span>` : '',
            r.requested_by ? `<span class="audit-origin">${escHtml(t('admin.audit.for', { name: r.requested_by }))}</span>` : '',
        ].filter(Boolean).join(' ');
        const time = (r.ts || '').replace('T', ' ').slice(0, 19);
        return `<tr class="audit-row ${failed ? 'audit-failed' : ''}" data-i="${i}" title="${escHtml(t('admin.audit.row-hint'))}">
            <td class="audit-time">${escHtml(time)}</td>
            <td class="audit-user" title="${escHtml(r.user || '')}">${escHtml(r.user || '—')}</td>
            <td class="audit-source">${source}</td>
            <td><span class="audit-action ${AUDIT_ACTION_CLASS[r.action] || ''}">${escHtml(r.action || '')}</span>${
                failed ? ` <span class="audit-denied">${escHtml(t('admin.audit.denied'))}</span>` : ''}</td>
            <td>${page}${reason}</td>
        </tr>`;
    }).join('');
    table.appendChild(tbody);
    box.innerHTML = '';
    box.appendChild(table);

    // The table shows four columns because that is what stays readable; the record has a
    // dozen fields. Rather than choose which to drop — or squeeze them all in — a row
    // opens the whole entry, including the ones with no column: the source address, the
    // internal action name, and the raw line as it sits in the file.
    tbody.addEventListener('click', (e) => {
        const tr = e.target.closest('.audit-row');
        if (tr) showAuditEntry(rows[Number(tr.dataset.i)]);
    });
};

// Field names are shown as they appear in the log rather than translated. They are the
// CIM names an operator will query in Splunk or grep for in the file, so a friendlier
// label here would be a second vocabulary to learn.
const AUDIT_FIELD_ORDER = ['ts', 'user', 'user_id', 'action', 'status', 'reason', 'object',
    'object_id', 'object_new', 'object_category', 'dest', 'space', 'via', 'requested_by',
    'src', 'api_action', 'tool'];

const showAuditEntry = async (row) => {
    if (!row) return;
    const keys = [...AUDIT_FIELD_ORDER.filter(k => row[k] !== undefined && row[k] !== ''),
                  ...Object.keys(row).filter(k => !AUDIT_FIELD_ORDER.includes(k))];
    const dl = keys.map(k =>
        `<div class="audit-field"><span class="audit-field-key">${escHtml(k)}</span>` +
        `<span class="audit-field-val">${escHtml(String(row[k]))}</span></div>`).join('');
    await confirmModal(t('admin.audit.entry-title'), {
        messageHtml: `<div class="audit-detail">${dl}</div>` +
            `<p class="space-settings-hint">${escHtml(t('admin.audit.raw'))}</p>` +
            `<pre class="jobs-log">${escHtml(JSON.stringify(row))}</pre>`,
        confirmLabel: t('chat.cmd.ai-users-close'),
        hideCancel: true,
    });
};

const loadAuditEntries = async () => {
    const date = document.getElementById('admin-audit-date')?.value || '';
    const user = document.getElementById('admin-audit-user')?.value || '';
    if (!date) { renderAuditEntries([]); return; }
    const res = await api.call('admin_get_audit_entries', { date, user });
    if (!res.success) { showToast(res.message || t('admin.audit.load-failed'), 'error'); return; }

    // The user list is per-day, so it is refreshed with the entries — but only when the
    // filter is not narrowing them, or picking a user would erase everyone else.
    const sel = document.getElementById('admin-audit-user');
    if (sel && !user) {
        sel.innerHTML = `<option value="">${escHtml(t('admin.audit.all-users'))}</option>`
            + (res.users || []).map(u => `<option value="${escHtml(u)}">${escHtml(u)}</option>`).join('');
    }
    renderAuditEntries(res.data || []);
};

const loadAuditPane = async () => {
    const res = await api.call('admin_audit_config');
    if (!res.success) return;
    const sw = document.getElementById('admin-audit-enabled');
    if (sw) sw.checked = !!res.enabled;
    const sel = document.getElementById('admin-audit-date');
    if (sel) {
        const dates = res.dates || [];
        sel.innerHTML = dates.length
            ? dates.map(d => `<option value="${escHtml(d.date)}">${escHtml(d.date)} (${Math.round(d.size / 1024)} KB)</option>`).join('')
            : `<option value="">${escHtml(t('admin.audit.no-days'))}</option>`;
    }
    document.getElementById('admin-audit-user')?.replaceChildren();
    await loadAuditEntries();
};

// ── Users tab ─────────────────────────────────────────────────────────────────

const spacesLabel = (spaces) => {
    if (spaces === null || spaces === undefined) return t('admin.users.all-spaces');
    if (spaces.length === 0) return t('admin.users.none-label');
    return spaces.join(', ');
};

// Standalone Spaces dropdown for the AI User / API Account forms (as opposed to
// makeSpacesCell below, which is bound to a row in the human Users table).
// Renders HTML via spacesFieldHtml(prefix, current), then wireSpacesField(prefix)
// wires it up after insertion, and readSpacesField(prefix) reads the selection
// back out of the DOM at save time — matching how the MCP-server checkboxes on
// the AI User form are read (see .ai-f-mcp-cb), rather than tracking JS state.
const spacesFieldHtml = (prefix, current) => {
    if (!allSpaces.length) return `<span class="admin-spaces-all">${t('admin.users.all-spaces')}</span>`;
    const isAll = current === null || current === undefined;
    return `
        <div class="admin-spaces-wrap">
            <button type="button" id="${prefix}-spaces-btn" class="admin-spaces-btn">${escHtml(spacesLabel(current ?? null))}</button>
            <div id="${prefix}-spaces-dropdown" class="admin-spaces-dropdown hidden">
                <label class="admin-spaces-option">
                    <input type="checkbox" id="${prefix}-spaces-all" ${isAll ? 'checked' : ''}>
                    <span>${t('admin.users.all-spaces')}</span>
                </label>
                <div class="admin-spaces-sep"></div>
                <div class="admin-spaces-grid">
                ${allSpaces.map(sp => `
                    <label class="admin-spaces-option">
                        <input type="checkbox" class="${prefix}-spaces-cb" value="${escHtml(sp)}" ${!isAll && current.includes(sp) ? 'checked' : ''} ${isAll ? 'disabled' : ''}>
                        <span>${escHtml(sp)}</span>
                    </label>`).join('')}
                </div>
            </div>
        </div>`;
};

const wireSpacesField = (prefix) => {
    const btn      = document.getElementById(`${prefix}-spaces-btn`);
    const dropdown = document.getElementById(`${prefix}-spaces-dropdown`);
    const allCb    = document.getElementById(`${prefix}-spaces-all`);
    if (!btn || !dropdown || !allCb) return;
    const updateLabel = () => {
        const selected = [...dropdown.querySelectorAll(`.${prefix}-spaces-cb:checked`)].map(c => c.value);
        btn.textContent = spacesLabel(allCb.checked ? null : selected);
    };
    btn.addEventListener('click', (e) => { e.stopPropagation(); dropdown.classList.toggle('hidden'); });
    allCb.addEventListener('change', () => {
        dropdown.querySelectorAll(`.${prefix}-spaces-cb`).forEach(cb => { cb.checked = false; cb.disabled = allCb.checked; });
        updateLabel();
    });
    dropdown.querySelectorAll(`.${prefix}-spaces-cb`).forEach(cb => cb.addEventListener('change', updateLabel));
};

// Returns null (all spaces) or a string[] of selected space names.
const readSpacesField = (prefix) => {
    const allCb = document.getElementById(`${prefix}-spaces-all`);
    if (!allCb || allCb.checked) return null;
    return [...document.querySelectorAll(`.${prefix}-spaces-cb:checked`)].map(cb => cb.value);
};

// Extra HTTP headers editor — an editable list of name/value pairs sent on every
// outbound request (AI model endpoint or MCP server). Handles gateway auth such
// as Cloudflare Access (CF-Access-Client-Id / CF-Access-Client-Secret). Rendered
// via extraHeadersFieldHtml(prefix, headers), wired with wireExtraHeadersField,
// and read back as a {name,value}[] list by readExtraHeadersField at save time.
const extraHeaderRowHtml = (prefix, name = '', value = '') => `
    <div class="admin-xhdr-row" style="display:flex;gap:0.4rem;margin-bottom:0.35rem">
        <input type="text" class="${prefix}-xhdr-name form-control" value="${escHtml(name)}" placeholder="${t('admin.xhdr.name-ph')}" style="flex:1">
        <input type="text" class="${prefix}-xhdr-value form-control" value="${escHtml(value)}" placeholder="${t('admin.xhdr.value-ph')}" style="flex:1.4">
        <button type="button" class="${prefix}-xhdr-del btn btn-icon btn-secondary" title="${t('admin.xhdr.remove')}" aria-label="${t('admin.xhdr.remove')}">&times;</button>
    </div>`;

const extraHeadersFieldHtml = (prefix, headers) => {
    const rows = (Array.isArray(headers) ? headers : [])
        .map(h => extraHeaderRowHtml(prefix, h?.name ?? '', h?.value ?? '')).join('');
    return `
        <div id="${prefix}-xhdr-rows">${rows}</div>
        <button type="button" id="${prefix}-xhdr-add" class="btn btn-sm btn-secondary">${t('admin.xhdr.add')}</button>`;
};

const wireExtraHeadersField = (prefix) => {
    const rows   = document.getElementById(`${prefix}-xhdr-rows`);
    const addBtn = document.getElementById(`${prefix}-xhdr-add`);
    if (!rows || !addBtn) return;
    addBtn.addEventListener('click', () => rows.insertAdjacentHTML('beforeend', extraHeaderRowHtml(prefix)));
    rows.addEventListener('click', (e) => {
        if (e.target.closest(`.${prefix}-xhdr-del`)) e.target.closest('.admin-xhdr-row')?.remove();
    });
};

// Returns a {name, value}[] list, dropping rows whose name is blank.
const readExtraHeadersField = (prefix) => {
    const rows = document.getElementById(`${prefix}-xhdr-rows`);
    if (!rows) return [];
    return [...rows.querySelectorAll('.admin-xhdr-row')].map(r => ({
        name:  r.querySelector(`.${prefix}-xhdr-name`)?.value.trim() || '',
        value: r.querySelector(`.${prefix}-xhdr-value`)?.value ?? '',
    })).filter(h => h.name !== '');
};

const makeSpacesCell = (u, i) => {
    const isAdmin = u.role === 'admin';
    const td = document.createElement('td');

    if (isAdmin || !allSpaces.length) {
        const note = document.createElement('span');
        note.className = 'admin-spaces-all';
        note.textContent = isAdmin ? t('admin.users.all-admin') : spacesLabel(u.spaces ?? null);
        td.appendChild(note);
        return td;
    }

    // Dropdown wrapper
    const wrap = document.createElement('div');
    wrap.className = 'admin-spaces-wrap';

    const btn = document.createElement('button');
    btn.type = 'button';
    btn.className = 'admin-spaces-btn';
    btn.textContent = spacesLabel(u.spaces ?? null);

    const dropdown = document.createElement('div');
    dropdown.className = 'admin-spaces-dropdown hidden';

    // "All spaces" option
    const allRow = document.createElement('label');
    allRow.className = 'admin-spaces-option';
    const allCb = document.createElement('input');
    allCb.type = 'checkbox';
    allCb.checked = (u.spaces === null || u.spaces === undefined);
    const allLbl = document.createElement('span');
    allLbl.textContent = t('admin.users.all-spaces');
    allRow.append(allCb, allLbl);
    dropdown.appendChild(allRow);

    const sep = document.createElement('div');
    sep.className = 'admin-spaces-sep';
    dropdown.appendChild(sep);

    // Individual space checkboxes, in columns of eight (.admin-spaces-grid)
    const grid = document.createElement('div');
    grid.className = 'admin-spaces-grid';
    dropdown.appendChild(grid);
    allSpaces.forEach(space => {
        const row = document.createElement('label');
        row.className = 'admin-spaces-option';
        const cb = document.createElement('input');
        cb.type = 'checkbox';
        cb.value = space;
        cb.checked = (u.spaces === null || u.spaces === undefined) ? false : u.spaces.includes(space);
        cb.disabled = allCb.checked;
        const lbl = document.createElement('span');
        lbl.textContent = space;
        row.append(cb, lbl);

        cb.addEventListener('change', () => {
            const selected = [...dropdown.querySelectorAll('input[type=checkbox][value]')]
                .filter(c => c.checked).map(c => c.value);
            users[i] = { ...users[i], spaces: selected };
            btn.textContent = spacesLabel(selected);
            markDirty();
        });

        grid.appendChild(row);
    });

    allCb.addEventListener('change', () => {
        const isAll = allCb.checked;
        dropdown.querySelectorAll('input[type=checkbox][value]').forEach(c => {
            c.checked = false;
            c.disabled = isAll;
        });
        users[i] = { ...users[i], spaces: isAll ? null : [] };
        btn.textContent = spacesLabel(isAll ? null : []);
        markDirty();
    });

    btn.addEventListener('click', (e) => {
        e.stopPropagation();
        dropdown.classList.toggle('hidden');
    });

    wrap.append(btn, dropdown);
    td.appendChild(wrap);
    return td;
};

const renderUsers = () => {
    const container = document.getElementById('admin-users-table');
    if (!container) return;

    if (!users.length) {
        container.innerHTML = `<p class="admin-empty">${t('admin.users.none')}</p>`;
        return;
    }

    const table = document.createElement('table');
    table.className = 'admin-table';
    table.innerHTML = `<thead><tr><th>${t('admin.col.name')}</th><th>${t('admin.col.email')}</th><th>${t('admin.col.auth')}</th><th>${t('admin.col.role')}</th><th>${t('admin.col.spaces')}</th><th></th></tr></thead>`;
    const tbody = document.createElement('tbody');

    users.forEach((u, i) => {
        const isMe = !!(u.uid && u.uid === window.WIKI_USER_UID);
        const tr = document.createElement('tr');
        if (isMe) tr.classList.add('admin-row-self');

        const tdName = document.createElement('td');
        tdName.className = 'admin-td-name';
        // Without SSO nothing refreshes the name from a provider, so it is the admin's to edit.
        if (!u.sso) {
            const inp = document.createElement('input');
            inp.type = 'text';
            inp.className = 'form-control admin-inline-input';
            inp.value = u.name || '';
            inp.placeholder = t('admin.users.name-ph');
            inp.addEventListener('input', () => { users[i] = { ...users[i], name: inp.value }; markDirty(); inp.style.borderColor = ''; });
            tdName.appendChild(inp);
        } else {
            tdName.textContent = u.name || '—';
            if (isMe) {
                const badge = document.createElement('span');
                badge.className = 'admin-you-badge';
                badge.textContent = t('admin.users.you');
                tdName.appendChild(badge);
            }
        }

        const tdEmail = document.createElement('td');
        tdEmail.className = 'admin-td-email';
        // The SSO address is the provider's and read-only; the email-code address is the
        // admin's. An account with both shows the one above the other.
        const hasOtp = u.otpEmail !== undefined;
        if (u.sso) {
            const ssoAddr = document.createElement('span');
            ssoAddr.textContent = u.email || '—';
            tdEmail.appendChild(ssoAddr);
        }
        if (hasOtp) {
            const inp = document.createElement('input');
            inp.type = 'email';
            inp.className = 'form-control admin-inline-input admin-otp-input';
            inp.value = u.otpEmail || '';
            inp.placeholder = t('admin.users.email-ph');
            if (u.sso) inp.title = t('admin.users.otp-addr-title');
            inp.addEventListener('input', () => { users[i] = { ...users[i], otpEmail: inp.value }; markDirty(); inp.style.borderColor = ''; });
            tdEmail.appendChild(inp);
        }
        // The address mail is actually sent to, when the person has chosen a different one
        // in My Preferences. Shown beneath the login address rather than replacing it —
        // the whole point of the split is that the identity stays visible here.
        if (u.notifyEmail && u.notifyEmail.trim() && u.notifyEmail.trim() !== (u.email || '').trim()) {
            const alt = document.createElement('span');
            alt.className = 'admin-notify-email';
            alt.textContent = t('admin.users.notify-email', { email: u.notifyEmail.trim() });
            alt.title = t('admin.users.notify-email-title');
            tdEmail.appendChild(alt);
        }

        // One badge per sign-in method. With both, either can be removed (×); an SSO
        // account can be given an email code. Removing the last one is not offered.
        const tdAuth = document.createElement('td');
        tdAuth.className = 'admin-td-auth';
        const methodBadge = (cls, label, onRemove) => {
            const b = document.createElement('span');
            b.className = `admin-auth-badge admin-auth-${cls}`;
            b.textContent = label;
            if (onRemove) {
                const x = document.createElement('button');
                x.type = 'button';
                x.className = 'admin-auth-remove';
                x.textContent = '×';
                x.title = t('admin.users.remove-method', { method: label });
                x.addEventListener('click', () => { onRemove(); markDirty(); renderUsers(); });
                b.appendChild(x);
            }
            tdAuth.appendChild(b);
        };
        const both = u.sso && hasOtp;
        const pwMode = window.WIKI_AUTH_MODE === 'password';
        if (u.sso && !pwMode) methodBadge('oidc', 'SSO', both ? () => { users[i] = { ...users[i], sso: false }; } : null);
        if (pwMode) {
            // The login is the address; the password itself is never seen here — only
            // whether one is set, and two ways to give the person one.
            const st = u.password?.mustChange ? 'temp' : u.password?.set ? 'set' : 'none';
            methodBadge('password', t(`admin.users.pw-state-${st}`), null);
            if (u.uid && hasOtp) {
                const row = document.createElement('div');
                row.className = 'admin-pw-actions';
                if (adminPwLinks) {
                    const link = document.createElement('button');
                    link.type = 'button';
                    link.className = 'admin-auth-add';
                    link.textContent = t('admin.users.pw-send-link');
                    link.title = t('admin.users.pw-send-link-title');
                    link.addEventListener('click', () => adminPasswordAction('admin_password_link', u));
                    row.appendChild(link);
                }
                const temp = document.createElement('button');
                temp.type = 'button';
                temp.className = 'admin-auth-add';
                temp.textContent = t('admin.users.pw-temp');
                temp.title = t('admin.users.pw-temp-title');
                temp.addEventListener('click', () => adminPasswordAction('admin_password_temp', u));
                row.appendChild(temp);
                tdAuth.appendChild(row);
            }
        }
        if (hasOtp && !pwMode) methodBadge('otp', 'OTP', both ? () => {
            const { otpEmail, ...rest } = users[i];
            users[i] = { ...rest, _dropOtp: true };
        } : null);
        // Never in the current modes: in sso+email an SSO account uses SSO only, so an email
        // code beside it would be a method that cannot be used. Kept for the shape of the row.
        if (false && u.sso && !hasOtp) {
            const add = document.createElement('button');
            add.type = 'button';
            add.className = 'admin-auth-add';
            add.textContent = t('admin.users.add-otp-method');
            add.title = t('admin.users.add-otp-method-title');
            add.addEventListener('click', () => {
                users[i] = { ...users[i], otpEmail: users[i].email || '' };
                delete users[i]._dropOtp;
                markDirty();
                renderUsers();
                document.querySelectorAll('#admin-users-table tbody tr')[i]?.querySelector('.admin-otp-input')?.focus();
            });
            tdAuth.appendChild(add);
        }

        const tdRole = document.createElement('td');
        const sel = document.createElement('select');
        sel.className = 'form-control admin-role-select';
        if (isMe) sel.title = t('admin.users.own-role');
        if (isMe) sel.disabled = true;
        ROLES.forEach(r => {
            const opt = document.createElement('option');
            opt.value = r;
            opt.textContent = r.charAt(0).toUpperCase() + r.slice(1);
            opt.selected = u.role === r;
            sel.appendChild(opt);
        });
        sel.addEventListener('change', () => {
            users[i] = { ...users[i], role: sel.value };
            markDirty();
            // Re-render spaces cell: admin role locks it to "All"
            renderUsers();
        });
        tdRole.appendChild(sel);

        const tdSpaces = makeSpacesCell(u, i);

        const tdDel = document.createElement('td');
        if (!isMe) {
            const delBtn = document.createElement('button');
            delBtn.className = 'btn btn-sm btn-danger admin-del-btn';
            delBtn.title = t('admin.users.remove');
            delBtn.innerHTML = '<svg xmlns="http://www.w3.org/2000/svg" width="12" height="12" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2.5" stroke-linecap="round" stroke-linejoin="round"><line x1="18" y1="6" x2="6" y2="18"/><line x1="6" y1="6" x2="18" y2="18"/></svg>';
            delBtn.addEventListener('click', () => { users.splice(i, 1); markDirty(); renderUsers(); });
            tdDel.appendChild(delBtn);
        }

        tr.append(tdName, tdEmail, tdAuth, tdRole, tdSpaces, tdDel);
        tbody.appendChild(tr);
    });

    table.appendChild(tbody);
    container.innerHTML = '';
    container.appendChild(table);

};

const loadUsers = async () => {
    const container = document.getElementById('admin-users-table');
    if (container) container.innerHTML = `<p class="admin-loading">${t('admin.users.loading')}</p>`;
    // Load spaces and users in parallel
    const [spacesResult, usersResult] = await Promise.all([
        api.call('list_spaces'),
        api.call('admin_get_users'),
    ]);
    allSpaces = spacesResult.data || [];
    if (usersResult.success) {
        users = usersResult.data || [];
        adminPwLinks = !!usersResult.pwLinks;
        renderUsers();
    } else {
        if (container) container.innerHTML = `<p class="admin-empty">${t('admin.users.failed')}</p>`;
    }
};

/** Show a value exactly once — the server keeps only its hash. Only the button closes it. */
const showOnce = (title, warn, value) => new Promise((resolve) => {
    const overlay = document.createElement('div');
    overlay.className = 'lightbox-overlay admin-token-once';
    overlay.innerHTML = `
        <div class="lightbox-content" style="max-width:560px;height:auto">
            <h3 style="margin:0 0 0.6rem">${escHtml(title)}</h3>
            <p class="admin-token-once-warn">${escHtml(warn)}</p>
            <div class="admin-ai-token-row">
                <input type="text" class="form-control admin-token-once-value" readonly value="${escHtml(value)}">
                <button type="button" class="btn btn-sm btn-blue admin-token-once-copy">${t('admin.ai.copy-btn')}</button>
            </div>
            <div class="lightbox-footer">
                <button type="button" class="btn btn-green admin-token-once-done">${t('admin.token.done')}</button>
            </div>
        </div>`;
    document.body.appendChild(overlay);
    const input = overlay.querySelector('.admin-token-once-value');
    input.addEventListener('focus', () => input.select());
    overlay.querySelector('.admin-token-once-copy').addEventListener('click', async () => {
        try { await navigator.clipboard.writeText(value); showToast(t('admin.users.pw-copied'), 'success'); }
        catch { input.select(); showToast(t('select.copy-failed'), 'error'); }
    });
    overlay.querySelector('.admin-token-once-done').addEventListener('click', () => { overlay.remove(); resolve(); });
    input.focus();
});

/** Send a set-password link, or make a temporary password — both for a saved account. */
const adminPasswordAction = async (action, u) => {
    if (isDirty) { showToast(t('admin.users.pw-save-first'), 'error'); return; }
    const temp = action === 'admin_password_temp';
    const ok = await confirmModal(t(temp ? 'admin.users.pw-temp-confirm' : 'admin.users.pw-link-confirm', { name: u.name || u.otpEmail }),
        { confirmLabel: t(temp ? 'admin.users.pw-temp' : 'admin.users.pw-send-link') });
    if (!ok) return;
    const res = await api.call(action, { uid: u.uid }, 'POST');
    if (!res.success) { showToast(res.message || t('admin.users.pw-failed'), 'error'); return; }
    if (temp) await showOnce(t('admin.users.pw-temp-title-once'), t('admin.users.pw-temp-warn', { name: u.name || u.otpEmail }), res.password);
    else showToast(t('admin.users.pw-link-sent', { email: u.otpEmail }), 'success');
    loadUsers();
};

const saveUsers = async () => {
    // Validate OTP users before sending
    // Every account keeps a way in: without SSO it needs a name and a code address.
    const invalid = users.filter(u => !u.sso && (!u.name?.trim() || !u.otpEmail?.trim()));
    if (invalid.length) {
        showToast(t('admin.users.otp-required'), 'error');
        // Highlight the first offending row
        document.querySelectorAll('#admin-users-table .admin-inline-input').forEach(inp => {
            inp.style.borderColor = (!inp.value.trim()) ? '#fc8181' : '';
        });
        return;
    }

    const btn = document.getElementById('admin-save-btn');
    btn.disabled = true;
    btn.textContent = t('admin.users.saving');
    // An email code removed with × is sent as an empty address, which the server reads as
    // "no OTP sign-in"; an absent field would mean "unchanged".
    const payload = users.map(({ _dropOtp, ...u }) => (_dropOtp ? { ...u, otpEmail: '' } : u));
    const result = await api.call('admin_save_users', { users: JSON.stringify(payload) }, 'POST');
    btn.textContent = t('admin.save-btn');
    if (result.success) {
        markDirty(false);
        invalidateUsers();
        showToast(t('admin.users.saved'), 'success');
    } else {
        btn.disabled = false;
        showToast(result.message || t('admin.users.save-failed'), 'error');
    }
};

// ── Requests tab ──────────────────────────────────────────────────────────────

const renderRequests = () => {
    const container = document.getElementById('admin-requests-table');
    if (!container) return;

    const countEl = document.getElementById('admin-requests-count');
    const pending = requests.filter(r => r.status === 'pending' || r.status === 'link');
    const denied  = requests.filter(r => r.status === 'denied');

    if (!requests.length) {
        container.innerHTML = `<p class="admin-empty">${t('admin.req.none')}</p>`;
        if (countEl) countEl.textContent = '';
        return;
    }
    if (countEl) countEl.textContent = `${pending.length} ${t('admin.req.pending')}, ${denied.length} ${t('admin.req.denied')}`;

    container.innerHTML = '';

    const buildRow = (r) => {
        const tr = document.createElement('tr');
        const isPending = r.status === 'pending';
        const isLink    = r.status === 'link';

        const tdName = document.createElement('td');
        tdName.className = 'admin-td-email';
        tdName.textContent = r.name || '—';

        const tdEmail = document.createElement('td');
        tdEmail.className = 'admin-td-email';
        tdEmail.textContent = r.email || '—';
        // The same address on an existing account usually means one person signing in the
        // other way. Only a hint: an address the requester typed proves nothing, so the
        // answer it offers (Link) still makes them prove the account is theirs.
        const matches = Array.isArray(r.matches) ? r.matches : [];
        if (isPending && matches.length) {
            const note = document.createElement('span');
            note.className = 'admin-req-match';
            note.textContent = t('admin.req.match', { names: matches.map(m => `${m.name} (${m.auth === 'both' ? 'SSO + OTP' : m.auth === 'otp' ? 'OTP' : 'SSO'})`).join(', ') });
            if (r.email_source === 'typed') {
                note.textContent += ' ' + t('admin.req.match-typed');
                note.classList.add('admin-req-match-typed');
            }
            tdEmail.appendChild(note);
        }
        if (isLink) {
            const note = document.createElement('span');
            note.className = 'admin-req-match';
            note.textContent = t('admin.req.link-waiting-to', { name: r.link_name || '?' });
            tdEmail.appendChild(note);
        }
        // An automatic-access rule that would admit this person at their next sign-in.
        if (isPending && r.rule) {
            tdEmail.appendChild(Object.assign(document.createElement('span'),
                { className: 'admin-req-match admin-req-rule', textContent: t('admin.req.would-admit', { n: r.rule }) }));
        }
        // What the provider sent, for writing those rules.
        if (r.claims && Object.keys(r.claims).length) {
            const det = document.createElement('details');
            det.className = 'admin-req-claims';
            det.appendChild(Object.assign(document.createElement('summary'), { textContent: t('admin.req.claims') }));
            const pre = document.createElement('pre');
            pre.textContent = Object.entries(r.claims)
                .map(([k, v]) => `${k}: ${Array.isArray(v) ? v.join(', ') : String(v)}`).join('\n');
            det.appendChild(pre);
            tdEmail.appendChild(det);
        }

        const tdDate = document.createElement('td');
        tdDate.className = 'admin-log-time';
        tdDate.textContent = r.requested_at ? new Date(r.requested_at).toLocaleString() : '—';

        const tdStatus = document.createElement('td');
        const badge = document.createElement('span');
        badge.className = `admin-log-badge ${isPending || isLink ? 'log-ok' : 'log-denied'}`;
        badge.textContent = isLink ? t('admin.req.link-waiting') : isPending ? t('admin.req.pending') : t('admin.req.denied');
        tdStatus.appendChild(badge);

        const tdActions = document.createElement('td');
        tdActions.className = 'admin-requests-actions';

        // Deny is offered while a request is pending and while a link waits for its code.
        const makeDenyBtn = () => {
            const denyBtn = document.createElement('button');
            denyBtn.className = 'btn btn-sm btn-danger';
            denyBtn.textContent = t('admin.req.deny');
            denyBtn.addEventListener('click', async () => {
                const ok = await confirmModal(t('admin.req.deny-confirm', { name: r.name || r.email }), {
                    confirmLabel: t('admin.req.deny'), dangerous: true,
                });
                if (!ok) return;
                denyBtn.disabled = true;
                const res = await api.call('admin_deny_request', { sub: r.sub }, 'POST');
                if (res.success) {
                    showToast(t('admin.req.denied-msg', { name: r.name || r.email }), 'success');
                    await loadRequests();
                } else {
                    denyBtn.disabled = false;
                    showToast(res.message || t('admin.err.deny'), 'error');
                }
            });
            return denyBtn;
        };

        if (isPending) {
            const roleWrap = document.createElement('span');
            roleWrap.className = 'admin-approve-role';
            const roleLabel = document.createElement('label');
            roleLabel.textContent = t('admin.req.role');
            const roleSel = document.createElement('select');
            roleSel.className = 'form-control admin-role-select';
            ROLES.forEach(rr => {
                const opt = document.createElement('option');
                opt.value = rr;
                opt.textContent = rr.charAt(0).toUpperCase() + rr.slice(1);
                opt.selected = rr === 'editor';
                roleSel.appendChild(opt);
            });
            roleWrap.append(roleLabel, roleSel);

            const approveBtn = document.createElement('button');
            approveBtn.className = 'btn btn-sm btn-green';
            approveBtn.textContent = t('admin.req.approve');
            approveBtn.addEventListener('click', async () => {
                if (matches.length) {
                    const ok = await confirmModal(t('admin.req.approve-dup-confirm', { name: r.name || r.email, names: matches.map(m => m.name).join(', ') }),
                        { confirmLabel: t('admin.req.approve'), cancelLabel: t('btn.cancel') });
                    if (!ok) return;
                }
                approveBtn.disabled = true;
                const res = await api.call('admin_approve_request',
                    { sub: r.sub, role: roleSel.value }, 'POST');
                if (res.success) {
                    invalidateUsers();
                    showToast(t('admin.req.approved', { name: r.name || r.email, role: roleSel.value }), 'success');
                    await loadRequests();
                    await loadUsers();
                } else {
                    approveBtn.disabled = false;
                    showToast(res.message || t('admin.err.approve'), 'error');
                }
            });

            tdActions.append(roleWrap, approveBtn);
            matches.filter(m => m.linkable).forEach(m => {
                const linkBtn = document.createElement('button');
                linkBtn.className = 'btn btn-sm btn-blue';
                linkBtn.textContent = t('admin.req.link', { name: m.name });
                linkBtn.addEventListener('click', async () => {
                    const ok = await confirmModal(t('admin.req.link-confirm', { name: r.name || r.email, account: m.name }),
                        { confirmLabel: t('admin.req.link', { name: m.name }), cancelLabel: t('btn.cancel') });
                    if (!ok) return;
                    linkBtn.disabled = true;
                    const res = await api.call('admin_link_request', { sub: r.sub, uid: m.uid }, 'POST');
                    if (res.success) {
                        showToast(t('admin.req.link-sent', { account: m.name }), 'success');
                        await loadRequests();
                    } else {
                        linkBtn.disabled = false;
                        showToast(res.message || t('admin.err.generic'), 'error');
                    }
                });
                tdActions.appendChild(linkBtn);
            });
            tdActions.appendChild(makeDenyBtn());
        } else if (isLink) {
            // Waiting for the person to enter the code; the admin can still say no.
            tdActions.appendChild(makeDenyBtn());
        } else {
            // Denied — allow re-approval
            const reApproveBtn = document.createElement('button');
            reApproveBtn.className = 'btn btn-sm btn-secondary';
            reApproveBtn.textContent = t('admin.req.reapprove');
            reApproveBtn.addEventListener('click', async () => {
                reApproveBtn.disabled = true;
                const res = await api.call('admin_approve_request',
                    { sub: r.sub, role: 'editor' }, 'POST');
                if (res.success) {
                    invalidateUsers();
                    showToast(t('admin.req.re-approved', { name: r.name || r.email }), 'success');
                    await loadRequests();
                    await loadUsers();
                } else {
                    reApproveBtn.disabled = false;
                    showToast(res.message || t('admin.err.generic'), 'error');
                }
            });
            tdActions.appendChild(reApproveBtn);
        }

        tr.append(tdName, tdEmail, tdDate, tdStatus, tdActions);
        return tr;
    };

    if (requests.length) {
        const table = document.createElement('table');
        table.className = 'admin-table';
        table.innerHTML = `<thead><tr><th>${t('admin.col.name')}</th><th>${t('admin.col.email')}</th><th>${t('admin.col.requested')}</th><th>${t('admin.col.status')}</th><th></th></tr></thead>`;
        const tbody = document.createElement('tbody');
        requests.forEach(r => tbody.appendChild(buildRow(r)));
        table.appendChild(tbody);
        container.appendChild(table);
    }
};

const loadRequests = async () => {
    const container = document.getElementById('admin-requests-table');
    if (container) container.innerHTML = `<p class="admin-loading">${t('admin.users.loading')}</p>`;
    const result = await api.call('admin_get_user_requests');
    if (result.success) {
        requests = result.data || [];
        updateRequestsBadge();
        renderRequests();
        setKnownClaims(requests.flatMap(r => Object.keys(r.claims || {})));
        // Once per opening: a later reload of the list must not throw away unsaved rules.
        if (!provLoaded) { provLoaded = true; loadProvisioning(() => loadRequests()); }
    } else {
        if (container) container.innerHTML = `<p class="admin-empty">${t('admin.users.failed')}</p>`;
    }
};

// ── Log tab ───────────────────────────────────────────────────────────────────

const EVENT_CLASS = {
    LOGIN_OK:          'log-ok',
    LOGIN_DENIED:      'log-denied',
    LOGIN_ERROR:       'log-error',
    LOGOUT:            'log-logout',
    ACCESS_REQUESTED:  'log-ok',
    USER_APPROVED:     'log-ok',
    USER_DENIED:       'log-denied',
};

const renderLogEntries = (entries) => {
    const container = document.getElementById('admin-log-entries');
    const countEl   = document.getElementById('admin-log-count');
    const suffix = entries.length === 1 ? t('admin.logs.entry') : t('admin.logs.entries');
    if (countEl) countEl.textContent = t('admin.logs.count', { n: entries.length, suffix });

    if (!entries.length) {
        container.innerHTML = `<p class="admin-empty">${t('admin.logs.no-entries')}</p>`;
        return;
    }

    const table = document.createElement('table');
    table.className = 'admin-log-table';
    table.innerHTML = `<thead><tr><th>${t('admin.col.time')}</th><th>${t('admin.col.event')}</th><th>${t('admin.col.source')}</th><th>${t('admin.col.name')}</th><th>${t('admin.col.ip')}</th><th>${t('admin.col.detail')}</th></tr></thead>`;
    const tbody = document.createElement('tbody');

    entries.forEach(e => {
        const tr = document.createElement('tr');
        const cls    = EVENT_CLASS[e.event] || 'log-unknown';
        const source = e.sub  ? e.sub.split('|')[0]  : '-';
        const name   = e.name || '-';
        const detail = e.detail && e.detail !== '-'
            ? `<span class="admin-log-detail" title="${e.detail.replace(/"/g, '&quot;')}">…</span>` : '';
        tr.innerHTML = `
            <td class="admin-log-time">${e.time}</td>
            <td><span class="admin-log-badge ${cls}">${e.event}</span></td>
            <td class="admin-log-source">${source}</td>
            <td class="admin-log-name">${name}</td>
            <td class="admin-log-ip">${e.ip}</td>
            <td>${detail}</td>`;
        const detailEl = tr.querySelector('.admin-log-detail');
        if (detailEl) detailEl.addEventListener('click', () => alert(e.detail));
        tbody.appendChild(tr);
    });

    table.appendChild(tbody);
    container.innerHTML = '';
    container.appendChild(table);
};

const loadLogContent = async (filename) => {
    if (!filename) return;
    const container = document.getElementById('admin-log-entries');
    container.innerHTML = `<p class="admin-loading">${t('admin.logs.loading')}</p>`;
    const result = await api.call('admin_get_log_content', { file: filename });
    if (result.success) {
        renderLogEntries(result.data);
    } else {
        container.innerHTML = `<p class="admin-empty">${t('admin.diag.failed', { error: result.message || '' })}</p>`;
    }
};

const loadLogFiles = async () => {
    const select  = document.getElementById('admin-log-date');
    const entries = document.getElementById('admin-log-entries');
    select.innerHTML = `<option value="">${t('admin.logs.loading')}</option>`;
    if (entries) entries.innerHTML = '';

    const result = await api.call('admin_get_logs');
    if (!result.success || !result.data.length) {
        select.innerHTML = `<option value="">${t('admin.logs.no-files')}</option>`;
        if (entries) entries.innerHTML = `<p class="admin-empty">${t('admin.logs.none')}</p>`;
        return;
    }

    select.innerHTML = result.data.map(f =>
        `<option value="${f.file}">${f.date}</option>`
    ).join('');
    loadLogContent(result.data[0].file);
};

// ── Diagnostics tab ───────────────────────────────────────────────────────────

const renderDiagLog = (outputId, result) => {
    const el = document.getElementById(outputId);
    if (!el) return;
    if (!result.configured) {
        el.innerHTML = `<p class="admin-diag-hint">${t('admin.diag.not-configured', { hint: result.hint })}</p>`;
        return;
    }
    if (result.message) {
        el.innerHTML = `<p class="admin-empty">${result.message}</p>`;
        return;
    }
    if (!result.lines.length) {
        el.innerHTML = `<p class="admin-empty">${t('admin.diag.empty')}</p>`;
        return;
    }
    const pre = document.createElement('pre');
    pre.className = 'admin-diag-pre';
    pre.textContent = result.lines.join('\n');
    el.innerHTML = '';
    el.appendChild(pre);
    pre.scrollTop = pre.scrollHeight;
};

const loadDiagLog = async (type, outputId) => {
    const el = document.getElementById(outputId);
    if (el) el.innerHTML = `<p class="admin-loading">${t('admin.diag.loading')}</p>`;
    const result = await api.call('admin_get_diag_log', { type });
    if (result.success) {
        renderDiagLog(outputId, result);
    } else {
        if (el) el.innerHTML = `<p class="admin-empty">${t('admin.diag.failed', { error: result.message || '' })}</p>`;
    }
};

// ── Wiki Info ────────────────────────────────────────────────────────────────
//
// What every component here actually is, which is not answerable from the source tree
// alone: three of the four CDN libraries float (marked and vanilla-jsoneditor unpinned,
// mermaid inside major 11), so the version an install runs is whatever jsdelivr served
// that browser, changing with no release. The Mercure hub is the same problem from the
// other side — the image pins one version and a bare-metal install has whatever was last
// installed there, which is exactly the mismatch that makes realtime fail silently.
//
// So the pane has two halves by necessity rather than tidiness: the server reports what
// it can see, and the browser reports what *it* loaded.
const _siRow = (label, value, note = '') =>
    `<tr><td>${escHtml(label)}</td><td><code>${escHtml(value || '—')}</code>`
    + (note ? ` <span class="admin-si-note">${escHtml(note)}</span>` : '') + `</td></tr>`;

const loadSystemInfo = async () => {
    const body = document.getElementById('admin-sysinfo-body');
    if (!body) return;
    body.innerHTML = `<p class="form-hint">${t('admin.si.loading')}</p>`;
    const res = await api.call('admin_system_info');
    if (!res.success) {
        body.innerHTML = `<p class="form-hint">${escHtml(res.message || t('admin.si.failed'))}</p>`;
        return;
    }

    const { cdnVersions } = await import('../core/versions.js');
    const libs = cdnVersions().map(l => {
        // Three states, and they are genuinely different: not loaded on this page, loaded
        // but exposing no version (marked's build has no version field at all), or a real
        // version to compare against the pin.
        const got = !l.loaded ? t('admin.si.not-loaded')
                  : (l.version || t('admin.si.no-version'));
        return `<tr><td>${escHtml(l.label)}</td><td><code>${escHtml(got)}</code>`
             + ` <span class="admin-si-note">${escHtml(t('admin.si.pin', { pin: l.pin }))} · ${escHtml(l.where)}</span></td></tr>`;
    }).join('');

    const exts = res.ext.map(e =>
        `<tr><td>${escHtml(e.name)}</td><td><code>${e.loaded ? t('admin.si.present') : t('admin.si.missing')}</code>`
        + ` <span class="admin-si-note">${escHtml(e.why)}</span></td></tr>`).join('');

    const composer = (res.composer || []).map(p => _siRow(p.name, p.version)).join('')
        || `<tr><td colspan="2"><span class="admin-si-note">${escHtml(t('admin.si.no-composer'))}</span></td></tr>`;

    body.innerHTML = `
        <div class="admin-si-section">
            <h4>${t('admin.si.wiki')}</h4>
            <table class="admin-si-table">
                ${_siRow(t('admin.si.version'), res.wiki)}
                ${_siRow('PHP', res.php)}
                ${_siRow(t('admin.si.webserver'), res.server)}
                ${_siRow('SQLite', res.sqlite)}
                ${_siRow(t('admin.si.search'), res.search)}
                ${_siRow(t('admin.si.auth'), res.auth)}
                ${_siRow('Mercure', res.mercure || t('admin.si.hub-unknown'),
                         res.realtime ? '' : t('admin.si.rt-off'))}
            </table>
        </div>
        <div class="admin-si-section">
            <h4>${t('admin.si.browser')}</h4>
            <p class="form-hint">${t('admin.si.browser-hint')}</p>
            <table class="admin-si-table">${libs}</table>
        </div>
        <div class="admin-si-section">
            <h4>${t('admin.si.php-ext')}</h4>
            <table class="admin-si-table">${exts}</table>
        </div>
        <div class="admin-si-section">
            <h4>${t('admin.si.composer')}</h4>
            <table class="admin-si-table">${composer}</table>
        </div>`;
};

// ── Mercure / realtime status ────────────────────────────────────────────────
// "Is it working?" is genuinely hard to see from outside: publishing is fire-and-forget by
// design (a save must not fail because a hint could not be delivered), so a broken hub is
// silent and every module quietly falls back to its slow poll. This pane asks the three
// questions separately, because they fail for different reasons and one verdict would hide
// which: can PHP publish, does the browser's path to the hub resolve, and does an event
// actually arrive here.
const currentUid = () => Number(document.body.dataset.userUid || 0);

// curl's error strings carry no trailing punctuation ("Connection refused"), so a
// message that continues after one reads as a run-on. Fixed here rather than in nine
// translations, since the sentence that follows differs per locale but the gap does not.
const _rtErr = (e) => {
    const s = String(e ?? '').trim();
    return s && !/[.!?]$/.test(s) ? s + '.' : s;
};

// `endpoint` is the URL the check actually used, shown verbatim under the detail. Not
// folded into the translated sentences: it is a technical value, and the absolute form is
// derived (scheme + host + path) so it appears nowhere else — the Configuration table
// below lists MERCURE_PUBLIC_URL, which is often just a path.
const _rtRow = (label, state, detail, endpoint) => {
    const cls = state === 'ok' ? 'admin-rt-ok' : state === 'warn' ? 'admin-rt-warn' : 'admin-rt-bad';
    return `<tr><td>${escHtml(label)}</td>
        <td class="${cls}" style="white-space:nowrap">● ${escHtml(
            state === 'ok' ? t('admin.rt.ok') : state === 'warn' ? t('admin.rt.warn') : t('admin.rt.bad'))}</td>
        <td class="admin-rt-detail">${escHtml(detail ?? '')}${
            endpoint ? `<div class="admin-rt-endpoint"><code>${escHtml(endpoint)}</code></div>` : ''}</td></tr>`;
};

const loadRealtimeStatus = async () => {
    const box = document.getElementById('admin-rt-body');
    if (!box) return;
    box.innerHTML = `<p class="admin-loading">${t('admin.diag.loading')}</p>`;
    const res = await api.call('admin_realtime_status');
    if (!res.success) {
        box.innerHTML = `<p class="admin-empty">${escHtml(res.message || t('admin.rt.failed'))}</p>`;
        return;
    }
    const d = res.data || {};
    const c = d.config || {}, pub = d.publish || {}, sub = d.subscribe || {};

    // Off is a state, not a fault: realtime is opt-in and the wiki is fully functional
    // without it, so say so plainly instead of showing a wall of red.
    if (!c.enabled) {
        const why = !c.flag ? t('admin.rt.off-flag') : !c.key_set ? t('admin.rt.off-key') : '';
        box.innerHTML = `<div class="admin-rt-verdict admin-rt-warn">${t('admin.rt.disabled')}</div>
            <p class="form-hint">${escHtml(why)}</p>
            <p class="form-hint">${t('admin.rt.off-hint')}</p>`;
        return;
    }

    const rows = [
        // A 401/403 is called out separately because it has one overwhelmingly likely
        // cause and a generic "the hub refused" sends the reader looking at the network.
        // The wiki signs Mercure 1.0 access tokens; a 0.x hub rejects every one of them,
        // and so does a 1.0 hub whose issuer, resource identifier or cookie name differs.
        _rtRow(t('admin.rt.row-publish'),
               pub.ok ? 'ok' : 'bad',
               pub.ok ? t('admin.rt.publish-ok', { ms: pub.ms })
                      : (pub.code === 401 || pub.code === 403)
                        ? t('admin.rt.publish-401', { code: pub.code })
                        : t('admin.rt.publish-bad', { code: pub.code || '-', error: _rtErr(pub.error || pub.reason) })),
        // hub_unverified is a warning, not a failure: a hub did answer, so browsers can
        // subscribe — it is this server's own TLS verification that could not confirm it.
        _rtRow(t('admin.rt.row-subscribe'),
               sub.reason === 'hub' ? 'ok' : sub.reason === 'hub_unverified' ? 'warn' : 'bad',
               sub.reason === 'hub' ? t('admin.rt.sub-ok', { code: sub.code })
                   : sub.reason === 'hub_unverified'
                       ? t('admin.rt.sub-unverified', { code: sub.code, error: _rtErr(sub.error) })
                   : sub.reason === 'not_hub' ? t('admin.rt.sub-not-hub', { code: sub.code })
                   : t('admin.rt.sub-unreachable', { error: _rtErr(sub.error) }),
               sub.url),
        _rtRow(t('admin.rt.row-browser'),
               isLive() ? 'ok' : 'warn',
               isLive() ? t('admin.rt.browser-ok') : t('admin.rt.browser-poll')),
    ];

    box.innerHTML = `
        <table class="admin-table admin-rt-table"><tbody>${rows.join('')}</tbody></table>
        <div class="admin-diag-section">
            <div class="admin-diag-header">
                <strong>${t('admin.rt.roundtrip')}</strong>
                <button id="admin-rt-test-btn" class="btn btn-sm btn-secondary">${t('admin.rt.test-btn')}</button>
            </div>
            <p class="form-hint">${t('admin.rt.roundtrip-hint')}</p>
            <div id="admin-rt-test-out" class="admin-rt-detail"></div>
        </div>
        <div class="admin-diag-section">
            <strong>${t('admin.rt.config')}</strong>
            <table class="admin-table admin-rt-table"><tbody>
                <tr><td>MERCURE_INTERNAL_URL</td><td colspan="2"><code>${escHtml(c.internal_url || '—')}</code></td></tr>
                <tr><td>MERCURE_PUBLIC_URL</td><td colspan="2"><code>${escHtml(c.public_url || '—')}</code></td></tr>
                <tr><td>MERCURE_JWT_KEY</td><td colspan="2">${c.key_set ? t('admin.rt.key-set') : t('admin.rt.key-missing')}</td></tr>
                <tr><td>MERCURE_ISSUER</td><td colspan="2"><code>${escHtml(c.issuer || '—')}</code></td></tr>
                <tr><td>MERCURE_RESOURCE_ID</td><td colspan="2"><code>${escHtml(c.resource_id || '—')}</code></td></tr>
                <tr><td>MERCURE_COOKIE_NAME</td><td colspan="2"><code>${escHtml(c.cookie_name || '—')}</code></td></tr>
                <tr><td>REALTIME_TICKET_TTL</td><td colspan="2"><code>${escHtml(String(c.ticket_ttl ?? ''))}s</code></td></tr>
                <tr><td>${t('admin.rt.topic')}</td><td colspan="2"><code>${escHtml(d.topic || '')}</code></td></tr>
            </tbody></table>
        </div>`;

    document.getElementById('admin-rt-test-btn')?.addEventListener('click', () => runRealtimeRoundTrip());
};

// Publish to this admin's own diagnostic topic and wait for the browser to receive it.
// The subscription is the one the app already holds, so a pass means the real channel
// works — not a special-cased one built for the test.
//
// Two things this got wrong first time round, both worth keeping written down:
//   - **Subscribe before publishing.** Mercure has no replay, so an update sent before the
//     handler exists is simply gone. Registering the handler is synchronous and the stream
//     is already open, so ordering it this way removes the race rather than papering over
//     it with a second publish.
//   - **There is no payload to match.** modules/realtime delivers a *hint* — `fire()` calls
//     handlers with no arguments, because an event says "topic X changed, re-read it" and
//     never carries content. Waiting for a nonce therefore discarded every event that did
//     arrive. The arrival *is* the signal: this topic is `wiki/user/<uid>/diag`, nothing
//     else publishes to it, and no other account's token can even subscribe to it.
const runRealtimeRoundTrip = async () => {
    const out = document.getElementById('admin-rt-test-out');
    const btn = document.getElementById('admin-rt-test-btn');
    if (!out) return;
    if (btn) btn.disabled = true;
    out.innerHTML = `<span class="admin-loading">${t('admin.rt.test-waiting')}</span>`;

    let settled = false;
    let stop = null;
    let timer = null;
    const started = Date.now();
    const finish = (html) => {
        if (settled) return;
        settled = true;
        if (timer) clearTimeout(timer);
        if (stop) stop();
        if (btn) btn.disabled = false;
        out.innerHTML = html;
    };

    stop = subscribe(rtTopic.diag(currentUid()), () => {
        finish(`<span class="admin-rt-ok">${escHtml(t('admin.rt.test-ok', { ms: Date.now() - started }))}</span>`);
    });
    timer = setTimeout(() => finish(`<span class="admin-rt-bad">${escHtml(t('admin.rt.test-timeout'))}</span>`), 8000);

    const res = await api.call('admin_realtime_test', {}, 'POST');
    const pub = res?.data?.publish || {};
    if (!res.success || !pub.ok) {
        finish(`<span class="admin-rt-bad">${escHtml(t('admin.rt.test-nopublish',
            { code: pub.code || '-', error: _rtErr(pub.error || pub.reason) }))}</span>`);
    }
};

const loadDiagnostics = () => {
    loadDiagLog('php',          'admin-diag-php-output');
    loadDiagLog('nginx_error',  'admin-diag-nginx-error-output');
    loadDiagLog('nginx_access', 'admin-diag-nginx-access-output');
};

const loadErrorLogFiles = async () => {
    const sel = document.getElementById('admin-diag-error-log-select');
    const out = document.getElementById('admin-diag-error-log-output');
    if (!sel || !out) return;
    const result = await api.call('admin_get_error_logs');
    if (!result.success) { out.innerHTML = `<p class="admin-empty">${t('admin.errlog.failed')}</p>`; return; }
    sel.innerHTML = '';
    if (!result.data.length) {
        sel.innerHTML = `<option value="">${t('admin.errlog.no-files')}</option>`;
        out.innerHTML = `<p class="admin-empty">${t('admin.errlog.none')}</p>`;
        return;
    }
    result.data.forEach(f => {
        const opt = document.createElement('option');
        opt.value = f.file;
        opt.textContent = f.date;
        sel.appendChild(opt);
    });
    loadErrorLogContent(result.data[0].file);
};

const loadErrorLogContent = async (filename) => {
    const out = document.getElementById('admin-diag-error-log-output');
    if (!out) return;
    out.innerHTML = `<p class="admin-loading">${t('admin.diag.loading')}</p>`;
    const result = await api.call('admin_get_error_log_content', { file: filename });
    if (!result.success) { out.innerHTML = `<p class="admin-empty">${t('admin.diag.failed', { error: result.message || '' })}</p>`; return; }
    if (!result.data.length) { out.innerHTML = `<p class="admin-empty">${t('admin.errlog.no-entries')}</p>`; return; }
    const table = document.createElement('table');
    table.className = 'admin-table';
    table.innerHTML = `<thead><tr><th>${t('admin.col.time')}</th><th>${t('admin.col.page')}</th><th>${t('admin.col.actor')}</th><th>${t('admin.col.ip')}</th><th>${t('admin.col.message')}</th></tr></thead>`;
    const tbody = document.createElement('tbody');
    result.data.forEach(e => {
        const tr = document.createElement('tr');
        // Escaped: the lines come from browsers (any signed-in user's client errors) and from
        // email providers' refusals — outside text, never markup in an administrator's panel.
        tr.innerHTML = `<td style="white-space:nowrap">${escHtml(e.time)}</td><td>${escHtml(e.page)}</td><td>${escHtml(e.actor)}</td><td>${escHtml(e.ip)}</td><td>${escHtml(e.message)}</td>`;
        tbody.appendChild(tr);
    });
    table.appendChild(tbody);
    out.innerHTML = '';
    out.appendChild(table);
};

// ── AI Agent Instructions lightbox ────────────────────────────────────────────

// ── Service tokens: shown once ──────────────────────────────────────────────
// The server keeps only a hash of a token, so the full token exists in exactly one
// response — the one that created or regenerated it. revealedTokens holds it for the rest
// of this page's life, so the instructions dialog can fill it in without asking the server
// (which cannot know it any more). Never persisted: a reload forgets it.
const revealedTokens = new Map();

const showNewToken = (token, name) => new Promise((resolve) => {
    const overlay = document.createElement('div');
    overlay.className = 'lightbox-overlay admin-token-once';
    overlay.innerHTML = `
        <div class="lightbox-content" style="max-width:560px;height:auto">
            <h3 style="margin:0 0 0.6rem">${t('admin.token.title')}</h3>
            <p class="admin-token-once-warn">${escHtml(t('admin.token.warn', { name }))}</p>
            <div class="admin-ai-token-row">
                <input type="text" class="form-control admin-token-once-value" readonly value="${escHtml(token)}">
                <button type="button" class="btn btn-sm btn-blue admin-token-once-copy">${t('admin.ai.copy-btn')}</button>
            </div>
            <p class="admin-ai-token-hint">${escHtml(t('admin.token.usage'))}</p>
            <div class="lightbox-footer">
                <button type="button" class="btn btn-green admin-token-once-done">${t('admin.token.done')}</button>
            </div>
        </div>`;
    document.body.appendChild(overlay);
    const input = overlay.querySelector('.admin-token-once-value');
    input.addEventListener('focus', () => input.select());
    overlay.querySelector('.admin-token-once-copy').addEventListener('click', async () => {
        try { await navigator.clipboard.writeText(token); showToast(t('admin.ai.token-copied'), 'success'); }
        catch { input.select(); showToast(t('select.copy-failed'), 'error'); }
    });
    // Only the button closes it — a stray click outside must not throw the token away.
    overlay.querySelector('.admin-token-once-done').addEventListener('click', () => { overlay.remove(); resolve(); });
    input.focus();
});

/**
 * The API Agent Instructions for one account — an AI user's or an API account's. `uid`
 * makes them that account's (name, kind, role, Spaces); `token` is substituted only when it
 * was shown in this session, since the server keeps nothing but its hash.
 */
const showAgentInstructions = async (token, uid) => {
    const lightbox  = document.getElementById('agent-instructions-lightbox');
    const textarea  = document.getElementById('agent-instructions-text');
    const copyBtn   = document.getElementById('agent-instructions-copy-btn');
    const closeBtn  = document.getElementById('agent-instructions-close-btn');
    if (!lightbox || !textarea) return;

    textarea.value = t('admin.ai.agent-instructions-loading');
    lightbox.classList.remove('hidden');

    // The token is not sent: it would land in access logs, and the server could not fill it
    // in anyway. It answers with a placeholder, replaced here when the token is known.
    const result = await api.call('api_agent_instructions', uid ? { uid: String(uid) } : {});
    if (result.success) {
        textarea.value = token ? result.instructions.split('YOUR_TOKEN_HERE').join(token) : result.instructions;
    } else {
        textarea.value = result.message || t('admin.ai.instructions-failed');
    }

    const close = () => lightbox.classList.add('hidden');
    closeBtn.onclick = close;
    lightbox.onclick = (e) => { if (e.target === lightbox) close(); };

    copyBtn.onclick = async () => {
        try {
            await navigator.clipboard.writeText(textarea.value);
            const orig = copyBtn.textContent;
            copyBtn.textContent = t('admin.ai.agent-instructions-copied');
            setTimeout(() => { copyBtn.textContent = orig; }, 2000);
        } catch {
            textarea.select();
            document.execCommand('copy');
        }
    };
};

/**
 * What the wiki itself tells this AI user, before its own system prompt.
 *
 * The counterpart to the API-agent box next to it: that one is for an outside agent
 * holding this user's token, this one is what the wiki injects on every request it makes
 * on the user's behalf. Assembled server-side by the same functions the live chat and
 * job paths call, so it cannot drift from what is actually sent.
 */
const showBuiltinInstructions = async () => {
    document.getElementById('builtin-instructions-lightbox')?.remove();
    // The Learning setting currently in the form, not the saved one: the preview is
    // read while deciding, and the memory block is part of what this AI gets told.
    const res = await api.call('admin_ai_builtin_instructions',
                               { memory: document.getElementById('ai-f-memory')?.value || '',
                                 skills: document.getElementById('ai-f-skills')?.value || '' });
    if (!res.success) { showToast(res.message || t('admin.ai.instructions-failed'), 'error'); return; }

    const el = (tag, cls, text) => {
        const n = document.createElement(tag);
        if (cls) n.className = cls;
        if (text !== undefined) n.textContent = text;
        return n;
    };
    const overlay = el('div', 'lightbox-overlay');
    overlay.id = 'builtin-instructions-lightbox';
    const box = el('div', 'lightbox-content builtin-instructions-content');
    box.appendChild(el('h3', '', t('admin.ai.builtin-title')));
    box.appendChild(el('p', 'space-settings-hint', t('admin.ai.builtin-hint', { space: res.space })));

    const section = (label, body) => {
        box.appendChild(el('h4', 'space-settings-title', label));
        const ta = el('textarea', 'agent-instructions-textarea');
        ta.readOnly = true;
        ta.value = body;
        ta.rows = 8;
        box.appendChild(ta);
    };
    section(t('admin.ai.builtin-chat'), res.chat);
    section(t('admin.ai.builtin-job'), res.job);
    section(t('admin.ai.builtin-tools', { n: res.tools.length }),
            res.tools.map(x => `${x.name}\n    ${x.description}`).join('\n\n'));

    const footer = el('div', 'lightbox-footer');
    const close = () => overlay.remove();
    const closeBtn = el('button', 'btn btn-secondary', t('btn.close'));
    closeBtn.onclick = close;
    footer.appendChild(closeBtn);
    box.appendChild(footer);
    overlay.appendChild(box);
    overlay.onclick = (e) => { if (e.target === overlay) close(); };
    document.body.appendChild(overlay);
};

// ── AI Users tab ──────────────────────────────────────────────────────────────

// The vendored avatar ids (avatars/avatars.json), delivered with the AI user list.
let aiAvatarIds = [];
// The wiki's own tools ({name, write}), delivered with the AI user list (US-0025).
let aiWikiTools = [];


const renderAiUserList = () => {
    const container = document.getElementById('admin-ai-list');
    if (!container) return;
    // The footer "add" button belongs to the list state, so it is restored here rather
    // than by each path that leaves a form. Otherwise leaving a tab with a form open
    // (switchTab re-renders the list but never touched the button) stranded it hidden
    // until a full page reload. Set before the empty-list early return below.
    document.getElementById('admin-ai-add-btn')?.classList.remove('hidden');

    if (!aiUsers.length) {
        container.innerHTML = `<p class="admin-empty">${t('admin.ai.none')}</p>`;
        return;
    }

    const table = document.createElement('table');
    table.className = 'admin-table';
    table.innerHTML = `<thead><tr><th></th><th>${t('admin.ai.name')}</th><th>${t('admin.ai.role')}</th><th>${t('admin.col.spaces')}</th><th>${t('admin.ai.model')}</th><th>${t('admin.ai.connection')}</th><th>${t('admin.ai.usage-today')}</th><th></th></tr></thead>`;
    const tbody = document.createElement('tbody');

    aiUsers.forEach(u => {
        const tr = document.createElement('tr');
        const cfg = u.ai_config || {};
        if (u.disabled) tr.className = 'ai-row-off';

        // On/off from the row, the same switch Workflows use. Switching off stops every way
        // this AI is run or reached (see wiki_ai_disabled) and keeps its settings and token.
        const tdOn = document.createElement('td');
        tdOn.innerHTML = `<label class="toggle-switch" title="${escHtml(t('admin.ai.toggle-title'))}">
            <input type="checkbox" class="ai-toggle" ${u.disabled ? '' : 'checked'}>
            <span class="toggle-switch-track"></span><span class="toggle-switch-thumb"></span></label>`;
        tdOn.querySelector('.ai-toggle').addEventListener('change', async (e) => {
            const on = e.target.checked;
            e.target.disabled = true;
            const res = await api.call('admin_toggle_ai_user', { uid: String(u.uid), enabled: on ? '1' : '0' }, 'POST');
            e.target.disabled = false;
            if (!res.success) {
                e.target.checked = !on;
                showToast(res.message || t('admin.ai.toggle-failed'), 'error');
                return;
            }
            u.disabled = !on;
            tr.classList.toggle('ai-row-off', !on);
            invalidateUsers();   // the # type-ahead and chat focus read this list
            showToast(t(on ? 'admin.ai.switched-on' : 'admin.ai.switched-off', { name: u.name }), 'success');
        });

        const tdName = document.createElement('td');
        tdName.className = 'admin-td-name';
        tdName.innerHTML = avatarCircleHtml(cfg.avatar || '', icons.robot)
            + escHtml(u.name) + ' <span class="admin-ai-badge">AI</span>';

        const tdRole = document.createElement('td');
        tdRole.textContent = u.role || 'editor';

        const tdSpaces = document.createElement('td');
        tdSpaces.className = 'admin-spaces-all';
        tdSpaces.textContent = spacesLabel(u.spaces ?? null);

        const tdModel = document.createElement('td');
        tdModel.className = 'admin-log-source';
        tdModel.textContent = cfg.model || '—';

        // The connection's name, not its URL: the name is what the LLM Providers tab
        // lists, so it is what an admin looks for there. A missing one says so.
        const tdUrl = document.createElement('td');
        tdUrl.className = 'admin-td-email';
        tdUrl.textContent = cfg.connection_missing ? t('admin.ai.connection-missing')
            : (cfg.connection_name || t('admin.ai.connection-none'));
        tdUrl.title = cfg.api_url || '';

        // Tokens used today (input + output), against this AI's own daily limit when it has one.
        const tdUsage = document.createElement('td');
        tdUsage.className = 'admin-ai-usage';
        const used = Number(u.usage_today || 0), lim = Number(cfg.daily_token_limit || 0);
        tdUsage.textContent = lim ? `${fmtTokens(used)} / ${fmtTokens(lim)}` : fmtTokens(used);
        if (lim && used >= lim) tdUsage.classList.add('admin-ai-usage-over');

        const tdActions = document.createElement('td');
        tdActions.style.cssText = 'white-space:nowrap;display:flex;gap:4px;align-items:center;';

        const editBtn = document.createElement('button');
        editBtn.className = 'btn btn-sm btn-secondary';
        editBtn.textContent = t('admin.btn.edit');
        editBtn.addEventListener('click', () => openAiUserForm(u));

        const delBtn = document.createElement('button');
        delBtn.className = 'btn btn-sm btn-danger admin-del-btn';
        delBtn.title = t('admin.ai.delete-title');
        delBtn.innerHTML = '<svg xmlns="http://www.w3.org/2000/svg" width="12" height="12" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2.5" stroke-linecap="round" stroke-linejoin="round"><line x1="18" y1="6" x2="6" y2="18"/><line x1="6" y1="6" x2="18" y2="18"/></svg>';
        delBtn.addEventListener('click', () => deleteAiUser(u));

        tdActions.append(editBtn, delBtn);
        tr.append(tdOn, tdName, tdRole, tdSpaces, tdModel, tdUrl, tdUsage, tdActions);
        tbody.appendChild(tr);
    });

    table.appendChild(tbody);
    container.innerHTML = '';
    container.append(renderAiLimitBar(), table);
};

// ── The wiki-wide daily token limit (ai_usage.php) ──────────────────────────────
// Above the AI user list: the limit for all AI users together, and today's total. Each AI
// user's own limit is on its form. A limit stops new runs, never one that has started.
let aiLimit = { limit: 0, used_today: 0 };
// "Pause all AI users" (US-0027): null, or {at, by, by_uid}. On this bar because it is
// wiki-wide, like the limit; the banner (modules/ai_pause) is what every page shows.
let aiPause = null;
// Resumed from the banner while this panel is open: keep the switch in step.
document.addEventListener('wiki:ai-pause', (e) => {
    aiPause = e.detail?.paused || null;
    const cb = document.getElementById('admin-ai-pause');
    if (cb) { cb.checked = !!aiPause; cb.closest('.admin-ai-pause-row')?.classList.toggle('is-paused', !!aiPause); }
});
const fmtTokens = (n) => new Intl.NumberFormat().format(Number(n) || 0);
const renderAiLimitBar = () => {
    const bar = document.createElement('div');
    bar.className = 'admin-ai-limit-bar';
    bar.innerHTML = `<div class="admin-ai-pause-row${aiPause ? ' is-paused' : ''}">
            <input type="checkbox" id="admin-ai-pause" class="space-settings-switch" ${aiPause ? 'checked' : ''}>
            <label for="admin-ai-pause">${escHtml(t('admin.ai.pause-label'))}</label>
            <span class="form-hint" style="margin:0">${escHtml(t('admin.ai.pause-hint'))}</span>
        </div>
        <label for="admin-ai-limit">${escHtml(t('admin.ai.daily-limit-wiki'))}</label>
        <input type="number" id="admin-ai-limit" class="form-control" min="0" step="1000" value="${Number(aiLimit.limit) || 0}">
        <button type="button" class="btn btn-sm btn-blue" id="admin-ai-limit-save">${escHtml(t('btn.save'))}</button>
        <span class="form-hint" id="admin-ai-limit-used">${escHtml(t('admin.ai.daily-limit-used', { used: fmtTokens(aiLimit.used_today) }))}</span>
        <p class="form-hint" style="flex-basis:100%;margin:0">${escHtml(t('admin.ai.daily-limit-hint'))}</p>`;
    const pauseCb = bar.querySelector('#admin-ai-pause');
    pauseCb.addEventListener('change', async () => {
        const on = pauseCb.checked;
        // Asked first when pausing — it stops runs in progress. Resuming needs no question.
        if (on && !(await confirmModal(t('admin.ai.pause-confirm-title'), {
            message: t('admin.ai.pause-confirm'), confirmLabel: t('admin.ai.pause-confirm-btn'), dangerous: true,
        }))) { pauseCb.checked = false; return; }
        pauseCb.disabled = true;
        const res = await api.call('admin_ai_pause', { paused: on ? '1' : '0' }, 'POST');
        pauseCb.disabled = false;
        if (!res.success) { pauseCb.checked = !on; showToast(res.message || t('admin.ai.pause-failed'), 'error'); return; }
        aiPause = res.paused || null;
        pauseCb.checked = !!aiPause;
        bar.querySelector('.admin-ai-pause-row').classList.toggle('is-paused', !!aiPause);
        showToast(t(aiPause ? 'admin.ai.paused-toast' : 'admin.ai.resumed-toast'), 'success');
        document.dispatchEvent(new CustomEvent('wiki:ai-pause', { detail: { paused: aiPause } }));
    });
    bar.querySelector('#admin-ai-limit-save').addEventListener('click', async () => {
        const v = Math.max(0, parseInt(bar.querySelector('#admin-ai-limit').value || '0', 10) || 0);
        const res = await api.call('admin_ai_usage_settings', { limit: String(v) }, 'POST');
        if (!res.success) { showToast(res.message || t('admin.ai.daily-limit-failed'), 'error'); return; }
        aiLimit = { limit: res.limit, used_today: res.used_today };
        showToast(res.limit ? t('admin.ai.daily-limit-saved', { limit: fmtTokens(res.limit) }) : t('admin.ai.daily-limit-off'), 'success');
    });
    return bar;
};

const loadAiUsers = async () => {
    const container = document.getElementById('admin-ai-list');
    if (container) container.innerHTML = `<p class="admin-loading">${t('admin.users.loading')}</p>`;
    const [result, lim, pause] = await Promise.all([api.call('admin_get_ai_users'), api.call('admin_ai_usage_settings'),
        api.call('admin_ai_pause')]);
    if (lim.success) aiLimit = { limit: lim.limit, used_today: lim.used_today };
    if (pause.success) aiPause = pause.paused || null;
    if (result.success) {
        // By name, as people read a list: case- and accent-insensitive, numbers in order
        // ("Bot 2" before "Bot 10"). users.json keeps creation order.
        aiUsers = (result.data || []).slice().sort((a, b) =>
            String(a.name || '').localeCompare(String(b.name || ''), undefined, { sensitivity: 'base', numeric: true }));
        aiAvatarIds = result.avatars || [];
        aiWikiTools = result.wiki_tools || [];
        renderAiUserList();
    } else {
        if (container) container.innerHTML = `<p class="admin-empty">${t('admin.users.failed')}</p>`;
    }
};

let _llmProviders = null;
const getLlmProviders = async () => {
    if (_llmProviders) return _llmProviders;
    const res = await api.call('get_llm_providers');
    _llmProviders = (res.success && res.data && res.data.length) ? res.data
        : [{ id: 'openai', label: 'OpenAI / compatible', default_url: 'https://api.openai.com/v1/chat/completions' }];
    return _llmProviders;
};

// The AI user form's tabs, in order (admin.ai.tab-<key>). The last one shown is kept while
// moving between AI users, so one setting can be compared across several; a new AI user
// always starts on General.
const AI_FORM_TABS = ['general', 'instructions', 'model', 'tools', 'limits'];
let aiFormTab = 'general';

/** Show one tab of the AI user form. */
const showAiFormTab = (key) => {
    if (!AI_FORM_TABS.includes(key)) key = 'general';
    aiFormTab = key;
    document.querySelectorAll('.admin-ai-form .ai-f-tab').forEach(b => {
        const on = b.dataset.pane === key;
        b.classList.toggle('active', on);
        b.setAttribute('aria-selected', on ? 'true' : 'false');
    });
    document.querySelectorAll('.admin-ai-form .ai-f-pane').forEach(p => p.classList.toggle('hidden', p.dataset.pane !== key));
};

/** Mark the tabs that need something (a dot and a tooltip): General without a name, Model
 *  without an LLM provider — the two things Save refuses without. */
const markAiFormTabs = () => {
    const need = {
        general: !document.getElementById('ai-f-name')?.value.trim(),
        model:   !document.getElementById('ai-f-connection')?.value,
    };
    document.querySelectorAll('.admin-ai-form .ai-f-tab').forEach(b => {
        const n = !!need[b.dataset.pane];
        b.classList.toggle('needs-attention', n);
        if (n) b.title = t('admin.ai.tab-needs'); else b.removeAttribute('title');
    });
    return need;
};

const openAiUserForm = async (u) => {
    const container = document.getElementById('admin-ai-list');
    if (!container) return;
    const isNew = !u;
    const cfg = u?.ai_config || {};
    // The connection list is fetched fresh each time the form opens: it is edited on the
    // neighbouring tab, and a stale copy would offer a provider that was just deleted.
    const connRes = await api.call('admin_get_llm_connections');
    const conns = connRes.success ? (connRes.data || []) : [];
    const curConn = cfg.connection_id || (isNew && conns.length ? conns[0].id : '');
    const connOpts = (curConn && !conns.some(c => c.id === curConn)
            ? `<option value="" selected>${escHtml(t('admin.ai.connection-missing'))}</option>` : '')
        + conns.map(c => `<option value="${escHtml(c.id)}" ${curConn === c.id ? 'selected' : ''}>${escHtml(c.name)}</option>`).join('');

    container.innerHTML = `
        <div class="admin-ai-form">
            <!-- Who this is, whether it is on, and Save: above the tabs, so they show on every tab. -->
            <div class="ai-f-head">
                <div class="ai-f-head-id">
                    <span id="ai-f-head-name" class="ai-f-head-name"></span>
                    <label class="admin-ai-switch-row">
                        <input type="checkbox" id="ai-f-enabled" class="space-settings-switch" ${u?.disabled ? '' : 'checked'}>
                        <span>${t('admin.ai.enabled')}</span>
                    </label>
                </div>
                <div class="ai-f-head-btns">
                ${!isNew ? `<button type="button" id="ai-f-agent-instructions-btn" class="btn btn-icon btn-secondary" title="${t('admin.ai.agent-instructions-btn')}">
                    <svg xmlns="http://www.w3.org/2000/svg" width="15" height="15" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round"><rect x="3" y="11" width="18" height="10" rx="2"/><path d="M12 11V6"/><circle cx="12" cy="4" r="2"/><line x1="8" y1="16" x2="8.01" y2="16" stroke-width="3"/><line x1="16" y1="16" x2="16.01" y2="16" stroke-width="3"/></svg>
                </button>` : ''}
                <button type="button" id="ai-f-builtin-btn" class="btn btn-icon btn-secondary" title="${t('admin.ai.builtin-btn')}">
                    <svg xmlns="http://www.w3.org/2000/svg" width="15" height="15" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round"><path d="M4 19.5A2.5 2.5 0 0 1 6.5 17H20"/><path d="M6.5 2H20v20H6.5A2.5 2.5 0 0 1 4 19.5v-15A2.5 2.5 0 0 1 6.5 2z"/><line x1="8" y1="7" x2="16" y2="7"/><line x1="8" y1="11" x2="14" y2="11"/></svg>
                </button>
                <button type="button" id="ai-f-help-btn" class="btn btn-icon btn-secondary" title="${t('admin.ai.help-btn')}">
                    <svg xmlns="http://www.w3.org/2000/svg" width="15" height="15" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round"><circle cx="12" cy="12" r="10"/><path d="M9.09 9a3 3 0 0 1 5.83 1c0 2-3 3-3 3"/><line x1="12" y1="17" x2="12.01" y2="17" stroke-width="3"/></svg>
                </button>
                <button type="button" id="ai-f-cancel-btn" class="btn btn-sm btn-secondary">${t('btn.cancel')}</button>
                ${!isNew ? `<button type="button" id="ai-f-clone-btn" class="btn btn-sm btn-secondary">${t('admin.ai.clone-btn')}</button>` : ''}
                <button type="button" id="ai-f-save-btn" class="btn btn-sm btn-green">${t('admin.ai.save-btn')}</button>
                </div>
            </div>
            <!-- The settings in five tabs. Every pane stays in the page (hidden, never removed),
                 so Save reads every field whichever tab is showing. Its own class, not
                 .admin-tab: the admin panel's tab code acts on every .admin-tab in the document. -->
            <div class="admin-tab-bar ai-f-tabbar" role="tablist">
                ${AI_FORM_TABS.map(k => `<button type="button" class="ai-f-tab" role="tab" data-pane="${k}">${t('admin.ai.tab-' + k)}</button>`).join('')}
            </div>
            <div class="ai-f-pane admin-ai-form-section" data-pane="general">
                <div class="admin-ai-form-row">
                    <div class="form-group">
                        <label>${t('admin.ai.name')}</label>
                        <input type="text" id="ai-f-name" class="form-control" value="${escHtml(u?.name || '')}" placeholder="${t('admin.ai.name-ph')}">
                    </div>
                    <div class="form-group">
                        <label>${t('admin.ai.role')}</label>
                        <select id="ai-f-role" class="form-control">
                            ${AI_ROLES.map(r => `<option value="${r}" ${(u?.role || 'editor') === r ? 'selected' : ''}>${r.charAt(0).toUpperCase() + r.slice(1)}</option>`).join('')}
                        </select>
                    </div>
                </div>
                <div class="form-group">
                    <label>${t('admin.ai.avatar')}</label>
                    ${avatarPickerHtml('ai-f', cfg.avatar || '', aiAvatarIds, { fallback: icons.robot, noneLabel: t('avatar.none-ai') })}
                    <p class="form-hint">${t('admin.ai.avatar-hint')}</p>
                </div>
                <div class="form-group">
                    <label>${t('admin.spaces-label')}</label>
                    ${spacesFieldHtml('ai-f', u?.spaces ?? null)}
                    <p class="form-hint">${t('admin.ai.spaces-hint')}</p>
                </div>
            </div>
            <div class="ai-f-pane admin-ai-form-section" data-pane="instructions">
                <div class="form-group">
                    <label>${t('admin.ai.prompt-page')}</label>
                    <div style="display:flex;gap:0.5rem;align-items:center">
                        <span id="ai-f-prompt-page-display" data-space="${escHtml(cfg.system_prompt_space || '')}" data-path="${escHtml(cfg.system_prompt_page || '')}" style="flex:1;min-width:0;overflow:hidden;text-overflow:ellipsis;white-space:nowrap;font-size:0.85rem">${cfg.system_prompt_page ? escHtml((cfg.system_prompt_space ? cfg.system_prompt_space + ' / ' : '') + cfg.system_prompt_page.replace(/\.md$/i, '')) : t('admin.ai.prompt-page-none')}</span>
                        <button type="button" id="ai-f-prompt-page-btn" class="btn btn-sm btn-secondary" style="flex-shrink:0">${t('admin.ai.prompt-page-choose')}</button>
                        <button type="button" id="ai-f-prompt-page-clear" class="btn btn-sm btn-secondary" style="flex-shrink:0${cfg.system_prompt_page ? '' : ';display:none'}">${t('admin.ai.prompt-page-clear')}</button>
                    </div>
                    <p class="form-hint">${t('admin.ai.prompt-page-hint')}</p>
                    <p id="ai-f-prompt-page-active" class="form-hint" style="${cfg.system_prompt_page ? '' : 'display:none;'}color:var(--accent-blue)">${cfg.system_prompt_page ? t('admin.ai.prompt-page-active') : ''}</p>
                </div>
                <div class="form-group">
                    <div class="admin-ai-prompt-head">
                        <label>${t('admin.ai.prompt')}</label>
                        <button type="button" id="ai-f-prompt-gallery" class="btn btn-sm btn-secondary">${t('admin.ai.gallery-btn')}</button>
                    </div>
                    <textarea id="ai-f-prompt" class="form-control admin-ai-prompt" rows="10" placeholder="${t('admin.ai.prompt-ph')}">${escHtml(cfg.system_prompt || '')}</textarea>
                </div>
                <div class="form-group">
                    <label class="admin-ai-switch-row admin-ai-switch-boxed">
                        <input type="checkbox" id="ai-f-mcp-share-prompt" class="space-settings-switch" ${cfg.mcp_share_prompt ? 'checked' : ''}>
                        <span>${t('admin.ai.mcp-share-prompt-label')}</span>
                    </label>
                    <p class="form-hint">${t('admin.ai.mcp-share-prompt-hint')}</p>
                </div>
            </div>
            <div class="ai-f-pane admin-ai-form-section" data-pane="model">
                <div class="admin-ai-form-row">
                    <div class="form-group">
                        <label>${t('admin.ai.connection')}</label>
                        ${conns.length
                            ? `<select id="ai-f-connection" class="form-control">${connOpts}</select>`
                            : `<select id="ai-f-connection" class="form-control" disabled><option value="">${escHtml(t('admin.ai.connection-none'))}</option></select>`}
                        <p class="form-hint">${conns.length ? t('admin.ai.connection-hint') : t('admin.ai.connection-empty')}
                            <a href="#" id="ai-f-connection-manage">${t('admin.ai.connection-manage')}</a></p>
                    </div>
                    <div class="form-group">
                        <label>${t('admin.ai.model')}</label>
                        <input type="text" id="ai-f-model" class="form-control" value="${escHtml(cfg.model || '')}" placeholder="claude-sonnet-5-5">
                    </div>
                </div>
                <div class="admin-ai-form-row" style="align-items:center;gap:0.75rem">
                    <button type="button" id="ai-f-test-btn" class="btn btn-secondary btn-sm">${t('admin.ai.test-btn')}</button>
                    <div id="ai-f-test-result"></div>
                </div>
                <!-- The two axes side by side, because they are read together: one decides
                     how hard the model thinks, the other when its answer arrives. -->
                <div class="admin-ai-form-row">
                    <div class="form-group">
                        <label>${t('admin.ai.effort')}</label>
                        <select id="ai-f-effort" class="form-control">
                            ${['', 'low', 'medium', 'high'].map(v => `<option value="${v}"${(cfg.reasoning_effort ?? '') === v ? ' selected' : ''}>${t('admin.ai.effort-' + (v || 'off'))}</option>`).join('')}
                        </select>
                        <p class="form-hint">${t('admin.ai.effort-hint')}</p>
                    </div>
                    <div class="form-group">
                        <label>${t('admin.ai.delivery')}</label>
                        <label class="admin-ai-switch-row admin-ai-switch-boxed">
                            <input type="checkbox" id="ai-f-background" class="space-settings-switch" ${cfg.always_background ? 'checked' : ''}>
                            <span>${t('admin.ai.background')}</span>
                        </label>
                        <p class="form-hint">${t('admin.ai.background-hint')}</p>
                    </div>
                </div>
                <!-- Rarely changed: folded, with their values in the summary line. -->
                <details class="ai-f-advanced">
                    <summary>${t('admin.ai.advanced')} <span id="ai-f-advanced-sum" class="form-hint"></span></summary>
                    <div class="form-group">
                    <label>${t('admin.ai.temp')} — <span id="ai-f-temperature-display" class="admin-ai-temp-val">${cfg.temperature ?? 0.7}</span></label>
                    <input type="range" id="ai-f-temperature" class="admin-ai-temp-slider" value="${cfg.temperature ?? 0.7}" min="0" max="2" step="0.05">
                    <p class="form-hint">${t('admin.ai.temp-hint')}</p>
                </div>
                    <div class="form-group">
                        <label>${t('admin.ai.tokens')}</label>
                        <input type="number" id="ai-f-tokens" class="form-control" value="${cfg.max_tokens ?? 4096}" min="100" max="32000">
                    </div>
                    <div class="form-group">
                    <label>${t('admin.ai.context')} — <span id="ai-f-context-display" class="admin-ai-temp-val">${cfg.context_messages ?? 10}</span></label>
                    <input type="range" id="ai-f-context" class="admin-ai-temp-slider" value="${cfg.context_messages ?? 10}" min="0" max="20" step="1">
                    <p class="form-hint">${t('admin.ai.context-hint')}</p>
                </div>
                </details>
            </div>
            <div class="ai-f-pane admin-ai-form-section" data-pane="tools">
                ${aiToolsFieldHtml(cfg)}
                <!-- Learning. Tri-state rather than a checkbox: the empty value follows
                     the wiki default, and an explicit Off stays off when that default is
                     switched on — a memory outlives the run that wrote it, so an AI
                     somebody exempted must not quietly start keeping them. -->
                <div class="form-group">
                    <label>${t('admin.ai.memory')}</label>
                    <select id="ai-f-memory" class="form-control">
                        ${['', 'on', 'off'].map(v => `<option value="${v}"${(cfg.memory ?? '') === v ? ' selected' : ''}>${t('admin.ai.memory-' + (v || 'default'))}</option>`).join('')}
                    </select>
                    <p class="form-hint">${t('admin.ai.memory-hint')}</p>
                </div>
                <!-- Skills: the same tri-state, but the wiki default is On — an
                     administrator has already written the skill and switched the Space on. -->
                <div class="form-group">
                    <label>${t('admin.ai.skills')}</label>
                    <select id="ai-f-skills" class="form-control">
                        ${['', 'on', 'off'].map(v => `<option value="${v}"${(cfg.skills ?? '') === v ? ' selected' : ''}>${t('admin.ai.skills-' + (v || 'default'))}</option>`).join('')}
                    </select>
                    <p class="form-hint">${t('admin.ai.skills-hint')}</p>
                </div>
                <div id="ai-f-mcp-section"><p class="form-hint">${t('admin.ai.mcp-none')}</p></div>
            </div>
            <div class="ai-f-pane admin-ai-form-section" data-pane="limits">
                <div class="form-group">
                        <label>${t('admin.ai.daily-limit')}</label>
                        <input type="number" id="ai-f-daily-limit" class="form-control" value="${cfg.daily_token_limit ?? 0}" min="0" step="1000">
                        <p class="form-hint">${t('admin.ai.daily-limit-user-hint')}</p>
                    </div>
                ${!isNew ? `<p class="form-hint" id="ai-f-usage-today">${escHtml(t('admin.ai.usage-today-line', { used: fmtTokens(Number(u.usage_today || 0)) }))}</p>` : ''}
                ${!isNew ? `
                <div class="admin-ai-form-section-header">${t('admin.ai.svc-token')}</div>
                <div class="admin-ai-token-row">
                    <code id="ai-f-token" class="admin-ai-token">${escHtml(u.token_hint || '—')}</code>
                    <button type="button" id="ai-f-regen-btn" class="btn btn-sm btn-secondary">${t('admin.ai.regen-btn')}</button>
                </div>
                <p class="admin-ai-token-hint">${t('admin.ai.token-hint')}</p>` : `<p class="form-hint">${t('admin.ai.token-on-save')}</p>`}
                <div class="form-group">
                    <label class="admin-ai-switch-row admin-ai-switch-boxed">
                        <input type="checkbox" id="ai-f-rest-api" class="space-settings-switch" ${cfg.rest_api ? 'checked' : ''}>
                        <span>${t('admin.ai.rest-api-label')}</span>
                    </label>
                    <p class="form-hint">${t('admin.ai.rest-api-hint')}</p>
                </div>
            </div>
        </div>`;

    // Tabs: the last one shown, except for a new AI user, which starts on General.
    document.querySelectorAll('.admin-ai-form .ai-f-tab').forEach(b =>
        b.addEventListener('click', () => showAiFormTab(b.dataset.pane)));
    showAiFormTab(isNew ? 'general' : aiFormTab);
    // The header names the AI user as it is typed.
    const headName = () => {
        const v = document.getElementById('ai-f-name')?.value.trim() || '';
        const el = document.getElementById('ai-f-head-name');
        el.textContent = v || t('admin.ai.new-name');
        el.classList.toggle('is-placeholder', !v);
    };
    document.getElementById('ai-f-name').addEventListener('input', () => { headName(); markAiFormTabs(); });
    document.getElementById('ai-f-connection')?.addEventListener('change', markAiFormTabs);
    headName();
    markAiFormTabs();
    // Advanced, folded: its values in the summary line, so they can be read without opening it.
    const advancedSum = () => {
        document.getElementById('ai-f-advanced-sum').textContent = t('admin.ai.advanced-sum', {
            temp: document.getElementById('ai-f-temperature-display').textContent,
            tokens: document.getElementById('ai-f-tokens').value,
            context: document.getElementById('ai-f-context').value,
        });
    };
    document.getElementById('ai-f-context').addEventListener('input', (e) => {
        document.getElementById('ai-f-context-display').textContent = e.target.value;
        advancedSum();
    });
    document.getElementById('ai-f-temperature').addEventListener('input', (e) => {
        document.getElementById('ai-f-temperature-display').textContent = parseFloat(e.target.value).toFixed(2).replace(/\.?0+$/, '') || '0';
        advancedSum();
    });
    document.getElementById('ai-f-tokens').addEventListener('input', advancedSum);
    advancedSum();
    wireSpacesField('ai-f');

    wireAvatarPicker('ai-f', icons.robot);

    document.getElementById('ai-f-connection-manage')?.addEventListener('click', (e) => {
        e.preventDefault();
        switchTab('llm');
    });

    document.getElementById('ai-f-test-btn').addEventListener('click', async () => {
        const id    = document.getElementById('ai-f-connection')?.value || '';
        const model = document.getElementById('ai-f-model')?.value.trim() || '';
        const btn = document.getElementById('ai-f-test-btn');
        const out = document.getElementById('ai-f-test-result');
        if (!id)    { showToast(t('admin.ai.connection-req'), 'error'); return; }
        if (!model) { showToast(t('admin.ai.test-model-req'), 'error'); return; }
        btn.disabled = true;
        btn.textContent = t('admin.btn.testing');
        const res = await api.call('admin_test_llm_connection', { id, model }, 'POST');
        btn.disabled = false;
        btn.textContent = t('admin.ai.test-btn');
        out.innerHTML = res.success
            ? `<p style="color:#48bb78;font-size:0.85rem">✓ ${escHtml(t('admin.ai.test-ok', { reply: res.reply }))}</p>`
            : `<p style="color:#fc8181;font-size:0.85rem">✗ ${escHtml(res.message || t('admin.ai.test-failed'))}</p>`;
    });

    // "System prompt from page" — Space -> Folder -> Markdown page picker (opens a
    // lightbox in the move/copy style). Selection is held on the display span's
    // dataset and read back by saveAiUser.
    (() => {
        document.getElementById('ai-f-prompt-gallery')?.addEventListener('click', openPromptGallery);

        const display   = document.getElementById('ai-f-prompt-page-display');
        const chooseBtn = document.getElementById('ai-f-prompt-page-btn');
        const clearBtn  = document.getElementById('ai-f-prompt-page-clear');
        const activeEl  = document.getElementById('ai-f-prompt-page-active');
        const promptTa  = document.getElementById('ai-f-prompt');
        if (!display || !chooseBtn) return;
        const sync = () => {
            const on = !!display.dataset.path;
            if (clearBtn) clearBtn.style.display = on ? '' : 'none';
            if (activeEl) { activeEl.style.display = on ? '' : 'none'; if (on) activeEl.textContent = t('admin.ai.prompt-page-active'); }
            if (promptTa) promptTa.style.opacity = on ? '0.55' : '';
        };
        chooseBtn.addEventListener('click', () => {
            openPromptPagePicker(display.dataset.space || '', display.dataset.path || '', (space, path) => {
                display.dataset.space = space;
                display.dataset.path  = path;
                display.textContent = (space ? space + ' / ' : '') + path.replace(/\.md$/i, '');
                sync();
            });
        });
        clearBtn?.addEventListener('click', () => {
            display.dataset.space = '';
            display.dataset.path  = '';
            display.textContent = t('admin.ai.prompt-page-none');
            sync();
        });
        sync();
    })();

    // Async: load MCP server checkboxes
    (async () => {
        const mcpRes = await api.call('admin_get_mcp_servers');
        const servers = mcpRes.data || [];
        const section = document.getElementById('ai-f-mcp-section');
        if (!section) return;
        if (!servers.length) return;
        const activeMcpIds    = cfg.mcp_server_ids   ?? [];
        const activeMcpInstrs = cfg.mcp_instructions ?? {};
        section.innerHTML = `
            <div class="admin-ai-form-section-header">${t('admin.ai.mcp-section')}</div>
            <div class="admin-ai-form-section">
                <p class="form-hint" style="margin-bottom:0.75rem">${t('admin.ai.mcp-hint')}</p>
                ${servers.map(s => {
                    const active = activeMcpIds.includes(s.id);
                    return `<div class="ai-f-mcp-row" style="margin-bottom:0.6rem">
                        <label style="display:flex;align-items:center;gap:0.5rem;cursor:pointer">
                            <input type="checkbox" class="ai-f-mcp-cb" value="${escHtml(s.id)}" ${active ? 'checked' : ''}>
                            <span style="font-weight:600">${escHtml(s.name)}</span>
                            <span style="font-size:0.78rem;color:var(--text-muted)">${escHtml(s.url)}</span>
                        </label>
                        <div class="ai-f-mcp-instr-wrap" style="margin-top:0.35rem;padding-left:1.4rem;${active ? '' : 'display:none'}">
                            ${s.instructions ? `<p class="form-hint mcp-shared-instr">
                                <strong>${escHtml(t('admin.ai.mcp-shared'))}</strong> ${escHtml(s.instructions)}</p>` : ''}
                            <textarea class="form-control ai-f-mcp-instr" data-mcp-id="${escHtml(s.id)}" rows="2"
                                placeholder="${escHtml(t('admin.ai.mcp-instr-ph'))}"
                                style="font-size:0.82rem">${escHtml(activeMcpInstrs[s.id] || '')}</textarea>
                        </div>
                    </div>`;
                }).join('')}
            </div>`;
        section.querySelectorAll('.ai-f-mcp-cb').forEach(cb => {
            cb.addEventListener('change', () => {
                cb.closest('.ai-f-mcp-row').querySelector('.ai-f-mcp-instr-wrap').style.display = cb.checked ? '' : 'none';
            });
        });
    })();

    document.getElementById('ai-f-role')?.addEventListener('change', syncAiToolsRole);
    // Select all / Select none, per group: ticks or unticks that group's enabled boxes.
    document.getElementById('ai-f-tools')?.addEventListener('click', (e) => {
        const btn = e.target.closest('.ai-f-tools-bulk');
        if (!btn || btn.disabled) return;
        btn.closest('.ai-f-tool-group').querySelectorAll('.ai-f-tool-cb:not(:disabled)')
            .forEach(cb => { cb.checked = btn.dataset.on === '1'; });
    });
    syncAiToolsRole();

    document.getElementById('ai-f-cancel-btn').addEventListener('click', () => renderAiUserList());

    document.getElementById('ai-f-save-btn').addEventListener('click', () => saveAiUser(u?.uid ?? null));

    // Outside the !isNew block below: what the wiki tells an AI user does not depend on
    // the record being saved yet, and it is most useful while deciding what to put in
    // the system prompt field.
    document.getElementById('ai-f-builtin-btn').addEventListener('click', showBuiltinInstructions);

    if (!isNew) {
        document.getElementById('ai-f-regen-btn').addEventListener('click', () => regenerateAiToken(u.uid, u.name));
        document.getElementById('ai-f-agent-instructions-btn').addEventListener('click', () => {
            showAgentInstructions(revealedTokens.get(u.uid) || '', u.uid);
        });
        document.getElementById('ai-f-clone-btn').addEventListener('click', () => cloneAiUser(u));
    }

    document.getElementById('ai-f-help-btn').addEventListener('click', () => {
        const lb = document.getElementById('ai-user-help-lightbox');
        if (!lb) return;
        lb.classList.remove('hidden');
        lb.onclick = (e) => { if (e.target === lb) lb.classList.add('hidden'); };
        lb.querySelector('#ai-user-help-close-btn')?.addEventListener('click', () => lb.classList.add('hidden'), { once: true });
    });

    document.getElementById('admin-ai-add-btn')?.classList.add('hidden');
};

// Space -> Folder -> Markdown page picker lightbox (move/copy style). Calls
// onSelect(space, path) when a .md page is chosen. Built lazily, appended to body.
// The prompt page is a Markdown page in any space; see modules/admin/page_picker.js.
const openPromptPagePicker = (initSpace, initPath, onSelect) =>
    openPagePicker({ space: initSpace, path: initPath, mode: 'file', onSelect });

// ── Which wiki tools the AI user may use (US-0025) ─────────────────────────────────
// No `tools` on the record = every tool, so a new AI user and every existing one start
// with all ticked. Reading and writing in two groups; for a reader the writing group is
// disabled, because the role is the ceiling whatever is ticked.
const aiToolsFieldHtml = (cfg) => {
    if (!aiWikiTools.length) return '';
    const ticked = Array.isArray(cfg.tools) ? new Set(cfg.tools) : null;
    const row = (tool) => `<label class="ai-f-tool-row">
            <input type="checkbox" class="ai-f-tool-cb${tool.write ? ' ai-f-tool-write' : ''}${tool.commenter ? ' ai-f-tool-commenter' : ''}" value="${escHtml(tool.name)}"${!ticked || ticked.has(tool.name) ? ' checked' : ''}>
            <code>${escHtml(tool.name)}</code>
            <span class="ai-f-tool-desc">${escHtml(t('admin.ai.tool.' + tool.name))}</span>
        </label>`;
    const group = (write) => `<div class="ai-f-tool-group" data-write="${write ? 1 : 0}">
            <div class="ai-f-tool-group-head">
                <span class="ai-f-tool-group-title">${escHtml(t(write ? 'admin.ai.tools-write' : 'admin.ai.tools-read'))}</span>
                <button type="button" class="ai-f-tools-bulk" data-on="1">${escHtml(t('admin.ai.tools-all'))}</button>
                <button type="button" class="ai-f-tools-bulk" data-on="0">${escHtml(t('admin.ai.tools-none'))}</button>
            </div>
            ${write ? `<p class="form-hint ai-f-tools-reader-note" hidden>${escHtml(t('admin.ai.tools-reader-note'))}</p>
                       <p class="form-hint ai-f-tools-commenter-note" hidden>${escHtml(t('admin.ai.tools-commenter-note'))}</p>` : ''}
            ${aiWikiTools.filter(x => !!x.write === write).map(row).join('')}
        </div>`;
    return `<div class="form-group" id="ai-f-tools">
            <label>${t('admin.ai.tools-section')}</label>
            <p class="form-hint">${t('admin.ai.tools-hint')}</p>
            <div class="ai-f-tool-groups">${group(false)}${group(true)}</div>
        </div>`;
};

/**
 * Disable the writing tools the role cannot use: all of them for a Reader, all but posting
 * in a chat for a Commenter (the server's list, `commenter` on each tool). Called on load
 * and on role change.
 */
const syncAiToolsRole = () => {
    const role = document.getElementById('ai-f-role')?.value;
    const reader = role === 'reader', commenter = role === 'commenter';
    document.querySelectorAll('.ai-f-tool-write').forEach(cb => {
        cb.disabled = reader || (commenter && !cb.classList.contains('ai-f-tool-commenter'));
    });
    document.querySelectorAll('.ai-f-tool-group[data-write="1"] .ai-f-tools-bulk').forEach(b => { b.disabled = reader || commenter; });
    document.querySelector('.ai-f-tool-group[data-write="1"]')?.classList.toggle('is-disabled', reader);
    const note = document.querySelector('.ai-f-tools-reader-note');
    if (note) note.hidden = !reader;
    const cnote = document.querySelector('.ai-f-tools-commenter-note');
    if (cnote) cnote.hidden = !commenter;
};

const saveAiUser = async (uid) => {
    const name     = document.getElementById('ai-f-name')?.value.trim() || '';
    const role     = document.getElementById('ai-f-role')?.value || 'editor';
    const connection_id = document.getElementById('ai-f-connection')?.value || '';
    const avatar   = document.getElementById('ai-f-avatar')?.value || '';
    const model    = document.getElementById('ai-f-model')?.value.trim() || '';
    const system_prompt    = document.getElementById('ai-f-prompt')?.value || '';
    const _promptDisp         = document.getElementById('ai-f-prompt-page-display');
    const system_prompt_space = _promptDisp?.dataset.space || '';
    const system_prompt_page  = _promptDisp?.dataset.path || '';
    const context_messages = parseInt(document.getElementById('ai-f-context')?.value || '10', 10);
    const temperature      = parseFloat(document.getElementById('ai-f-temperature')?.value || '0.7');
    const max_tokens       = parseInt(document.getElementById('ai-f-tokens')?.value || '4096', 10);
    const daily_token_limit = Math.max(0, parseInt(document.getElementById('ai-f-daily-limit')?.value || '0', 10) || 0);
    const rest_api = !!document.getElementById('ai-f-rest-api')?.checked;
    const mcp_share_prompt = !!document.getElementById('ai-f-mcp-share-prompt')?.checked;
    const always_background = !!document.getElementById('ai-f-background')?.checked;
    const enabledBox        = document.getElementById('ai-f-enabled');
    const reasoning_effort  = document.getElementById('ai-f-effort')?.value || '';
    const memory            = document.getElementById('ai-f-memory')?.value || '';
    const skills            = document.getElementById('ai-f-skills')?.value || '';
    const mcp_server_ids   = [...document.querySelectorAll('.ai-f-mcp-cb:checked')].map(cb => cb.value);
    // Ticked, whether or not disabled: a reader's writing ticks are kept for if it becomes
    // an editor; the server never offers them to a reader. Not sent when the form drew no
    // list, so the stored choice is kept.
    const toolBoxes = [...document.querySelectorAll('.ai-f-tool-cb')];
    const tools = toolBoxes.length ? toolBoxes.filter(cb => cb.checked).map(cb => cb.value) : undefined;
    const mcp_instructions = {};
    document.querySelectorAll('.ai-f-mcp-instr').forEach(ta => {
        const v = ta.value.trim();
        if (v) mcp_instructions[ta.dataset.mcpId] = v;
    });
    const spaces = readSpacesField('ai-f');

    // Refused before sending: the tab holding the missing field is shown and marked, or the
    // message would name a field the person cannot see.
    markAiFormTabs();
    if (!name)          { showAiFormTab('general'); document.getElementById('ai-f-name')?.focus(); showToast(t('admin.ai.name-req'), 'error'); return; }
    if (!connection_id) { showAiFormTab('model'); showToast(t('admin.ai.connection-req'), 'error'); return; }

    const saveBtn = document.getElementById('ai-f-save-btn');
    saveBtn.disabled = true;
    saveBtn.textContent = t('btn.saving');

    const result = await api.call('admin_save_ai_user', {
        uid: uid !== null ? String(uid) : '',
        name, role,
        // Only when the form drew the switch, so the server keeps what it has otherwise.
        ...(enabledBox ? { disabled: enabledBox.checked ? '0' : '1' } : {}),
        spaces: JSON.stringify(spaces),
        ai_config: JSON.stringify({ connection_id, avatar, model, system_prompt, system_prompt_space, system_prompt_page, context_messages, temperature, max_tokens, daily_token_limit, rest_api, mcp_share_prompt, always_background, reasoning_effort, memory, skills, mcp_server_ids, mcp_instructions, tools }),
    }, 'POST');

    saveBtn.disabled = false;
    saveBtn.textContent = t('admin.ai.save-btn');

    if (result.success) {
        showToast(t('admin.ai.saved'), 'success');
        invalidateUsers();
        if (result.token) {
            revealedTokens.set(result.uid, result.token);
            await showNewToken(result.token, name);
        }
        await loadAiUsers();
    } else {
        showToast(result.message || t('admin.err.save'), 'error');
    }
};

const cloneAiUser = (source) => {
    const lb       = document.getElementById('clone-ai-lightbox');
    const nameInput = document.getElementById('clone-ai-name');
    const confirmBtn = document.getElementById('clone-ai-confirm-btn');
    const cancelBtn  = document.getElementById('clone-ai-cancel-btn');
    const closeBtn   = document.getElementById('clone-ai-close-btn');
    if (!lb || !nameInput) return;

    nameInput.value = '';
    lb.classList.remove('hidden');
    setTimeout(() => nameInput.focus(), 50);

    const close = () => {
        lb.classList.add('hidden');
        confirmBtn.removeEventListener('click', onConfirm);
        cancelBtn.removeEventListener('click', close);
        closeBtn.removeEventListener('click', close);
        lb.removeEventListener('click', onOverlay);
        nameInput.removeEventListener('keydown', onKey);
    };

    const onConfirm = () => {
        const newName = nameInput.value.trim();
        if (!newName) { nameInput.focus(); return; }
        close();
        // The clone names the same connection, so there is no key to carry over.
        openAiUserForm({ ...source, uid: null, name: newName, token_hint: '' });
    };

    const onOverlay = (e) => { if (e.target === lb) close(); };
    const onKey = (e) => {
        if (e.key === 'Enter') { e.preventDefault(); onConfirm(); }
        if (e.key === 'Escape') close();
    };

    confirmBtn.addEventListener('click', onConfirm);
    cancelBtn.addEventListener('click', close);
    closeBtn.addEventListener('click', close);
    lb.addEventListener('click', onOverlay);
    nameInput.addEventListener('keydown', onKey);
};

const deleteAiUser = async (u) => {
    const ok = await confirmModal(t('admin.ai.del-confirm', { name: u.name }), { confirmLabel: t('btn.delete'), dangerous: true });
    if (!ok) return;
    const result = await api.call('admin_delete_ai_user', { uid: String(u.uid) }, 'POST');
    if (result.success) {
        showToast(t('admin.ai.deleted', { name: u.name }), 'success');
        await loadAiUsers();
    } else {
        showToast(result.message || t('admin.err.delete'), 'error');
    }
};

const regenerateAiToken = async (uid, name) => {
    const ok = await confirmModal(t('admin.ai.regen-confirm'), { confirmLabel: t('admin.ai.regen-btn'), dangerous: true });
    if (!ok) return;
    const result = await api.call('admin_regenerate_ai_token', { uid: String(uid) }, 'POST');
    if (result.success) {
        const tokenEl = document.getElementById('ai-f-token');
        if (tokenEl) tokenEl.textContent = result.hint || '';
        revealedTokens.set(uid, result.token);
        showToast(t('admin.ai.regenerated'), 'success');
        await showNewToken(result.token, name);
    } else {
        showToast(result.message || t('admin.err.regen'), 'error');
    }
};

// ── API Accounts tab ──────────────────────────────────────────────────────────

const renderApiAccountList = () => {
    const container = document.getElementById('admin-api-list');
    if (!container) return;
    document.getElementById('admin-api-add-btn')?.classList.remove('hidden'); // see renderAiUserList

    if (!apiAccounts.length) {
        container.innerHTML = `<p class="admin-empty">${t('admin.api.none')}</p>`;
        return;
    }

    const table = document.createElement('table');
    table.className = 'admin-table';
    table.innerHTML = `<thead><tr><th>${t('admin.col.name')}</th><th>${t('admin.col.role')}</th><th>${t('admin.col.spaces')}</th><th>${t('admin.api.token-col')}</th><th></th></tr></thead>`;
    const tbody = document.createElement('tbody');

    apiAccounts.forEach(u => {
        const tr = document.createElement('tr');

        const tdName = document.createElement('td');
        tdName.className = 'admin-td-name';
        tdName.innerHTML = escHtml(u.name) + ` <span class="admin-api-badge">${t('admin.api.badge')}</span>`;

        const tdRole = document.createElement('td');
        tdRole.textContent = u.role || 'editor';

        const tdSpaces = document.createElement('td');
        tdSpaces.className = 'admin-spaces-all';
        tdSpaces.textContent = spacesLabel(u.spaces ?? null);

        const tdToken = document.createElement('td');
        tdToken.className = 'admin-log-source';
        tdToken.textContent = u.token_hint || '—';

        const tdActions = document.createElement('td');
        tdActions.style.cssText = 'white-space:nowrap;display:flex;gap:4px;align-items:center;';

        const editBtn = document.createElement('button');
        editBtn.className = 'btn btn-sm btn-secondary';
        editBtn.textContent = t('admin.btn.edit');
        editBtn.addEventListener('click', () => openApiAccountForm(u));

        const delBtn = document.createElement('button');
        delBtn.className = 'btn btn-sm btn-danger admin-del-btn';
        delBtn.title = t('admin.api.delete-title');
        delBtn.innerHTML = '<svg xmlns="http://www.w3.org/2000/svg" width="12" height="12" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2.5" stroke-linecap="round" stroke-linejoin="round"><line x1="18" y1="6" x2="6" y2="18"/><line x1="6" y1="6" x2="18" y2="18"/></svg>';
        delBtn.addEventListener('click', () => deleteApiAccount(u));

        tdActions.append(editBtn, delBtn);
        tr.append(tdName, tdRole, tdSpaces, tdToken, tdActions);
        tbody.appendChild(tr);
    });

    table.appendChild(tbody);
    container.innerHTML = '';
    container.appendChild(table);
};

const loadApiAccounts = async () => {
    const container = document.getElementById('admin-api-list');
    if (container) container.innerHTML = `<p class="admin-loading">${t('admin.users.loading')}</p>`;
    const result = await api.call('admin_get_api_accounts');
    if (result.success) {
        apiAccounts = result.data || [];
        renderApiAccountList();
    } else {
        if (container) container.innerHTML = `<p class="admin-empty">${t('admin.users.failed')}</p>`;
    }
};

const showApiAccountHelp = () => {
    const lb = document.getElementById('api-account-help-lightbox');
    if (!lb) return;
    lb.classList.remove('hidden');
    lb.onclick = (e) => { if (e.target === lb) lb.classList.add('hidden'); };
    lb.querySelector('#api-account-help-close-btn')?.addEventListener('click', () => lb.classList.add('hidden'), { once: true });
};

const openApiAccountForm = (u) => {
    const container = document.getElementById('admin-api-list');
    if (!container) return;
    const isNew = !u;

    container.innerHTML = `
        <div class="admin-ai-form">
            <div style="display:flex;justify-content:flex-start;margin-bottom:0.5rem">
                <button type="button" id="api-f-help-btn" class="btn btn-icon btn-secondary" title="${t('admin.api.help-btn')}">
                    <svg xmlns="http://www.w3.org/2000/svg" width="15" height="15" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round"><circle cx="12" cy="12" r="10"/><path d="M9.09 9a3 3 0 0 1 5.83 1c0 2-3 3-3 3"/><line x1="12" y1="17" x2="12.01" y2="17" stroke-width="3"/></svg>
                </button>
            </div>
            <div class="admin-ai-form-section">
                <div class="form-group">
                    <label>${t('admin.api.name-label')}</label>
                    <input type="text" id="api-f-name" class="form-control" value="${escHtml(u?.name || '')}" placeholder="${t('admin.api.name-ph')}">
                </div>
                <div class="form-group">
                    <label>${t('admin.api.role-label')}</label>
                    <select id="api-f-role" class="form-control">
                        ${AI_ROLES.map(r => `<option value="${r}" ${(u?.role || 'editor') === r ? 'selected' : ''}>${r.charAt(0).toUpperCase() + r.slice(1)}</option>`).join('')}
                    </select>
                </div>
                <div class="form-group">
                    <label>${t('admin.spaces-label')}</label>
                    ${spacesFieldHtml('api-f', u?.spaces ?? null)}
                    <p class="form-hint">${t('admin.api.spaces-hint')}</p>
                </div>
            </div>
            ${!isNew ? `
            <div class="admin-ai-form-section-header">${t('admin.api.token-section')}</div>
            <div class="admin-ai-form-section">
                <div class="admin-ai-token-row">
                    <code id="api-f-token" class="admin-ai-token">${escHtml(u.token_hint || '—')}</code>
                    <button type="button" id="api-f-regen-btn" class="btn btn-sm btn-secondary">${t('admin.ai.regen-btn')}</button>
                    <button type="button" id="api-f-agent-instructions-btn" class="btn btn-sm btn-secondary">${t('admin.ai.agent-instructions-btn')}</button>
                </div>
                <p class="admin-ai-token-hint">${t('admin.api.token-hint')}</p>
            </div>` : ''}
            <div class="admin-ai-form-actions">
                <button type="button" id="api-f-cancel-btn" class="btn btn-secondary">${t('btn.cancel')}</button>
                <button type="button" id="api-f-save-btn" class="btn btn-green">${t('admin.api.save-btn')}</button>
            </div>
        </div>`;

    document.getElementById('api-f-help-btn').addEventListener('click', showApiAccountHelp);
    document.getElementById('api-f-cancel-btn').addEventListener('click', () => renderApiAccountList());
    document.getElementById('api-f-save-btn').addEventListener('click', () => saveApiAccount(u?.uid ?? null));
    if (!isNew) {
        document.getElementById('api-f-regen-btn').addEventListener('click', () => regenerateApiToken(u.uid, u.name));
        // The same instructions an AI user's form offers: an API account's token is just as
        // likely to be handed to an agent or a script.
        document.getElementById('api-f-agent-instructions-btn').addEventListener('click', () =>
            showAgentInstructions(revealedTokens.get(u.uid) || '', u.uid));
    }
    wireSpacesField('api-f');
    document.getElementById('admin-api-add-btn')?.classList.add('hidden');
};

const saveApiAccount = async (uid) => {
    const name = document.getElementById('api-f-name')?.value.trim() || '';
    const role = document.getElementById('api-f-role')?.value || 'editor';
    const spaces = readSpacesField('api-f');
    if (!name) { showToast(t('admin.ai.name-req'), 'error'); return; }

    const saveBtn = document.getElementById('api-f-save-btn');
    saveBtn.disabled = true;
    saveBtn.textContent = t('btn.saving');

    const result = await api.call('admin_save_api_account', {
        uid: uid !== null ? String(uid) : '',
        name, role,
        spaces: JSON.stringify(spaces),
    }, 'POST');

    saveBtn.disabled = false;
    saveBtn.textContent = t('admin.api.save-btn');

    if (result.success) {
        showToast(t('admin.api.saved'), 'success');
        if (result.token) {
            revealedTokens.set(result.uid, result.token);
            await showNewToken(result.token, name);
        }
        await loadApiAccounts();
    } else {
        showToast(result.message || t('admin.err.save'), 'error');
    }
};

const deleteApiAccount = async (u) => {
    const ok = await confirmModal(t('admin.api.del-confirm', { name: u.name }), { confirmLabel: t('btn.delete'), dangerous: true });
    if (!ok) return;
    const result = await api.call('admin_delete_api_account', { uid: String(u.uid) }, 'POST');
    if (result.success) {
        showToast(t('admin.api.deleted', { name: u.name }), 'success');
        await loadApiAccounts();
    } else {
        showToast(result.message || t('admin.err.delete'), 'error');
    }
};

const regenerateApiToken = async (uid, name) => {
    const ok = await confirmModal(t('admin.ai.regen-confirm'), { confirmLabel: t('admin.ai.regen-btn'), dangerous: true });
    if (!ok) return;
    const result = await api.call('admin_regenerate_api_token', { uid: String(uid) }, 'POST');
    if (result.success) {
        const tokenEl = document.getElementById('api-f-token');
        if (tokenEl) tokenEl.textContent = result.hint || '';
        revealedTokens.set(uid, result.token);
        showToast(t('admin.ai.regenerated'), 'success');
        await showNewToken(result.token, name);
    } else {
        showToast(result.message || t('admin.err.regen'), 'error');
    }
};

// ── Agent Jobs tab ────────────────────────────────────────────────────────────

let agentJobs       = [];
let agentJobAiUsers = {};
let agentJobAiOff = new Set();   // switched-off AI users: their jobs are skipped
let agentJobSpaces  = [];
let agentServerTime = '';
let agentServerTz   = '';
// One-off /aiJob jobs — same runner, separate queue (see agent_jobs.php).
let oneoffJobs      = [];
let oneoffQueued    = 0;
let runnerHeartbeat = null;
let runnerInterval  = 15;

// Weekday names are read through t() at call time, not cached at module load —
// the admin panel is built after i18n.init() and rebuilt on a language change.
const dowNames = () => ['sun', 'mon', 'tue', 'wed', 'thu', 'fri', 'sat'].map(d => t(`admin.dow.${d}`));

const monthName = (m) => new Intl.DateTimeFormat(getLanguage() || undefined, { month: 'long' })
    .format(new Date(2000, m - 1, 1));
// Schedules are server-local, as the form says, so their times are shown in the server's
// zone rather than the browser's — or 08:00 would preview as 10:00 from another zone.
const serverTimeString = (iso) => {
    try { return new Date(iso).toLocaleString(undefined, agentServerTz ? { timeZone: agentServerTz } : {}); }
    catch { return new Date(iso).toLocaleString(); }
};
const nthName = (n) => t(`admin.jobs.nth-${n === -1 ? 'last' : n}`);
const weekdayName = (w) => (w === 'day' || w === 'weekday') ? t(`admin.jobs.wd-${w}`) : (dowNames()[w] || '?');

// A schedule as one line for the job list. The shape is described in schedule.php.
const formatSchedule = (sched) => {
    if (!sched || !sched.type) return '—';
    const time = sched.time || '?';
    const n    = sched.interval || 1;
    const days = (sched.days || []).map(d => dowNames()[d] || d).join(', ');
    const onDay = sched.nth !== undefined
        ? { nth: nthName(sched.nth), weekday: weekdayName(sched.weekday) }
        : null;
    let text;
    switch (sched.type) {
        case 'minutes':
        case 'hourly': {
            text = sched.type === 'minutes' ? t('admin.jobs.sum-every-minutes', { n })
                 : n === 1 ? t('admin.jobs.sum-every-hour') : t('admin.jobs.sum-every-hours', { n });
            if (time !== '00:00' || (sched.until && sched.until !== '23:59')) text += `, ${time}–${sched.until || '23:59'}`;
            if (days) text += ` (${days})`;
            break;
        }
        case 'daily':
            text = n === 1 ? t('admin.jobs.sched-daily-at', { time }) : t('admin.jobs.sum-every-days', { n, time });
            break;
        case 'weekly':
            text = n === 1 ? t('admin.jobs.sched-weekly-at', { days: days || '?', time })
                           : t('admin.jobs.sum-every-weeks', { n, days: days || '?', time });
            break;
        case 'monthly':
            text = onDay
                ? t(n === 1 ? 'admin.jobs.sum-monthly-nth' : 'admin.jobs.sum-every-months-nth', { ...onDay, n, time })
                : t(n === 1 ? 'admin.jobs.sched-monthly-at' : 'admin.jobs.sum-every-months-day', { day: sched.day || 1, n, time });
            break;
        case 'yearly': {
            const month = monthName(sched.month || 1);
            text = onDay
                ? t('admin.jobs.sum-yearly-nth', { ...onDay, month, time })
                : t('admin.jobs.sum-yearly-day', { day: sched.day || 1, month, time });
            if (n > 1) text += ` (${t('admin.jobs.sum-every-years', { n })})`;
            break;
        }
        case 'cron':
            text = t('admin.jobs.sum-cron', { expr: sched.cron || '?' });
            break;
        default:
            return '—';
    }
    if (sched.start) text += ` · ${t('admin.jobs.sum-from', { date: sched.start })}`;
    if (sched.end)   text += ` · ${t('admin.jobs.sum-until', { date: sched.end })}`;
    return text;
};

const loadAgentJobs = async () => {
    const container = document.getElementById('admin-jobs-list');
    if (container) container.innerHTML = `<p class="admin-loading">${t('admin.users.loading')}</p>`;
    const result = await api.call('admin_get_agent_jobs');
    if (!result.success) {
        if (container) container.innerHTML = `<p class="admin-empty">${t('admin.users.failed')}</p>`;
        return;
    }
    agentJobs       = result.jobs     || [];
    agentJobAiUsers = result.ai_users || {};
    agentJobAiOff = new Set((result.ai_users_off || []).map(String));
    agentJobSpaces  = result.spaces   || [];
    agentServerTime = result.server_time     || '';
    agentServerTz   = result.server_timezone || '';
    oneoffJobs      = result.oneoff   || [];
    oneoffQueued    = result.oneoff_queued    || 0;
    runnerHeartbeat = result.runner_heartbeat || null;
    runnerInterval  = result.runner_interval  || 15;
    renderAgentJobList();
};

const renderAgentJobList = () => {
    const container = document.getElementById('admin-jobs-list');
    if (!container) return;
    document.getElementById('admin-jobs-add-btn')?.classList.remove('hidden'); // see renderAiUserList

    const serverTimeHtml = agentServerTime
        ? `<div class="admin-jobs-server-time">${t('admin.jobs.server-time')}: <strong>${agentServerTime}</strong> (${agentServerTz})</div>`
        : '';

    if (!agentJobs.length) {
        container.innerHTML = serverTimeHtml + `<p class="admin-empty">${t('admin.jobs.none')}</p>` + runnerStatusHtml();
        return;
    }
    const table = document.createElement('table');
    table.className = 'admin-table';
    table.innerHTML = `<thead><tr>
        <th></th>
        <th>${t('admin.jobs.col-name')}</th>
        <th>${t('admin.jobs.col-ai-user')}</th>
        <th>${t('admin.jobs.col-space')}</th>
        <th>${t('admin.jobs.col-schedule')}</th>
        <th>${t('admin.jobs.col-next-run')}</th>
        <th>${t('admin.jobs.col-last-run')}</th>
        <th></th>
    </tr></thead>`;
    const tbody = document.createElement('tbody');
    agentJobs.forEach(job => {
        const tr = document.createElement('tr');
        const aiName    = (agentJobAiUsers[job.ai_user_uid] || `uid:${job.ai_user_uid}`)
            + (agentJobAiOff.has(String(job.ai_user_uid)) ? ` (${t('ai.disabled-badge')})` : '');
        const lastRun   = job.last_run ? new Date(job.last_run).toLocaleString() : '—';
        const nextRun   = job.next_run ? serverTimeString(job.next_run) : '—';
        const statusBadge = job.last_status
            ? `<span class="admin-job-status admin-job-status-${job.last_status === 'ok' ? 'ok' : 'err'}">${job.last_status}</span>`
            : '';
        // On/off from the row, as AI users and workflows are switched. Switching back on
        // starts counting from now (the server resets `since`), so it never catches up.
        if (!job.enabled) tr.className = 'ai-row-off';
        tr.innerHTML = `
            <td><label class="toggle-switch" title="${escHtml(t('admin.jobs.toggle-title'))}">
                <input type="checkbox" class="job-toggle" ${job.enabled ? 'checked' : ''}>
                <span class="toggle-switch-track"></span><span class="toggle-switch-thumb"></span></label></td>
            <td class="admin-td-name">${escHtml(job.name)}</td>
            <td>${escHtml(aiName)}</td>
            <td><span class="admin-log-source">${escHtml(job.space || '—')}</span></td>
            <td style="font-size:0.82rem">${escHtml(formatSchedule(job.schedule))}</td>
            <td style="font-size:0.82rem" class="job-next-run">${nextRun}</td>
            <td>${lastRun} ${statusBadge}</td>
            <td style="white-space:nowrap;display:flex;gap:4px;align-items:center"></td>`;

        tr.querySelector('.job-toggle').addEventListener('change', async (e) => {
            const on = e.target.checked;
            e.target.disabled = true;
            const res = await api.call('admin_toggle_agent_job', { id: job.id, enabled: on ? '1' : '0' }, 'POST');
            e.target.disabled = false;
            if (!res.success) {
                e.target.checked = !on;
                showToast(res.message || t('admin.jobs.toggle-failed'), 'error');
                return;
            }
            job.enabled = on;
            job.next_run = res.next_run;
            tr.classList.toggle('ai-row-off', !on);
            tr.querySelector('.job-next-run').textContent = job.next_run ? serverTimeString(job.next_run) : '—';
            showToast(t(on ? 'admin.jobs.switched-on' : 'admin.jobs.switched-off', { name: job.name }), 'success');
        });

        const tdActions = tr.querySelector('td:last-child');

        const editBtn = document.createElement('button');
        editBtn.className = 'btn btn-sm btn-secondary';
        editBtn.textContent = t('admin.jobs.edit-btn');
        editBtn.addEventListener('click', () => openJobForm(job));

        const runBtn = document.createElement('button');
        runBtn.className = 'btn btn-sm btn-blue';
        runBtn.textContent = t('admin.jobs.run-btn');
        runBtn.addEventListener('click', () => runJobNow(job, runBtn));

        const delBtn = document.createElement('button');
        delBtn.className = 'btn btn-sm btn-danger admin-del-btn';
        delBtn.title = t('admin.jobs.delete-btn');
        delBtn.innerHTML = '<svg xmlns="http://www.w3.org/2000/svg" width="12" height="12" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2.5" stroke-linecap="round" stroke-linejoin="round"><line x1="18" y1="6" x2="6" y2="18"/><line x1="6" y1="6" x2="18" y2="18"/></svg>';
        delBtn.addEventListener('click', () => deleteJob(job));

        tdActions.append(editBtn, runBtn, delBtn);
        tbody.appendChild(tr);
    });
    table.appendChild(tbody);
    container.innerHTML = serverTimeHtml;
    container.appendChild(table);
    container.insertAdjacentHTML('beforeend', runnerStatusHtml());
};

// --- One-off jobs (/aiJob) ----------------------------------------------------
// Read-only: these are created by users from the chat prompt, not edited here.

const elapsedLabel = (job) => {
    if (!job.started_at) return '—';
    const from = new Date(job.started_at).getTime();
    const to   = job.finished_at ? new Date(job.finished_at).getTime() : Date.now();
    const secs = Math.max(0, Math.round((to - from) / 1000));
    return secs < 60 ? `${secs}s` : `${Math.floor(secs / 60)}m ${secs % 60}s`;
};

// The whole /aiJob ETA rests on the runner actually being scheduled, so surface
// that here rather than leaving an admin to infer it from jobs never starting.
const runnerStatusHtml = () => {
    if (!runnerHeartbeat || !runnerHeartbeat.last_run) {
        return `<div class="admin-jobs-runner admin-jobs-runner-bad">${t('admin.oneoff.runner-never')}</div>`;
    }
    const last    = new Date(runnerHeartbeat.last_run);
    const ageMin  = (Date.now() - last.getTime()) / 60000;
    const stale   = ageMin > (runnerInterval * 2) + 1;
    return `<div class="admin-jobs-runner ${stale ? 'admin-jobs-runner-bad' : ''}">`
        + t(stale ? 'admin.oneoff.runner-stale' : 'admin.oneoff.runner-ok',
            { time: last.toLocaleString(), interval: runnerInterval })
        + `</div>`;
};

const loadOneoffJobs = async () => {
    const container = document.getElementById('admin-oneoff-list');
    if (container) container.innerHTML = `<p class="admin-loading">${t('admin.users.loading')}</p>`;
    const result = await api.call('admin_get_agent_jobs');
    if (!container) return;
    if (!result.success) { container.innerHTML = `<p class="admin-empty">${t('admin.users.failed')}</p>`; return; }
    oneoffJobs      = result.oneoff   || [];
    oneoffQueued    = result.oneoff_queued    || 0;
    runnerHeartbeat = result.runner_heartbeat || null;
    runnerInterval  = result.runner_interval  || 15;
    container.innerHTML = '';
    renderOneoffSection(container);
};

const renderOneoffSection = (container) => {
    const wrap = document.createElement('div');
    wrap.className = 'admin-oneoff-section';
    wrap.innerHTML = `<div class="admin-ai-form-section-header">${t('admin.oneoff.heading')}`
        + (oneoffQueued ? ` <span class="admin-ai-badge" style="background:#4a90d9">${oneoffQueued} ${t('admin.oneoff.waiting')}</span>` : '')
        + `</div><p class="form-hint">${t('admin.oneoff.hint')}</p>` + runnerStatusHtml();

    if (!oneoffJobs.length) {
        wrap.insertAdjacentHTML('beforeend', `<p class="admin-empty">${t('admin.oneoff.none')}</p>`);
        container.appendChild(wrap);
        return;
    }

    const table = document.createElement('table');
    table.className = 'admin-table';
    table.innerHTML = `<thead><tr>
        <th>${t('admin.oneoff.col-when')}</th>
        <th>${t('admin.oneoff.col-requester')}</th>
        <th>${t('admin.oneoff.col-ai-user')}</th>
        <th>${t('admin.oneoff.col-request')}</th>
        <th>${t('admin.oneoff.col-state')}</th>
        <th>${t('admin.oneoff.col-elapsed')}</th>
        <th></th>
    </tr></thead>`;
    const tbody = document.createElement('tbody');

    const STATE_COLOURS = { queued: '#a0aec0', running: '#4a90d9', ok: '#48bb78', error: '#c53030' };
    oneoffJobs.forEach(job => {
        const tr = document.createElement('tr');
        const state = job.state || '?';
        // An undelivered result only lives in the log and the requester's email —
        // flag it so an admin knows to go looking.
        const undelivered = (state === 'ok' || state === 'error') && job.delivered === false
            ? ` <span class="admin-ai-badge" style="background:#dd6b20">${t('admin.oneoff.undelivered')}</span>` : '';
        tr.innerHTML = `
            <td style="font-size:0.82rem;white-space:nowrap">${job.created_at ? new Date(job.created_at).toLocaleString() : '—'}</td>
            <td>${escHtml(job.requested_by?.name || '—')}</td>
            <td>${escHtml(job.ai_user_name || `uid:${job.ai_user_uid}`)}</td>
            <td class="admin-oneoff-prompt" title="${escHtml(job.prompt || '')}">${escHtml((job.prompt || '').slice(0, 90))}${(job.prompt || '').length > 90 ? '…' : ''}</td>
            <td style="white-space:nowrap"><span class="admin-ai-badge" style="background:${STATE_COLOURS[state] || '#a0aec0'}">${escHtml(state)}</span>${undelivered}</td>
            <td style="font-size:0.82rem">${elapsedLabel(job)}</td>
            <td style="white-space:nowrap"></td>`;

        if (job.log_file) {
            const logBtn = document.createElement('button');
            logBtn.className = 'btn btn-sm btn-secondary';
            logBtn.textContent = t('admin.oneoff.log-btn');
            logBtn.addEventListener('click', () => showOneoffLog(job, logBtn));
            tr.querySelector('td:last-child').appendChild(logBtn);
        }
        if (job.error) tr.title = job.error;
        tbody.appendChild(tr);
    });
    table.appendChild(tbody);
    wrap.appendChild(table);
    container.appendChild(wrap);
};

const showOneoffLog = async (job, btn) => {
    const original = btn.textContent;
    btn.disabled = true;
    btn.textContent = t('admin.users.loading');
    const res = await api.call('admin_get_oneoff_job_log', { id: job.id });
    btn.disabled = false;
    btn.textContent = original;
    if (!res.success) { showToast(res.message || t('admin.oneoff.log-fail'), 'error'); return; }

    const existing = document.getElementById('admin-oneoff-log-row');
    if (existing) existing.remove();
    const row = document.createElement('tr');
    row.id = 'admin-oneoff-log-row';
    const cell = document.createElement('td');
    cell.colSpan = 7;
    const pre = document.createElement('pre');
    pre.className = 'admin-diag-pre admin-joblog-pre';
    pre.style.maxHeight = '320px';
    pre.textContent = res.content;
    cell.appendChild(pre);
    row.appendChild(cell);
    btn.closest('tr').after(row);
};

const openJobForm = (job) => {
    const container = document.getElementById('admin-jobs-list');
    if (!container) return;
    const isNew  = !job;
    const sched  = (!isNew && job.schedule) ? job.schedule : { type: 'daily', time: '08:00' };
    const aiOptions = Object.entries(agentJobAiUsers)
        .map(([uid, name]) => `<option value="${uid}" ${(!isNew && job.ai_user_uid == uid) ? 'selected' : ''}>${escHtml(name)}${agentJobAiOff.has(String(uid)) ? ` (${escHtml(t('ai.disabled-badge'))})` : ''}</option>`)
        .join('');
    const spaceOptions = agentJobSpaces
        .map(s => `<option value="${s}" ${(!isNew && job.space === s) ? 'selected' : ''}>${escHtml(s)}</option>`)
        .join('');
    const schedDays = sched.days || [];

    const dowCheckboxes = dowNames().map((name, i) =>
        `<label><input type="checkbox" class="job-f-dow" value="${i}" ${schedDays.includes(i) ? 'checked' : ''}> ${name}</label>`
    ).join('');

    container.innerHTML = `
        <div class="admin-ai-form">
            <div class="job-form-grid">
                <label>${t('admin.jobs.name-label')}</label>
                <input type="text" id="job-f-name" class="form-control" value="${isNew ? '' : escHtml(job.name)}">

                <label>${t('admin.jobs.enabled-label')}</label>
                <label class="toggle-switch">
                    <input type="checkbox" id="job-f-enabled" ${(!isNew && job.enabled) || isNew ? 'checked' : ''}>
                    <span class="toggle-switch-track"></span>
                    <span class="toggle-switch-thumb"></span>
                </label>

                <label>${t('admin.jobs.ai-user-label')}</label>
                <select id="job-f-ai-user" class="form-control admin-job-field">${aiOptions}</select>

                <label>${t('admin.jobs.space-label')}</label>
                <select id="job-f-space" class="form-control admin-job-field">${spaceOptions}</select>
            </div>

            <div class="admin-ai-form-section-header">${t('admin.jobs.sched-label')}${agentServerTime ? ` <span style="font-size:0.78rem;font-weight:400;color:var(--accent-gray)">${t('admin.jobs.server-time')}: ${agentServerTime} (${agentServerTz})</span>` : ''}</div>
            <div class="job-form-grid">
                <label>${t('admin.jobs.sched-type')}</label>
                <select id="job-f-sched-type" class="form-control admin-job-field">
                    ${['minutes', 'hourly', 'daily', 'weekly', 'monthly', 'yearly', 'cron'].map(ty =>
                        `<option value="${ty}" ${sched.type === ty ? 'selected' : ''}>${t(`admin.jobs.sched-${ty}`)}</option>`).join('')}
                </select>

                <div class="job-f-sched-row" data-for="minutes hourly daily weekly monthly yearly" style="display:contents">
                    <label>${t('admin.jobs.sched-every')}</label>
                    <div class="admin-sched-inline">
                        <input type="number" id="job-f-sched-interval" class="form-control" min="1" value="${sched.interval || (sched.type === 'minutes' ? 15 : 1)}" style="max-width:6rem">
                        <span id="job-f-sched-unit"></span>
                    </div>
                </div>

                <div class="job-f-sched-row" data-for="daily weekly monthly yearly" style="display:contents">
                    <label>${t('admin.jobs.sched-time')}</label>
                    <input type="time" id="job-f-sched-time" class="form-control admin-job-field" value="${escHtml(sched.time || '08:00')}">
                </div>

                <div class="job-f-sched-row" data-for="minutes hourly" style="display:contents">
                    <label>${t('admin.jobs.sched-between')}</label>
                    <div class="admin-sched-inline">
                        <input type="time" id="job-f-sched-from" class="form-control" value="${escHtml(sched.time || '00:00')}">
                        <span>${t('admin.jobs.sched-and')}</span>
                        <input type="time" id="job-f-sched-until" class="form-control" value="${escHtml(sched.until || '23:59')}">
                    </div>
                </div>

                <div class="job-f-sched-row" data-for="minutes hourly weekly" style="display:contents">
                    <label>${t('admin.jobs.sched-days')}</label>
                    <div class="admin-sched-days">${dowCheckboxes}</div>
                    <p class="wf-note job-f-sched-row" data-for="minutes hourly">${t('admin.jobs.sched-days-hint')}</p>
                </div>

                <div class="job-f-sched-row" data-for="yearly" style="display:contents">
                    <label>${t('admin.jobs.sched-month')}</label>
                    <select id="job-f-sched-month" class="form-control" style="width:auto;justify-self:start">
                        ${Array.from({ length: 12 }, (_, i) => i + 1).map(m =>
                            `<option value="${m}" ${(sched.month || 1) === m ? 'selected' : ''}>${escHtml(monthName(m))}</option>`).join('')}
                    </select>
                </div>

                <div class="job-f-sched-row" data-for="monthly yearly" style="display:contents">
                    <label>${t('admin.jobs.sched-on')}</label>
                    <div class="admin-sched-on">
                        <label class="admin-sched-inline">
                            <input type="radio" name="job-f-sched-by" value="day" ${sched.nth === undefined ? 'checked' : ''}>
                            ${t('admin.jobs.sched-on-day')}
                            <input type="number" id="job-f-sched-dom" class="form-control" min="1" max="31" value="${sched.day || 1}" style="max-width:5rem">
                        </label>
                        <label class="admin-sched-inline">
                            <input type="radio" name="job-f-sched-by" value="nth" ${sched.nth !== undefined ? 'checked' : ''}>
                            ${t('admin.jobs.sched-on-the')}
                            <select id="job-f-sched-nth" class="form-control" style="max-width:9rem">
                                ${[1, 2, 3, 4, -1].map(n => `<option value="${n}" ${sched.nth === n ? 'selected' : ''}>${nthName(n)}</option>`).join('')}
                            </select>
                            <select id="job-f-sched-weekday" class="form-control" style="max-width:9rem">
                                ${['day', 'weekday', 1, 2, 3, 4, 5, 6, 0].map(w =>
                                    `<option value="${w}" ${String(sched.weekday ?? 'day') === String(w) ? 'selected' : ''}>${escHtml(weekdayName(w))}</option>`).join('')}
                            </select>
                        </label>
                    </div>
                </div>

                <div class="job-f-sched-row" data-for="cron" style="display:contents">
                    <label>${t('admin.jobs.sched-cron-label')}</label>
                    <input type="text" id="job-f-sched-cron" class="form-control" spellcheck="false" style="font-family:monospace" placeholder="0 * * * *" value="${escHtml(sched.cron || '')}">
                    <p class="wf-note">${t('admin.jobs.sched-cron-hint')}</p>
                </div>

                <div class="job-f-sched-row" data-for="minutes hourly daily weekly monthly yearly cron" style="display:contents">
                    <label>${t('admin.jobs.sched-start')}</label>
                    <div class="admin-sched-inline">
                        <input type="date" id="job-f-sched-start" class="form-control" value="${escHtml(sched.start || '')}">
                        <span>${t('admin.jobs.sched-end')}</span>
                        <input type="date" id="job-f-sched-end" class="form-control" value="${escHtml(sched.end || '')}">
                    </div>
                </div>

                <label>${t('admin.jobs.sched-next')}</label>
                <div id="job-f-sched-preview" class="admin-sched-preview"></div>
            </div>

            <div class="admin-ai-form-section-header">${t('admin.jobs.prompt-section')}</div>
            <div class="admin-ai-form-section">
                <label style="font-size:0.85rem;font-weight:600;color:var(--text-muted);margin-bottom:0.25rem">${t('admin.jobs.prompt-label')}</label>
                <textarea id="job-f-prompt" class="form-control admin-ai-prompt" rows="8" placeholder="${t('admin.jobs.prompt-ph')}">${isNew ? '' : escHtml(job.prompt || '')}</textarea>
            </div>

            ${!isNew && job.last_run ? `
            <div class="admin-ai-form-section-header">${t('admin.jobs.last-run-section')}</div>
            <div class="job-form-grid" style="padding-top:0.5rem">
                <label>${t('admin.jobs.last-run-label')}</label>
                <span style="font-size:0.85rem">${new Date(job.last_run).toLocaleString()}</span>
                <label>${t('admin.jobs.status-label')}</label>
                <span style="font-size:0.85rem">${escHtml(job.last_status || '—')}</span>
                ${(job.last_log_file || job.last_log_page) ? `
                <label>${t('admin.jobs.log-file-label')}</label>
                <code style="font-size:0.75rem;word-break:break-all">${escHtml(job.last_log_file || job.last_log_page)}</code>` : ''}
            </div>` : ''}

            ${!isNew ? `
            <div class="admin-ai-form-section-header">${t('admin.jobs.logs-section')}</div>
            <div class="admin-ai-form-section">
                <div style="display:flex;gap:0.5rem;align-items:center;margin-bottom:0.5rem">
                    <select id="job-f-log-select" class="form-control" style="flex:1"><option value="">${t('admin.diag.loading')}</option></select>
                    <button type="button" id="job-f-log-refresh" class="btn btn-sm btn-secondary">${t('btn.refresh')}</button>
                </div>
                <pre id="job-f-log-output" class="admin-diag-pre admin-joblog-pre" style="max-height:300px"></pre>
            </div>` : ''}

            <div style="display:flex;gap:0.5rem;margin-top:0.75rem;padding-top:0.75rem;border-top:1px solid var(--border-color)">
                <button id="job-f-cancel-btn" class="btn btn-secondary">${t('btn.cancel')}</button>
                <button id="job-f-save-btn" class="btn btn-green" style="margin-left:auto">${t('btn.save')}</button>
            </div>
        </div>`;

    document.getElementById('admin-jobs-add-btn')?.classList.add('hidden');

    wireScheduleForm();

    document.getElementById('job-f-save-btn').addEventListener('click', () => saveJob(isNew ? null : job.id));
    document.getElementById('job-f-cancel-btn').addEventListener('click', () => renderAgentJobList());

    if (!isNew) wireJobLogViewer(job.id);
};

// Loads the list of a job's run logs into the form's viewer, then shows the
// selected one's content. Reads from LOG_DIR/agent-jobs/<job>/ via the backend.
const wireJobLogViewer = (jobId) => {
    const sel = document.getElementById('job-f-log-select');
    const out = document.getElementById('job-f-log-output');
    const refresh = document.getElementById('job-f-log-refresh');
    if (!sel || !out) return;

    const loadContent = async (file) => {
        if (!file) { out.textContent = ''; return; }
        out.textContent = t('admin.diag.loading');
        const res = await api.call('admin_get_agent_job_logs', { id: jobId, file });
        out.textContent = res.success ? (res.content || t('admin.diag.empty')) : (res.message || t('admin.diag.empty'));
    };

    const loadList = async () => {
        sel.innerHTML = `<option value="">${t('admin.diag.loading')}</option>`;
        out.textContent = '';
        const res = await api.call('admin_get_agent_job_logs', { id: jobId });
        const logs = (res && res.logs) || [];
        if (!logs.length) {
            sel.innerHTML = `<option value="">${t('admin.jobs.logs-none')}</option>`;
            out.textContent = res && res.hint ? res.hint : t('admin.jobs.logs-none');
            return;
        }
        sel.innerHTML = logs.map(l => {
            const when = new Date((l.mtime || 0) * 1000).toLocaleString();
            const kb   = Math.max(1, Math.round((l.size || 0) / 1024));
            return `<option value="${escHtml(l.file)}">${escHtml(when)} · ${kb} KB</option>`;
        }).join('');
        loadContent(logs[0].file); // newest first
    };

    sel.addEventListener('change', () => loadContent(sel.value));
    refresh?.addEventListener('click', loadList);
    loadList();
};

// Rows carry the types they belong to in data-for; switching type shows those and hides
// the rest. Every change asks the server for the next runs, so the form's preview and the
// runner read one engine (schedule.php) — and a cron typo shows while it is typed.
let _schedPreviewTimer = null;
const wireScheduleForm = () => {
    const typeSel = document.getElementById('job-f-sched-type');
    const form    = typeSel?.closest('.job-form-grid');
    if (!form) return;
    const units = { minutes: 'minutes', hourly: 'hours', daily: 'days', weekly: 'weeks', monthly: 'months', yearly: 'years' };
    const sync = () => {
        const type = typeSel.value;
        form.querySelectorAll('.job-f-sched-row').forEach(row => {
            const on = row.dataset.for.split(' ').includes(type);
            row.style.display = on ? (row.tagName === 'DIV' ? 'contents' : '') : 'none';
        });
        const unit = document.getElementById('job-f-sched-unit');
        if (unit && units[type]) unit.textContent = t(`admin.jobs.unit-${units[type]}`);
        const interval = document.getElementById('job-f-sched-interval');
        if (interval) interval.min = type === 'minutes' ? '5' : '1';
    };
    const preview = () => {
        clearTimeout(_schedPreviewTimer);
        _schedPreviewTimer = setTimeout(async () => {
            const out = document.getElementById('job-f-sched-preview');
            if (!out) return;
            const res = await api.call('admin_preview_schedule', { schedule: JSON.stringify(buildScheduleObject()) });
            if (!document.body.contains(out)) return;
            out.classList.toggle('admin-sched-preview-error', !res.success);
            out.textContent = !res.success ? (res.message || t('admin.jobs.save-failed'))
                : res.next?.length ? res.next.map(serverTimeString).join(' · ')
                : t('admin.jobs.sched-no-next');
        }, 300);
    };
    typeSel.addEventListener('change', sync);
    form.addEventListener('input', preview);
    form.addEventListener('change', preview);
    sync();
    preview();
};

const buildScheduleObject = () => {
    const val  = (id) => document.getElementById(id)?.value ?? '';
    const type = val('job-f-sched-type') || 'daily';
    const sched = { type };
    if (type === 'cron') {
        sched.cron = val('job-f-sched-cron').trim();
    } else {
        sched.interval = parseInt(val('job-f-sched-interval') || '1', 10);
        const days = [...document.querySelectorAll('.job-f-dow:checked')].map(el => parseInt(el.value, 10));
        if (type === 'minutes' || type === 'hourly') {
            sched.time  = val('job-f-sched-from') || '00:00';
            sched.until = val('job-f-sched-until') || '23:59';
            if (days.length) sched.days = days;
        } else {
            sched.time = val('job-f-sched-time') || '08:00';
        }
        if (type === 'weekly') sched.days = days;
        if (type === 'monthly' || type === 'yearly') {
            if (document.querySelector('input[name="job-f-sched-by"]:checked')?.value === 'nth') {
                sched.nth = parseInt(val('job-f-sched-nth'), 10);
                const wd = val('job-f-sched-weekday');
                sched.weekday = (wd === 'day' || wd === 'weekday') ? wd : parseInt(wd, 10);
            } else {
                sched.day = parseInt(val('job-f-sched-dom') || '1', 10);
            }
        }
        if (type === 'yearly') sched.month = parseInt(val('job-f-sched-month') || '1', 10);
    }
    if (val('job-f-sched-start')) sched.start = val('job-f-sched-start');
    if (val('job-f-sched-end'))   sched.end   = val('job-f-sched-end');
    return sched;
};

const saveJob = async (jobId) => {
    const name   = document.getElementById('job-f-name')?.value.trim();
    const prompt = document.getElementById('job-f-prompt')?.value.trim();
    if (!name || !prompt) { showToast(t('admin.jobs.name-prompt-req'), 'error'); return; }
    const params = {
        id:          jobId || '',
        name,
        enabled:     document.getElementById('job-f-enabled')?.checked ? 'true' : 'false',
        ai_user_uid: document.getElementById('job-f-ai-user')?.value || '',
        space:       document.getElementById('job-f-space')?.value || '',
        prompt,
        schedule:    JSON.stringify(buildScheduleObject()),
    };
    const result = await api.call('admin_save_agent_job', params, 'POST');
    if (result.success) {
        await loadAgentJobs();
    } else {
        showToast(result.message || t('admin.jobs.save-failed'), 'error');
    }
};

// "Run now" runs the job detached on the server (see admin_run_agent_job): it
// survives closing the admin lightbox and doesn't block other work. The client
// just polls admin_agent_job_status until it finishes.
let _jobPollTimer = null;
const stopJobPoll = () => { if (_jobPollTimer) { clearInterval(_jobPollTimer); _jobPollTimer = null; } };

const runJobNow = async (job, btn) => {
    stopJobPoll();
    const statusEl = document.getElementById('job-f-run-status');
    const resetBtn = () => { if (btn) { btn.disabled = false; btn.textContent = t('admin.jobs.run-btn'); } };
    const showRunning = () => {
        if (btn) { btn.disabled = true; btn.textContent = t('admin.jobs.running'); }
        if (statusEl) { statusEl.style.display = ''; statusEl.innerHTML = `<span style="color:var(--accent-gray)">${t('admin.jobs.running')}…</span>`; }
    };
    const showResult = (ok, msg, logFile) => {
        if (statusEl) {
            statusEl.style.display = '';
            statusEl.innerHTML = `<div class="admin-job-run-result ${ok ? 'admin-job-run-ok' : 'admin-job-run-err'}">
                <strong>${ok ? '✓ ' + t('admin.jobs.run-success') : '✗ ' + t('admin.jobs.run-error')}</strong>
                <pre class="admin-job-run-pre">${escHtml(msg)}</pre>
                ${logFile ? `<div style="margin-top:0.4rem;font-size:0.8rem;color:var(--accent-gray)">${t('admin.jobs.log-file-label')}: <code>${escHtml(logFile)}</code></div>` : ''}
            </div>`;
        }
        showToast(ok ? t('admin.jobs.run-ok') : (msg || t('admin.jobs.run-failed')), ok ? 'success' : 'error');
    };
    const showErr = (msg) => {
        if (statusEl) { statusEl.style.display = ''; statusEl.innerHTML = `<div class="admin-job-run-result admin-job-run-err"><strong>✗ ${t('admin.jobs.run-error')}</strong><pre class="admin-job-run-pre">${escHtml(msg)}</pre></div>`; }
        else showToast(msg, 'error');
    };

    showRunning();
    const started = await api.call('admin_run_agent_job', { id: job.id }, 'POST');
    if (!started || !started.success) {
        resetBtn();
        showErr(started?.message || t('admin.jobs.start-failed'));
        return;
    }

    // Poll for completion. Cap at ~15 min so a job whose process died mid-run
    // (e.g. a server restart) doesn't poll forever.
    let polls = 0;
    const MAX_POLLS = 450; // 450 × 2s = 15 min
    _jobPollTimer = setInterval(async () => {
        if (++polls > MAX_POLLS) {
            stopJobPoll(); resetBtn();
            showErr(t('admin.jobs.timeout'));
            return;
        }
        const st = await api.call('admin_agent_job_status', { id: job.id });
        if (!st || !st.success || st.state === 'running') return; // keep polling
        stopJobPoll();
        resetBtn();
        const ok = st.state === 'ok';
        showResult(ok, ok ? (st.reply || t('admin.jobs.no-reply')) : (st.error || t('admin.jobs.run-error')), st.log_file);
        await loadAgentJobs();
    }, 2000);
};

const deleteJob = async (job) => {
    const { confirmModal } = await import('../core/utils.js');
    const { icons } = await import('../core/icons.js');
    if (!await confirmModal(t('admin.jobs.del-confirm', { name: job.name }), { confirmLabel: t('btn.delete'), dangerous: true, icon: icons.trash })) return;
    const result = await api.call('admin_delete_agent_job', { id: job.id }, 'POST');
    if (result.success) {
        await loadAgentJobs();
    }
};

// ── LLM Providers tab ─────────────────────────────────────────────────────────
//
// A provider here is a *connection*: wire family, endpoint, key, gateway headers. AI
// users name one and pick their own model, so one key serves every AI user on it and
// rotating it is one edit. The server calls these "connections" because
// llm_providers.json already uses "provider" for the wire-family registry.

let llmConnections = [];

const loadLlmConnections = async () => {
    const container = document.getElementById('admin-llm-list');
    if (container) container.innerHTML = `<p class="admin-loading">${t('admin.users.loading')}</p>`;
    const result = await api.call('admin_get_llm_connections');
    if (result.success) {
        llmConnections = result.data || [];
        renderLlmConnectionList();
    } else if (container) {
        container.innerHTML = `<p class="admin-empty">${t('admin.users.failed')}</p>`;
    }
};

const renderLlmConnectionList = () => {
    const container = document.getElementById('admin-llm-list');
    if (!container) return;
    document.getElementById('admin-llm-add-btn')?.classList.remove('hidden'); // see renderAiUserList

    if (!llmConnections.length) {
        container.innerHTML = `<p class="admin-empty">${t('admin.llm.none')}</p>`;
        return;
    }

    const table = document.createElement('table');
    table.className = 'admin-table';
    table.innerHTML = `<thead><tr><th>${t('admin.col.name')}</th><th>${t('admin.llm.type')}</th><th>${t('admin.col.url')}</th><th>${t('admin.llm.used-by')}</th><th></th></tr></thead>`;
    const tbody = document.createElement('tbody');

    llmConnections.forEach(c => {
        const tr = document.createElement('tr');

        const tdName = document.createElement('td');
        tdName.className = 'admin-td-name';
        tdName.textContent = c.name;
        if (!c.api_key_set) {
            const warn = document.createElement('span');
            warn.className = 'admin-auth-badge';
            warn.style.cssText = 'background:#ed8936;color:#fff;margin-left:0.4rem';
            warn.textContent = t('admin.llm.no-key');
            tdName.appendChild(warn);
        }

        const tdType = document.createElement('td');
        tdType.className = 'admin-log-source';
        tdType.textContent = (c.provider_label || c.provider || '').split(/\s+[—(\/]\s*/)[0];
        tdType.title = c.provider_label || '';

        const tdUrl = document.createElement('td');
        tdUrl.className = 'admin-td-email';
        const urlText = c.api_url || t('admin.llm.url-default');
        tdUrl.textContent = urlText.length > 40 ? urlText.slice(0, 40) + '…' : urlText;
        tdUrl.title = urlText;

        const tdUsed = document.createElement('td');
        tdUsed.textContent = c.used_by?.length ? c.used_by.join(', ') : '—';

        const tdActions = document.createElement('td');
        tdActions.style.cssText = 'white-space:nowrap;display:flex;gap:4px;align-items:center;';
        const editBtn = document.createElement('button');
        editBtn.className = 'btn btn-sm btn-secondary';
        editBtn.textContent = t('admin.btn.edit');
        editBtn.addEventListener('click', () => openLlmConnectionForm(c));
        const delBtn = document.createElement('button');
        delBtn.className = 'btn btn-sm btn-danger admin-del-btn';
        delBtn.title = t('admin.llm.delete-title');
        delBtn.innerHTML = '<svg xmlns="http://www.w3.org/2000/svg" width="12" height="12" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2.5" stroke-linecap="round" stroke-linejoin="round"><line x1="18" y1="6" x2="6" y2="18"/><line x1="6" y1="6" x2="18" y2="18"/></svg>';
        delBtn.addEventListener('click', () => deleteLlmConnection(c));
        tdActions.append(editBtn, delBtn);

        tr.append(tdName, tdType, tdUrl, tdUsed, tdActions);
        tbody.appendChild(tr);
    });

    table.appendChild(tbody);
    container.innerHTML = '';
    container.appendChild(table);
};

const openLlmConnectionForm = async (c) => {
    const container = document.getElementById('admin-llm-list');
    if (!container) return;
    const isNew = !c;
    const providers = await getLlmProviders();
    const curProvider = c?.provider || 'openai';
    const providerOpts = providers.map(p =>
        `<option value="${escHtml(p.id)}" ${curProvider === p.id ? 'selected' : ''}>${escHtml(p.label)}</option>`
    ).join('');
    const urlByProvider = {};
    providers.forEach(p => { if (p.default_url) urlByProvider[p.id] = p.default_url; });

    container.innerHTML = `
        <div class="admin-ai-form">
            <div class="admin-ai-form-section">
                <div class="admin-ai-form-row">
                    <div class="form-group">
                        <label>${t('admin.col.name')}</label>
                        <input type="text" id="llm-f-name" class="form-control" value="${escHtml(c?.name || '')}" placeholder="${t('admin.llm.name-ph')}">
                    </div>
                    <div class="form-group">
                        <label>${t('admin.llm.type')}</label>
                        <select id="llm-f-provider" class="form-control">${providerOpts}</select>
                    </div>
                </div>
                <div class="form-group">
                    <label>${t('admin.ai.url')}</label>
                    <input type="url" id="llm-f-url" class="form-control" value="${escHtml(c?.api_url || '')}" placeholder="${escHtml(urlByProvider[curProvider] || 'https://api.openai.com/v1/chat/completions')}">
                    <p class="form-hint">${t('admin.llm.url-hint')}</p>
                </div>
                <div class="form-group">
                    <label>${t('admin.ai.key')} ${c?.api_key_set ? `<span class="admin-ai-key-set">${t('admin.ai.key-set')}</span>` : ''}</label>
                    <input type="password" id="llm-f-key" class="form-control" autocomplete="new-password" placeholder="${c?.api_key_set ? t('admin.ai.key-ph-keep') : 'sk-…'}">
                    <p class="form-hint">${t('admin.llm.key-hint')}</p>
                </div>
                <div class="form-group">
                    <label>${t('admin.xhdr.label')} <span style="font-weight:400;color:var(--text-muted)">${t('admin.optional')}</span></label>
                    ${extraHeadersFieldHtml('llm-f', c?.extra_headers ?? [])}
                    <p class="form-hint">${t('admin.ai.xhdr-hint')}</p>
                </div>
                ${c?.used_by?.length ? `<p class="form-hint">${escHtml(t('admin.llm.used-by-hint', { names: c.used_by.join(', ') }))}</p>` : ''}
            </div>
            <div class="admin-ai-form-section-header">${t('admin.llm.test-section')}</div>
            <div class="admin-ai-form-section">
                <div class="admin-ai-form-row" style="align-items:flex-end;gap:0.75rem">
                    <div class="form-group" style="flex:1">
                        <label>${t('admin.ai.model')}</label>
                        <input type="text" id="llm-f-test-model" class="form-control" list="llm-f-models" value="${escHtml(c?.models?.[0] || '')}" placeholder="claude-sonnet-5-5">
                        <datalist id="llm-f-models">${(c?.models || []).map(m => `<option value="${escHtml(m)}">`).join('')}</datalist>
                    </div>
                    <button type="button" id="llm-f-test-btn" class="btn btn-secondary" style="margin-bottom:1rem">${t('admin.ai.test-btn')}</button>
                </div>
                <p class="form-hint">${t('admin.llm.test-hint')}</p>
                <div id="llm-f-test-result"></div>
            </div>
            <div class="admin-ai-form-actions">
                <button type="button" id="llm-f-cancel-btn" class="btn btn-secondary">${t('btn.cancel')}</button>
                <button type="button" id="llm-f-save-btn" class="btn btn-green">${t('btn.save')}</button>
            </div>
        </div>`;

    wireExtraHeadersField('llm-f');
    // The URL box is left empty for "the registry default", so changing the type only has
    // to move the placeholder. A typed URL is kept: it is a gateway, and the type says
    // which wire format that gateway speaks.
    const provSel = document.getElementById('llm-f-provider');
    const urlField = document.getElementById('llm-f-url');
    provSel.addEventListener('change', () => {
        urlField.placeholder = urlByProvider[provSel.value] || '';
        if (Object.values(urlByProvider).includes(urlField.value.trim())) urlField.value = '';
    });

    const readForm = () => ({
        name:          document.getElementById('llm-f-name')?.value.trim() || '',
        provider:      provSel.value || 'openai',
        api_url:       urlField.value.trim(),
        api_key:       document.getElementById('llm-f-key')?.value || '',
        extra_headers: JSON.stringify(readExtraHeadersField('llm-f')),
    });

    document.getElementById('llm-f-test-btn').addEventListener('click', async () => {
        const f = readForm();
        const model = document.getElementById('llm-f-test-model')?.value.trim() || '';
        const btn = document.getElementById('llm-f-test-btn');
        const out = document.getElementById('llm-f-test-result');
        if (!model) { showToast(t('admin.ai.test-model-req'), 'error'); return; }
        if (!f.api_key && !c?.api_key_set) { showToast(t('admin.ai.test-key-req'), 'error'); return; }
        btn.disabled = true;
        btn.textContent = t('admin.btn.testing');
        const params = { provider: f.provider, api_url: f.api_url, extra_headers: f.extra_headers, model };
        if (f.api_key) params.api_key = f.api_key;
        if (c?.id) params.id = c.id;
        const res = await api.call('admin_test_llm_connection', params, 'POST');
        btn.disabled = false;
        btn.textContent = t('admin.ai.test-btn');
        out.innerHTML = res.success
            ? `<p style="color:#48bb78;font-size:0.85rem">✓ ${escHtml(t('admin.ai.test-ok', { reply: res.reply }))}</p>`
            : `<p style="color:#fc8181;font-size:0.85rem">✗ ${escHtml(res.message || t('admin.ai.test-failed'))}</p>`;
    });

    document.getElementById('llm-f-cancel-btn').addEventListener('click', () => renderLlmConnectionList());
    document.getElementById('llm-f-save-btn').addEventListener('click', async () => {
        const f = readForm();
        if (!f.name) { showToast(t('admin.llm.name-req'), 'error'); return; }
        const saveBtn = document.getElementById('llm-f-save-btn');
        saveBtn.disabled = true;
        saveBtn.textContent = t('btn.saving');
        const result = await api.call('admin_save_llm_connection', { id: c?.id || '', ...f }, 'POST');
        saveBtn.disabled = false;
        saveBtn.textContent = t('btn.save');
        if (result.success) {
            showToast(t('admin.llm.saved'), 'success');
            await loadLlmConnections();
        } else {
            showToast(result.message || t('admin.err.save'), 'error');
        }
    });

    document.getElementById('admin-llm-add-btn')?.classList.add('hidden');
};

const deleteLlmConnection = async (c) => {
    if (c.used_by?.length) {
        showToast(t('admin.llm.in-use', { names: c.used_by.join(', ') }), 'error');
        return;
    }
    const ok = await confirmModal(t('admin.llm.del-confirm', { name: c.name }), { confirmLabel: t('btn.delete'), dangerous: true });
    if (!ok) return;
    const result = await api.call('admin_delete_llm_connection', { id: c.id }, 'POST');
    if (result.success) {
        showToast(t('admin.llm.deleted', { name: c.name }), 'success');
        await loadLlmConnections();
    } else if (result.in_use) {
        showToast(t('admin.llm.in-use', { names: result.in_use.join(', ') }), 'error');
    } else {
        showToast(result.message || t('admin.err.delete'), 'error');
    }
};

// ── MCP Servers tab ───────────────────────────────────────────────────────────

let mcpServers = [];

const loadMcpServers = async () => {
    const container = document.getElementById('admin-mcp-list');
    if (container) container.innerHTML = `<p class="admin-loading">${t('admin.users.loading')}</p>`;
    const result = await api.call('admin_get_mcp_servers');
    if (result.success) {
        mcpServers = result.data || [];
        renderMcpServerList();
    } else {
        if (container) container.innerHTML = `<p class="admin-empty">${t('admin.users.failed')}</p>`;
    }
};

const renderMcpServerList = () => {
    const container = document.getElementById('admin-mcp-list');
    if (!container) return;
    document.getElementById('admin-mcp-add-btn')?.classList.remove('hidden'); // see renderAiUserList

    if (!mcpServers.length) {
        container.innerHTML = `<p class="admin-empty">${t('admin.mcp.none')}</p>`;
        return;
    }

    const table = document.createElement('table');
    table.className = 'admin-table';
    table.innerHTML = `<thead><tr><th>${t('admin.col.name')}</th><th>${t('admin.col.url')}</th><th>${t('admin.col.auth')}</th><th></th></tr></thead>`;
    const tbody = document.createElement('tbody');

    mcpServers.forEach(s => {
        const tr = document.createElement('tr');

        const tdName = document.createElement('td');
        tdName.className = 'admin-td-name';
        tdName.textContent = s.name;

        const tdUrl = document.createElement('td');
        tdUrl.className = 'admin-td-email';
        tdUrl.textContent = s.url.length > 50 ? s.url.slice(0, 50) + '…' : s.url;
        tdUrl.title = s.url;

        const tdAuth = document.createElement('td');
        tdAuth.innerHTML = s.auth_token_set
            ? `<span class="admin-auth-badge" style="background:#667eea;color:#fff">${t('admin.mcp.auth-token-badge')}</span>`
            : `<span style="color:var(--text-muted);font-size:0.8rem">${t('admin.mcp.auth-none')}</span>`;

        const tdActions = document.createElement('td');
        tdActions.style.cssText = 'white-space:nowrap;display:flex;gap:4px;align-items:center;';

        const editBtn = document.createElement('button');
        editBtn.className = 'btn btn-sm btn-secondary';
        editBtn.textContent = t('admin.btn.edit');
        editBtn.addEventListener('click', () => openMcpServerForm(s));

        const delBtn = document.createElement('button');
        delBtn.className = 'btn btn-sm btn-danger admin-del-btn';
        delBtn.title = t('admin.mcp.delete-title');
        delBtn.innerHTML = '<svg xmlns="http://www.w3.org/2000/svg" width="12" height="12" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2.5" stroke-linecap="round" stroke-linejoin="round"><line x1="18" y1="6" x2="6" y2="18"/><line x1="6" y1="6" x2="18" y2="18"/></svg>';
        delBtn.addEventListener('click', () => deleteMcpServer(s));

        tdActions.append(editBtn, delBtn);
        tr.append(tdName, tdUrl, tdAuth, tdActions);
        tbody.appendChild(tr);
    });

    table.appendChild(tbody);
    container.innerHTML = '';
    container.appendChild(table);
};

const openMcpServerForm = (s) => {
    const container = document.getElementById('admin-mcp-list');
    if (!container) return;
    const isNew = !s;

    container.innerHTML = `
        <div class="admin-ai-form">
            <div class="admin-ai-form-section">
                <div class="form-group">
                    <label>${t('admin.col.name')}</label>
                    <input type="text" id="mcp-f-name" class="form-control" value="${escHtml(s?.name || '')}" placeholder="${t('admin.mcp.name-ph')}">
                </div>
                <div class="form-group">
                    <label>${t('admin.col.url')}</label>
                    <input type="url" id="mcp-f-url" class="form-control" value="${escHtml(s?.url || '')}" placeholder="https://mcp.example.com">
                    <p class="form-hint">${t('admin.mcp.url-hint')}</p>
                </div>
                <div class="form-group">
                    <label>${t('admin.mcp.token-label')} ${s?.auth_token_set ? `<span class="admin-ai-key-set">${t('admin.mcp.token-set')}</span>` : ''}</label>
                    <input type="password" id="mcp-f-token" class="form-control" placeholder="${isNew ? t('admin.mcp.token-ph-new') : t('admin.mcp.token-ph-keep')}">
                </div>
                <div class="form-group">
                    <label>${t('admin.mcp.auth-header-label')}</label>
                    <input type="text" id="mcp-f-auth-header" class="form-control" value="${escHtml(s?.auth_header || 'Authorization')}" placeholder="Authorization">
                    <label style="margin-top:0.5rem">${t('admin.mcp.auth-scheme-label')} <span style="font-weight:400;color:var(--text-muted)">${t('admin.mcp.auth-scheme-suffix')}</span></label>
                    <input type="text" id="mcp-f-auth-prefix" class="form-control" value="${escHtml(s?.auth_prefix ?? 'Bearer')}" placeholder="Bearer">
                    <p class="form-hint">${t('admin.mcp.auth-hint')}</p>
                </div>
                <div class="form-group">
                    <label>${t('admin.xhdr.label')} <span style="font-weight:400;color:var(--text-muted)">${t('admin.optional')}</span></label>
                    ${extraHeadersFieldHtml('mcp-f', s?.extra_headers ?? [])}
                    <p class="form-hint">${t('admin.mcp.xhdr-hint')}</p>
                </div>
                <div class="form-group">
                    <label style="display:flex;align-items:center;gap:0.45rem;font-weight:600;cursor:pointer">
                        <input type="checkbox" id="mcp-f-native" ${s?.wiki_native ? 'checked' : ''} style="width:auto"> ${t('admin.mcp.native-label')}
                    </label>
                    <p class="form-hint">${t('admin.mcp.native-hint')}</p>
                </div>
                <div class="form-group" id="mcp-f-search-group">
                    <label>${t('admin.mcp.search-tool-label')} <span style="font-weight:400;color:var(--text-muted)">${t('admin.optional')}</span></label>
                    <input type="text" id="mcp-f-search-tool" class="form-control" value="${escHtml(s?.search_tool || '')}" placeholder="${t('admin.mcp.search-tool-ph')}">
                    <p class="form-hint">${t('admin.mcp.search-tool-hint')}</p>
                    <label style="margin-top:0.5rem">${t('admin.mcp.search-arg-label')} <span style="font-weight:400;color:var(--text-muted)">${t('admin.optional')}</span></label>
                    <input type="text" id="mcp-f-search-arg" class="form-control" value="${escHtml(s?.search_arg || '')}" placeholder="${t('admin.mcp.search-arg-ph')}">
                    <p class="form-hint">${t('admin.mcp.search-arg-hint')}</p>
                </div>
                <div class="form-group">
                    <label>${t('admin.mcp.instr-label')} <span style="font-weight:400;color:var(--text-muted)">${t('admin.optional')}</span></label>
                    <textarea id="mcp-f-instructions" class="form-control admin-ai-prompt" rows="3"
                        placeholder="${escHtml(t('admin.mcp.instr-ph'))}">${escHtml(s?.instructions || '')}</textarea>
                    <p class="form-hint">${t('admin.mcp.instr-hint')}</p>
                </div>
            </div>
            <div id="mcp-f-test-result" style="margin-bottom:0.5rem"></div>
            <div class="admin-ai-form-actions">
                <button type="button" id="mcp-f-cancel-btn" class="btn btn-secondary">${t('btn.cancel')}</button>
                <button type="button" id="mcp-f-test-btn" class="btn btn-secondary">${t('admin.ai.test-btn')}</button>
                <button type="button" id="mcp-f-save-btn" class="btn btn-green">${t('btn.save')}</button>
            </div>
        </div>`;

    document.getElementById('mcp-f-cancel-btn').addEventListener('click', () => renderMcpServerList());

    wireExtraHeadersField('mcp-f');

    document.getElementById('mcp-f-test-btn').addEventListener('click', async () => {
        const url   = document.getElementById('mcp-f-url')?.value.trim();
        const token = document.getElementById('mcp-f-token')?.value;
        const btn   = document.getElementById('mcp-f-test-btn');
        const out   = document.getElementById('mcp-f-test-result');
        if (!url) { showToast(t('admin.mcp.url-req'), 'error'); return; }
        btn.disabled = true;
        btn.textContent = t('admin.btn.testing');
        const params = {
            url,
            auth_header: document.getElementById('mcp-f-auth-header')?.value.trim() || '',
            auth_prefix: document.getElementById('mcp-f-auth-prefix')?.value ?? '',
            extra_headers: JSON.stringify(readExtraHeadersField('mcp-f')),
        };
        if (token) params.auth_token = token;
        else if (s?.id) params.id = s.id;
        const res = await api.call('admin_test_mcp_server', params, 'POST');
        btn.disabled = false;
        btn.textContent = t('admin.ai.test-btn');
        if (res.success) {
            const tools = res.tools || [];
            const rows  = tools.map(t =>
                `<tr><td style="font-weight:600;vertical-align:top;width:30%;word-break:break-all">${escHtml(t.name)}</td><td style="color:var(--text-muted)">${escHtml(t.description)}</td></tr>`
            ).join('');
            out.innerHTML = `<p style="color:#48bb78;font-size:0.85rem;margin-bottom:${tools.length ? '0.5rem' : '0'}">✓ ${escHtml(t('admin.mcp.test-ok', { n: res.tool_count }))}</p>`
                + (tools.length ? `<div style="max-height:220px;overflow-y:auto"><table class="admin-table">${rows}</table></div>` : '');
        } else {
            out.innerHTML = `<p style="color:#fc8181;font-size:0.85rem">✗ ${escHtml(res.message || t('admin.ai.test-failed'))}</p>`;
        }
    });

    // The per-server search tool/arg only apply to generic (non-wiki) servers.
    const nativeCb    = document.getElementById('mcp-f-native');
    const searchGroup = document.getElementById('mcp-f-search-group');
    const syncSearchGroup = () => {
        searchGroup.style.opacity = nativeCb.checked ? '0.45' : '';
        searchGroup.querySelectorAll('input').forEach(i => { i.disabled = nativeCb.checked; });
    };
    nativeCb.addEventListener('change', syncSearchGroup);
    syncSearchGroup();

    document.getElementById('mcp-f-save-btn').addEventListener('click', () => saveMcpServer(s?.id ?? null));

    document.getElementById('admin-mcp-add-btn')?.classList.add('hidden');
};

const saveMcpServer = async (id) => {
    const name   = document.getElementById('mcp-f-name')?.value.trim();
    const url    = document.getElementById('mcp-f-url')?.value.trim();
    const token  = document.getElementById('mcp-f-token')?.value || '';
    const authHeader = document.getElementById('mcp-f-auth-header')?.value.trim() || '';
    const authPrefix = document.getElementById('mcp-f-auth-prefix')?.value ?? '';
    const extraHeaders = readExtraHeadersField('mcp-f');
    const native = document.getElementById('mcp-f-native')?.checked ? '1' : '0';
    const searchTool = document.getElementById('mcp-f-search-tool')?.value.trim() || '';
    const searchArg  = document.getElementById('mcp-f-search-arg')?.value.trim() || '';
    if (!name) { showToast(t('admin.mcp.name-required'), 'error'); return; }
    if (!url)  { showToast(t('admin.mcp.url-required'), 'error'); return; }

    const saveBtn = document.getElementById('mcp-f-save-btn');
    saveBtn.disabled = true;
    saveBtn.textContent = t('btn.saving');

    const result = await api.call('admin_save_mcp_server',
        { id: id || '', name, url, auth_token: token, auth_header: authHeader, auth_prefix: authPrefix,
          extra_headers: JSON.stringify(extraHeaders),
          wiki_native: native, search_tool: searchTool, search_arg: searchArg,
          instructions: document.getElementById('mcp-f-instructions')?.value ?? '' }, 'POST');
    saveBtn.disabled = false;
    saveBtn.textContent = t('btn.save');

    if (result.success) {
        showToast(t('admin.mcp.saved'), 'success');
        invalidateMcpServers();
        await loadMcpServers();
    } else {
        showToast(result.message || t('admin.mcp.save-failed'), 'error');
    }
};

const deleteMcpServer = async (s) => {
    const ok = await confirmModal(t('admin.mcp.del-confirm', { name: s.name }), { confirmLabel: t('btn.delete'), dangerous: true });
    if (!ok) return;
    const result = await api.call('admin_delete_mcp_server', { id: s.id }, 'POST');
    if (result.success) {
        showToast(t('admin.mcp.deleted'), 'success');
        invalidateMcpServers();
        await loadMcpServers();
    } else {
        showToast(result.message || t('admin.mcp.delete-failed'), 'error');
    }
};

const testMcpServer = async (s, btn) => {
    const orig = btn.textContent;
    btn.disabled = true;
    btn.textContent = '…';
    const res = await api.call('admin_test_mcp_server', { id: s.id }, 'POST');
    btn.disabled = false;
    btn.textContent = orig;

    const existing = btn.parentElement.querySelector('.mcp-test-result');
    if (existing) existing.remove();

    const panel = document.createElement('div');
    panel.className = 'mcp-test-result';
    panel.style.cssText = 'margin-top:6px;font-size:0.8rem;';

    if (res.success) {
        const tools = res.tools || [];
        const rows  = tools.map(t =>
            `<tr><td style="font-weight:600;vertical-align:top;width:30%;word-break:break-all">${escHtml(t.name)}</td><td style="color:var(--text-muted)">${escHtml(t.description)}</td></tr>`
        ).join('');
        panel.innerHTML = `<span style="color:#48bb78">✓ ${escHtml(t('admin.mcp.test-count', { n: res.tool_count }))}</span>`
            + (tools.length ? `<div style="max-height:180px;overflow-y:auto;margin-top:6px"><table class="admin-table">${rows}</table></div>` : '');
    } else {
        panel.innerHTML = `<span style="color:#fc8181">✗ ${escHtml(res.message || t('admin.ai.test-failed'))}</span>`;
    }

    btn.parentElement.appendChild(panel);
};

// ── Deleted Pages tab ─────────────────────────────────────────────────────────

const loadDeletedPages = async () => {
    const container = document.getElementById('admin-deleted-list');
    const countEl   = document.getElementById('admin-deleted-count');
    if (!container) return;
    container.innerHTML = `<p class="admin-empty">${t('admin.deleted.loading')}</p>`;

    const res = await api.call('git_deleted_files');
    if (!res.success) {
        container.innerHTML = `<p class="admin-empty">${t('admin.deleted.failed')}</p>`;
        return;
    }
    const items = res.data || [];
    if (countEl) countEl.textContent = t('admin.deleted.count', { n: items.length });

    if (!items.length) {
        container.innerHTML = `<p class="admin-empty">${t('admin.deleted.none')}</p>`;
        return;
    }

    container.innerHTML = '';
    const table = document.createElement('table');
    table.className = 'admin-table';
    table.innerHTML = `<thead><tr>
        <th>${t('admin.deleted.col-path')}</th>
        <th>${t('admin.deleted.col-deleted')}</th>
        <th>${t('admin.deleted.col-by')}</th>
        <th>${t('admin.deleted.col-commit')}</th>
        <th></th>
    </tr></thead>`;
    const tbody = document.createElement('tbody');

    items.forEach(item => {
        const tr = document.createElement('tr');
        const date = new Date(item.timestamp * 1000).toLocaleString([], { dateStyle: 'medium', timeStyle: 'short' });
        tr.innerHTML = `
            <td class="admin-deleted-path">${escHtml(item.path)}</td>
            <td class="admin-deleted-date">${escHtml(date)}</td>
            <td>${escHtml(item.author)}</td>
            <td><code title="${escHtml(item.message)}">${escHtml(item.short_hash)}</code></td>
            <td></td>
        `;
        const restoreBtn = document.createElement('button');
        restoreBtn.className = 'btn btn-sm btn-secondary';
        restoreBtn.textContent = t('admin.deleted.restore-btn');
        restoreBtn.addEventListener('click', async () => {
            const confirmed = await confirmModal(
                t('admin.deleted.restore-confirm', { path: item.path }),
                { confirmLabel: t('admin.deleted.restore-btn'), icon: null }
            );
            if (!confirmed) return;
            restoreBtn.disabled = true;
            const r = await api.call('git_restore_deleted', { file: item.path, hash: item.hash }, 'POST');
            if (r.success) {
                showToast(t('admin.deleted.restore-done', { path: item.path }), 'success');
                loadDeletedPages();
            } else {
                showToast(r.message || t('admin.deleted.restore-failed'), 'error');
                restoreBtn.disabled = false;
            }
        });
        tr.lastElementChild.appendChild(restoreBtn);
        tbody.appendChild(tr);
    });

    table.appendChild(tbody);
    container.appendChild(table);
};

// ── Index Pages tab ───────────────────────────────────────────────────────────

const loadReindexPane = () => {
    const sel = document.getElementById('admin-reindex-space');
    if (!sel) return;
    sel.innerHTML = `<option value="">${t('admin.reindex.all-spaces')}</option>`;
    allSpaces.forEach(s => {
        const opt = document.createElement('option');
        opt.value = s;
        opt.textContent = s;
        sel.appendChild(opt);
    });
};

const runReindex = async () => {
    const btn         = document.getElementById('admin-reindex-btn');
    const selectedSpace = document.getElementById('admin-reindex-space')?.value || '';
    const spacesToRun = selectedSpace ? [selectedSpace] : (allSpaces.length ? allSpaces : ['']);

    btn.disabled = true;

    // Build and show the progress modal
    const overlay = document.createElement('div');
    overlay.className = 'reindex-modal-overlay';
    overlay.innerHTML = `
        <div class="reindex-modal">
            <div class="reindex-modal-header">
                <span class="reindex-modal-title">${t('admin.reindex.modal-title')}</span>
                <span id="reindex-progress-text" class="reindex-progress-text">${t('admin.reindex.progress', { done: 0, total: spacesToRun.length })}</span>
            </div>
            <div class="reindex-progress-bar-wrap">
                <div id="reindex-progress-fill" class="reindex-progress-fill" style="width:0%"></div>
            </div>
            <div id="reindex-log" class="reindex-log"></div>
            <div id="reindex-footer" class="reindex-modal-footer hidden">
                <span id="reindex-summary" class="reindex-summary"></span>
                <button id="reindex-close-btn" class="btn btn-secondary">${t('btn.close')}</button>
            </div>
        </div>`;
    document.body.appendChild(overlay);

    const logEl      = overlay.querySelector('#reindex-log');
    const fillEl     = overlay.querySelector('#reindex-progress-fill');
    const progressEl = overlay.querySelector('#reindex-progress-text');
    const footer     = overlay.querySelector('#reindex-footer');
    const summary    = overlay.querySelector('#reindex-summary');
    overlay.querySelector('#reindex-close-btn').addEventListener('click', () => overlay.remove());

    const addLogRow = (space, status, detail, isErr = false) => {
        const row = document.createElement('div');
        row.className = 'reindex-log-row' + (isErr ? ' reindex-log-err' : '');
        row.innerHTML = `<span class="reindex-log-icon">${isErr ? '✗' : '✓'}</span>
            <span class="reindex-log-space">${escHtml(space || '(root)')}</span>
            <span class="reindex-log-detail">${escHtml(detail)}</span>`;
        logEl.appendChild(row);
        logEl.scrollTop = logEl.scrollHeight;
    };

    const addSpinner = (space) => {
        const row = document.createElement('div');
        row.className = 'reindex-log-row reindex-log-active';
        row.id = 'reindex-current-row';
        row.innerHTML = `<span class="reindex-log-spinner"></span>
            <span class="reindex-log-space">${escHtml(space || '(root)')}</span>
            <span class="reindex-log-detail reindex-log-muted">indexing…</span>`;
        logEl.appendChild(row);
        logEl.scrollTop = logEl.scrollHeight;
        return row;
    };

    let totalPages = 0;
    let errorCount = 0;

    for (let i = 0; i < spacesToRun.length; i++) {
        const s = spacesToRun[i];
        progressEl.textContent = t('admin.reindex.progress', { done: i, total: spacesToRun.length });
        fillEl.style.width = `${Math.round((i / spacesToRun.length) * 100)}%`;

        const spinnerRow = addSpinner(s);
        const params = s ? { space: s } : {};
        const res = await api.call('admin_reindex', params);
        spinnerRow.remove();

        if (res.success) {
            let detail = t('admin.reindex.space-ok', { n: res.count });
            if (res.sqlite_error) detail += ` · ${t('admin.reindex.fts-error')}: ${res.sqlite_error}`;
            else if (res.sqlite_count !== null) detail += ` · ${t('admin.reindex.fts-ok', { n: res.sqlite_count })}`;
            if (res.users_cleaned) detail += ` · ${t('admin.reindex.users-cleaned', { n: res.users_cleaned })}`;
            addLogRow(s, 'ok', detail);
            totalPages += res.count;
        } else {
            addLogRow(s, 'err', t('admin.reindex.space-err', { error: res.message || '?' }), true);
            errorCount++;
        }
    }

    fillEl.style.width = '100%';
    progressEl.textContent = t('admin.reindex.progress', { done: spacesToRun.length, total: spacesToRun.length });

    const summaryText = spacesToRun.length > 1
        ? t('admin.reindex.modal-done', { n: totalPages, spaces: spacesToRun.length })
        : t('admin.reindex.modal-done-one', { n: totalPages });
    summary.textContent = summaryText;
    footer.classList.remove('hidden');

    btn.disabled = false;
};

// ── Init ──────────────────────────────────────────────────────────────────────

export const init = () => {
    if (!document.getElementById('admin-btn')) return;

    const openAdmin = async () => {
        document.getElementById('admin-lightbox').classList.remove('hidden');
        switchGroup('users');
        markDirty(false);
        await loadUsers();
        // Load request count for badge without switching to that tab.
        const res = await api.call('admin_get_user_requests');
        if (res.success) { requests = res.data || []; updateRequestsBadge(); }
    };

    document.getElementById('admin-btn').addEventListener('click', (e) => { e.preventDefault(); openAdmin(); });

    // Opened on a given tab from elsewhere — the setup checklist's "Set it up" buttons:
    // `wiki:open-admin` with { tab, action }, action 'new' opening that tab's add form.
    const NEW_FORMS = { ai: () => openAiUserForm(null), llm: () => openLlmConnectionForm(null),
                        workflows: () => document.getElementById('admin-workflows-add-btn')?.click() };
    // The setup wizard added a provider: the list, if it is the one showing, is out of date.
    window.addEventListener('wiki:llm-connections-changed', () => {
        if (!document.getElementById('admin-pane-llm')?.classList.contains('hidden')) loadLlmConnections();
    });
    window.addEventListener('wiki:open-admin', async (e) => {
        const { tab, action } = e.detail || {};
        await openAdmin();
        const group = Object.keys(TAB_GROUPS).find(g => TAB_GROUPS[g].includes(tab));
        if (!group) return;
        lastTabInGroup[group] = tab;
        switchGroup(group);
        await tabLoad;
        if (action === 'new') NEW_FORMS[tab]?.();
    });

    document.getElementById('admin-lightbox-close-btn').addEventListener('click', () => {
        document.getElementById('admin-lightbox').classList.add('hidden');
        stopJobPoll(); // the job keeps running server-side; just stop the live poll
    });
    // Intentionally no backdrop-click-to-close: the admin lightbox holds forms with
    // unsaved edits, so it closes only via the "×" button to avoid losing work to a
    // stray click outside it.

    document.querySelectorAll('.admin-group').forEach(grp =>
        grp.addEventListener('click', () => switchGroup(grp.dataset.group)));
    document.querySelectorAll('.admin-tab').forEach(tab =>
        tab.addEventListener('click', () => switchTab(tab.dataset.tab)));
    initWorkflows();
    initSkills();

    document.getElementById('admin-audit-refresh-btn')?.addEventListener('click', loadAuditPane);
    document.getElementById('admin-audit-date')?.addEventListener('change', loadAuditEntries);
    document.getElementById('admin-audit-user')?.addEventListener('change', loadAuditEntries);
    document.getElementById('admin-audit-enabled')?.addEventListener('change', async (e) => {
        const on = e.target.checked;
        e.target.disabled = true;
        const res = await api.call('admin_set_audit_enabled', { enabled: on ? '1' : '0' }, 'POST');
        e.target.disabled = false;
        if (!res.success) { e.target.checked = !on; showToast(res.message || t('admin.audit.save-failed'), 'error'); return; }
        showToast(on ? t('admin.audit.on') : t('admin.audit.off'), 'success');
        loadAuditPane();
    });

    document.getElementById('admin-save-btn').addEventListener('click', saveUsers);

    document.getElementById('admin-ai-add-btn')?.addEventListener('click', () => openAiUserForm(null));
    document.getElementById('admin-api-add-btn')?.addEventListener('click', () => openApiAccountForm(null));
    document.getElementById('admin-jobs-add-btn')?.addEventListener('click', () => openJobForm(null));
    document.getElementById('admin-oneoff-refresh-btn')?.addEventListener('click', () => loadOneoffJobs());
    document.getElementById('admin-mcp-add-btn')?.addEventListener('click', () => openMcpServerForm(null));
    document.getElementById('admin-llm-add-btn')?.addEventListener('click', () => openLlmConnectionForm(null));

    // OTP-specific UI
    // Access requests come from SSO sign-ins; without SSO there are none to review.
    if (window.WIKI_AUTH_MODE === 'email' || window.WIKI_AUTH_MODE === 'password') {
        const reqTab = document.querySelector('.admin-tab[data-tab="requests"]');
        if (reqTab) { reqTab.dataset.unavailable = '1'; reqTab.classList.add('hidden'); }
    }
    if (['email', 'sso+email', 'password'].includes(window.WIKI_AUTH_MODE)) {
        document.getElementById('admin-otp-add-btn')?.classList.remove('hidden');
    }
    document.getElementById('admin-otp-add-btn')?.addEventListener('click', () => {
        users.push({ uid: 0, name: '', otpEmail: '', role: 'editor', auth: 'otp', sso: false, spaces: null });
        markDirty();
        renderUsers();
        // Focus the last name input
        const inputs = document.querySelectorAll('#admin-users-table .admin-inline-input');
        if (inputs.length) inputs[inputs.length - 2]?.focus();
    });

    // Close spaces dropdowns on outside click
    document.addEventListener('click', (e) => {
        if (!e.target.closest('.admin-spaces-wrap')) {
            document.querySelectorAll('.admin-spaces-dropdown').forEach(d => d.classList.add('hidden'));
        }
    });

    document.getElementById('admin-log-date').addEventListener('change', (e) => loadLogContent(e.target.value));
    document.getElementById('admin-log-refresh-btn').addEventListener('click', () => {
        const sel = document.getElementById('admin-log-date');
        if (sel.value) loadLogContent(sel.value); else loadLogFiles();
    });

    document.getElementById('admin-diag-email-btn')?.addEventListener('click', async (e) => {
        const btn = e.currentTarget;
        const statusEl = document.getElementById('admin-diag-email-status');
        btn.disabled = true;
        btn.textContent = t('admin.diag.sending');
        if (statusEl) statusEl.innerHTML = '';
        const result = await api.call('admin_send_test_email', {}, 'POST');
        btn.disabled = false;
        btn.textContent = t('admin.diag.email-btn');
        if (statusEl) {
            statusEl.innerHTML = result.success
                ? `<span class="admin-diag-ok">${result.message}</span>`
                : `<span class="admin-diag-err">${result.message || t('admin.err.email')}</span>`;
        }
    });

    document.querySelectorAll('.admin-diag-refresh-btn').forEach(btn => {
        btn.addEventListener('click', () =>
            loadDiagLog(btn.dataset.logType, btn.dataset.output));
    });

    document.getElementById('admin-reindex-btn')?.addEventListener('click', runReindex);

    document.getElementById('admin-diag-error-log-select')?.addEventListener('change', e => {
        if (e.target.value) loadErrorLogContent(e.target.value);
    });
    document.getElementById('admin-diag-error-log-refresh-btn')?.addEventListener('click', () => {
        const sel = document.getElementById('admin-diag-error-log-select');
        if (sel?.value) loadErrorLogContent(sel.value); else loadErrorLogFiles();
    });
};
