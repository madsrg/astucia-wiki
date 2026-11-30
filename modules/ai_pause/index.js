// Astucia Wiki — Copyright (C) 2026 Mads Rotwitt
// Free software under the GNU GPL v3 or later. See LICENSE for the full notice,
// or <https://www.gnu.org/licenses/>. Distributed WITHOUT ANY WARRANTY.
/**
 * The banner administrators see while all AI users are paused (US-0027).
 *
 * The switch is in Admin → AI Users; this is what keeps a pause from being forgotten. A
 * paused wiki looks exactly like a quiet one — no replies, no jobs — so whoever paused it,
 * and every other administrator, is told on every page until it is lifted, with Resume
 * right there.
 *
 * Administrators only: the state comes from the admin-only `admin_ai_pause`, and nobody
 * else can do anything about it (a person's mention gets its own notice in the thread).
 * Fetched at load, re-read every few minutes through `api.background()` (so the poll does
 * not hold the session open), and updated at once by the `wiki:ai-pause` event the admin
 * panel fires after changing it.
 */
import { api } from '../core/api.js';
import { showToast } from '../core/utils.js';
import { t } from '../i18n/index.js';

const POLL_MS = 300000;
let _bar = null;
let _state = null;

const render = () => {
    if (!_state) { _bar?.remove(); _bar = null; return; }
    if (!_bar) {
        _bar = document.createElement('div');
        _bar.id = 'ai-pause-banner';
        _bar.className = 'ai-pause-banner';
        _bar.setAttribute('role', 'status');
        // Above the app, beside the environment banner: the one place no view replaces.
        const app = document.querySelector('.app-container');
        app ? app.before(_bar) : document.body.prepend(_bar);
    }
    const when = _state.at ? new Date(_state.at).toLocaleString() : '';
    _bar.innerHTML = '';
    const text = document.createElement('span');
    text.textContent = t('aipause.banner', { name: _state.by || '—', time: when });
    const btn = document.createElement('button');
    btn.type = 'button';
    btn.className = 'btn btn-sm';
    btn.id = 'ai-pause-resume';
    btn.textContent = t('aipause.resume');
    btn.addEventListener('click', async () => {
        btn.disabled = true;
        const res = await api.call('admin_ai_pause', { paused: '0' }, 'POST');
        if (!res.success) { btn.disabled = false; showToast(res.message || t('admin.ai.pause-failed'), 'error'); return; }
        showToast(t('admin.ai.resumed-toast'), 'success');
        document.dispatchEvent(new CustomEvent('wiki:ai-pause', { detail: { paused: res.paused || null } }));
    });
    _bar.append(text, btn);
};

const refresh = async () => {
    if (document.hidden) return;
    const res = await api.background('admin_ai_pause');
    if (res?.success) { _state = res.paused || null; render(); }
};

export function init() {
    if (window.WIKI_ROLE !== 'admin') return;
    document.addEventListener('wiki:ai-pause', (e) => { _state = e.detail?.paused || null; render(); });
    refresh();
    setInterval(refresh, POLL_MS);
    document.addEventListener('visibilitychange', () => { if (!document.hidden) refresh(); });
}
