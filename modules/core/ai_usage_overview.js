// Astucia Wiki — Copyright (C) 2026 Mads Rotwitt
// Free software under the GNU GPL v3 or later. See LICENSE for the full notice,
// or <https://www.gnu.org/licenses/>. Distributed WITHOUT ANY WARRANTY.
//
// The /aiTokenUsage command: tokens used per AI user over the last seven days, today
// last, beside each AI user's daily limit and the wiki-wide one. Input + output tokens,
// which is what the limits count (ai_usage.php). Shared by team chat and Page Chat.
// Editors and admins only — the server refuses anyone else.

import { api } from './api.js';
import { confirmModal, showToast } from './utils.js';
import { t } from '../i18n/index.js';

const esc = (s) => String(s ?? '').replace(/[&<>"]/g, c => ({ '&': '&amp;', '<': '&lt;', '>': '&gt;', '"': '&quot;' }[c]));

// 12.4K in the cell, the exact number on hover: seven days side by side need short numbers.
const compact = new Intl.NumberFormat(undefined, { notation: 'compact', maximumFractionDigits: 1 });
const exact   = new Intl.NumberFormat();
const num = (n) => n ? `<span title="${esc(exact.format(n))}">${esc(compact.format(n))}</span>`
                     : `<span class="ai-usage-zero">0</span>`;
const limitCell = (n) => n ? `<span title="${esc(exact.format(n))}">${esc(compact.format(n))}</span>`
                           : `<span class="ai-usage-zero">${esc(t('chat.cmd.ai-usage-no-limit'))}</span>`;

const dayLabel = (iso, isToday) => {
    if (isToday) return t('chat.cmd.ai-usage-today');
    const d = new Date(iso + 'T12:00:00');   // noon: no time zone can move it to another date
    return new Intl.DateTimeFormat(undefined, { weekday: 'short', day: 'numeric' }).format(d);
};

/** Pure: the table markup from the report. Exported for testing. */
export const buildAiUsageHtml = (rep) => {
    const dates = rep.dates || [];
    const last = dates.length - 1;
    const head = dates.map((d, i) => `<th class="num">${esc(dayLabel(d, i === last))}</th>`).join('');
    const rows = (rep.rows || []).map(r => {
        // Today's cell is marked when it has reached the AI user's own limit.
        const cells = r.days.map((v, i) =>
            `<td class="num${i === last && r.limit && v >= r.limit ? ' ai-usage-over' : ''}">${num(v)}</td>`).join('');
        const name = r.name ? `#${esc(r.name)}` : esc(t('chat.cmd.ai-usage-removed', { uid: r.uid }));
        const off  = r.disabled ? ` <span class="ai-off-badge">${esc(t('ai.disabled-badge'))}</span>` : '';
        return `<tr${r.disabled ? ' class="ai-off-row"' : ''}><td>${name}${off}</td>${cells}<td class="num">${num(r.total)}</td><td class="num">${limitCell(r.limit)}</td></tr>`;
    }).join('');
    const totals = rep.totals || [];
    const sum = totals.reduce((a, b) => a + b, 0);
    const foot = totals.map((v, i) =>
        `<td class="num${i === last && rep.wiki_limit && v >= rep.wiki_limit ? ' ai-usage-over' : ''}">${num(v)}</td>`).join('');
    const today = totals[last] || 0;
    const summary = rep.wiki_limit
        ? t('chat.cmd.ai-usage-wiki-limit', { limit: exact.format(rep.wiki_limit), used: exact.format(today),
                                              pct: Math.min(999, Math.round(today * 100 / rep.wiki_limit)) })
        : t('chat.cmd.ai-usage-wiki-none', { used: exact.format(today) });
    return `<p class="ai-usage-summary">${esc(summary)}</p>
    <table class="ai-users-table ai-usage-table">
        <thead><tr><th>${esc(t('chat.cmd.ai-users-col-user'))}</th>${head}
            <th class="num">${esc(t('chat.cmd.ai-usage-col-total'))}</th>
            <th class="num">${esc(t('chat.cmd.ai-usage-col-limit'))}</th></tr></thead>
        <tbody>${rows}</tbody>
        <tfoot><tr><td>${esc(t('chat.cmd.ai-usage-all'))}</td>${foot}<td class="num">${num(sum)}</td><td class="num">${limitCell(rep.wiki_limit)}</td></tr></tfoot>
    </table>
    <p class="form-hint">${esc(t('chat.cmd.ai-usage-hint'))}</p>`;
};

export const showAiUsageOverview = async () => {
    const res = await api.call('ai_token_usage');
    if (!res.success) { showToast(res.message || t('chat.cmd.ai-usage-failed'), 'error'); return; }
    await confirmModal(t('chat.cmd.ai-usage-title'), {
        messageHtml: buildAiUsageHtml(res.data || {}),
        confirmLabel: t('chat.cmd.ai-users-close'),
        hideCancel: true,
    });
};
