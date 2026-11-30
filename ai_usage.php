<?php
// Astucia Wiki — Copyright (C) 2026 Mads Rotwitt
// Free software under the GNU GPL v3 or later. See LICENSE for the full notice,
// or <https://www.gnu.org/licenses/>. Distributed WITHOUT ANY WARRANTY.
//
// =================================================================
// AI token usage and daily limits
// =================================================================
// Every LLM call an AI user makes adds its tokens here — input + output, since in a tool
// loop the whole conversation is re-sent on each call and input is most of the bill. Kept
// per AI user per day (server time zone) in WIKI_SYSTEM_DATA/ai_usage.json, under a lock:
// the web request, the cron runner's slots and a workflow run all write it.
//
// Two limits, both tokens per day, 0 = none:
//   - wiki-wide, settings.json → ai_daily_token_limit (Admin → AI Users)
//   - per AI user, ai_config.daily_token_limit (its form)
//
// **Checked when a run starts, never during one** (decided 2026-11-25): a run that has
// started finishes, so a limit can be overshot by up to one run. Each start route asks
// wiki_ai_limit_block() and says so in its own way — a notice in the thread, a refused
// /aiJob, a skipped schedule or workflow action — and run_agent_job() asks again as a
// backstop for whatever was queued before the limit was reached.
//
// The first time a limit stops a run on a given day, the administrator is emailed once.
// =================================================================

require_once __DIR__ . '/settings.php';
require_once __DIR__ . '/mailer.php';
require_once __DIR__ . '/service_auth.php';   // wiki_ai_paused()

/** How many days of usage are kept. /aiTokenUsage shows seven. */
const WIKI_AI_USAGE_KEEP_DAYS = 31;

function wiki_ai_usage_file(): string {
    return WIKI_SYSTEM_DATA . 'ai_usage.json';
}

function wiki_ai_usage_today(): string {
    return date('Y-m-d');
}

/** The usage file, decoded: ['days' => [date => [uid => [in, out, calls]]], 'notified' => [date => [scope…]]]. */
function wiki_ai_usage_read(): array {
    $raw = @file_get_contents(wiki_ai_usage_file());
    $d = $raw ? json_decode($raw, true) : null;
    if (!is_array($d)) $d = [];
    $d['days']     = is_array($d['days'] ?? null) ? $d['days'] : [];
    $d['notified'] = is_array($d['notified'] ?? null) ? $d['notified'] : [];
    return $d;
}

/** A locked read-modify-write of the usage file. $fn gets the data by reference. */
function wiki_ai_usage_mutate(callable $fn) {
    $file = wiki_ai_usage_file();
    $fh = @fopen($file, 'c+');
    if (!$fh) return null;
    flock($fh, LOCK_EX);
    $raw = stream_get_contents($fh);
    $d = $raw ? json_decode($raw, true) : null;
    if (!is_array($d)) $d = [];
    $d['days']     = is_array($d['days'] ?? null) ? $d['days'] : [];
    $d['notified'] = is_array($d['notified'] ?? null) ? $d['notified'] : [];
    $out = $fn($d);
    // Keep the last WIKI_AI_USAGE_KEEP_DAYS days; the dates sort as strings.
    $cut = date('Y-m-d', strtotime('-' . (WIKI_AI_USAGE_KEEP_DAYS - 1) . ' days'));
    foreach (['days', 'notified'] as $k) {
        foreach (array_keys($d[$k]) as $day) if ($day < $cut) unset($d[$k][$day]);
        ksort($d[$k]);
    }
    ftruncate($fh, 0);
    rewind($fh);
    fwrite($fh, json_encode($d, JSON_PRETTY_PRINT));
    fflush($fh);
    flock($fh, LOCK_UN);
    fclose($fh);
    return $out;
}

/** Add one LLM call's tokens to an AI user's count for today. */
function wiki_ai_usage_add(int $uid, int $in, int $out): void {
    if (!defined('WIKI_SYSTEM_DATA')) return;
    $in = max(0, $in);
    $out = max(0, $out);
    wiki_ai_usage_mutate(function (array &$d) use ($uid, $in, $out) {
        $day = wiki_ai_usage_today();
        $row = $d['days'][$day][(string)$uid] ?? ['in' => 0, 'out' => 0, 'calls' => 0];
        $row['in'] += $in;
        $row['out'] += $out;
        $row['calls'] += 1;
        $d['days'][$day][(string)$uid] = $row;
    });
}

/** Tokens (in + out) used today — by one AI user, or by all of them when $uid is null. */
function wiki_ai_usage_used_today(?int $uid = null, ?array $data = null): int {
    $day = ($data ?? wiki_ai_usage_read())['days'][wiki_ai_usage_today()] ?? [];
    $sum = 0;
    foreach ($day as $u => $row) {
        if ($uid !== null && (string)$u !== (string)$uid) continue;
        $sum += (int)($row['in'] ?? 0) + (int)($row['out'] ?? 0);
    }
    return $sum;
}

/** The wiki-wide daily limit in tokens; 0 = none. */
function wiki_ai_daily_limit(): int {
    return max(0, (int)wiki_setting('ai_daily_token_limit', 0));
}

/** An AI user's own daily limit in tokens; 0 = none. */
function wiki_ai_user_daily_limit(array $ai_user): int {
    return max(0, (int)($ai_user['ai_config']['daily_token_limit'] ?? 0));
}

/**
 * Whether a daily limit stops this AI user from starting a run now: null when it may run,
 * else ['scope' => 'paused'|'wiki'|'user', 'limit' => tokens, 'used' => tokens]. `paused` is
 * "Pause all AI users" (wiki_ai_paused(), service_auth.php). The AI user's own
 * limit is checked first, since it is the narrower answer to "why did it not run". The
 * first block of the day for a scope emails the administrator.
 */
function wiki_ai_limit_block(array $ai_user): ?array {
    if (!defined('WIKI_SYSTEM_DATA')) return null;
    // Paused (US-0027) is answered first and through this same function, so every start
    // route — which already asks it and says so in its own way — stops for the pause too.
    // No email: the administrator is the one who paused.
    if (wiki_ai_paused()) return ['scope' => 'paused', 'limit' => 0, 'used' => 0];
    $uid = (int)($ai_user['uid'] ?? 0);
    $user_limit = wiki_ai_user_daily_limit($ai_user);
    $wiki_limit = wiki_ai_daily_limit();
    if (!$user_limit && !$wiki_limit) return null;
    $data = wiki_ai_usage_read();
    $block = null;
    if ($user_limit && ($used = wiki_ai_usage_used_today($uid, $data)) >= $user_limit) {
        $block = ['scope' => 'user', 'limit' => $user_limit, 'used' => $used];
    } elseif ($wiki_limit && ($used = wiki_ai_usage_used_today(null, $data)) >= $wiki_limit) {
        $block = ['scope' => 'wiki', 'limit' => $wiki_limit, 'used' => $used];
    }
    if ($block) wiki_ai_limit_notify($ai_user, $block);
    return $block;
}

/** The refusal in plain English — for errors, logs and the fallback of a chat notice. */
function wiki_ai_limit_text(array $ai_user, array $block): string {
    $n = fn(int $v) => number_format($v);
    $name = (string)($ai_user['name'] ?? 'AI');
    if ($block['scope'] === 'paused') return wiki_ai_paused_text();
    return $block['scope'] === 'user'
        ? "AI User {$name} has reached its daily token limit ({$n($block['used'])} of {$n($block['limit'])} tokens). It can run again tomorrow, or when an administrator raises the limit."
        : "The wiki has reached its daily AI token limit ({$n($block['used'])} of {$n($block['limit'])} tokens), so {$name} was not started. AI users can run again tomorrow, or when an administrator raises the limit.";
}

/** Email the administrator the first time a limit stops a run on a given day. */
function wiki_ai_limit_notify(array $ai_user, array $block): void {
    $scope = $block['scope'] === 'user' ? 'user:' . (int)($ai_user['uid'] ?? 0) : 'wiki';
    $first = wiki_ai_usage_mutate(function (array &$d) use ($scope) {
        $day = wiki_ai_usage_today();
        $seen = $d['notified'][$day] ?? [];
        if (in_array($scope, $seen, true)) return false;
        $d['notified'][$day] = array_merge($seen, [$scope]);
        return true;
    });
    if (!$first || !defined('ADMIN_EMAIL') || !ADMIN_EMAIL || !is_mail_configured()) return;
    $title = defined('APP_TITLE') ? APP_TITLE : 'Astucia Wiki';
    $subject = $title . ' — ' . ($block['scope'] === 'user'
        ? 'AI User ' . ($ai_user['name'] ?? 'AI') . ' reached its daily token limit'
        : 'the daily AI token limit was reached');
    $body = '<p>' . htmlspecialchars(wiki_ai_limit_text($ai_user, $block)) . '</p>'
          . '<p>Runs that had already started were allowed to finish. New runs are refused until midnight '
          . '(server time), unless the limit is raised in Admin → AI Users. Type <code>/aiTokenUsage</code> '
          . 'in a chat to see the usage of the last seven days.</p>';
    @send_email(ADMIN_EMAIL, 'Admin', $subject, $body);
}

/**
 * The last $days days of usage, for /aiTokenUsage and the admin panel: the dates (oldest
 * first, today last), one row per AI user that exists or used tokens in that period, the
 * totals, and the limits.
 */
function wiki_ai_usage_report(array $users, int $days = 7): array {
    $data = wiki_ai_usage_read();
    $dates = [];
    for ($i = $days - 1; $i >= 0; $i--) $dates[] = date('Y-m-d', strtotime("-{$i} days"));
    $rows = [];
    foreach ($users as $u) {
        if (empty($u['is_ai'])) continue;
        $rows[(string)(int)$u['uid']] = ['uid' => (int)$u['uid'], 'name' => (string)($u['name'] ?? ''),
            'disabled' => !empty($u['disabled']), 'limit' => wiki_ai_user_daily_limit($u), 'days' => []];
    }
    $totals = array_fill_keys($dates, 0);
    foreach ($dates as $day) {
        foreach ($data['days'][$day] ?? [] as $uid => $r) {
            $t = (int)($r['in'] ?? 0) + (int)($r['out'] ?? 0);
            // An AI user removed since keeps its usage: it was spent.
            $rows[(string)$uid] ??= ['uid' => (int)$uid, 'name' => '', 'disabled' => false, 'limit' => 0, 'days' => []];
            $rows[(string)$uid]['days'][$day] = $t;
            $totals[$day] += $t;
        }
    }
    foreach ($rows as &$r) {
        $r['days'] = array_map(fn($d) => (int)($r['days'][$d] ?? 0), $dates);
        $r['total'] = array_sum($r['days']);
    }
    unset($r);
    $rows = array_values($rows);
    usort($rows, fn($a, $b) => strnatcasecmp($a['name'], $b['name']));
    return ['dates' => $dates, 'rows' => $rows, 'totals' => array_values($totals),
            'wiki_limit' => wiki_ai_daily_limit()];
}
