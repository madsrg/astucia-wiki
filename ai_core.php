<?php
// Astucia Wiki — Copyright (C) 2026 Mads Rotwitt
// Free software under the GNU GPL v3 or later. See LICENSE for the full notice,
// or <https://www.gnu.org/licenses/>. Distributed WITHOUT ANY WARRANTY.
// =================================================================
// AI CORE — Self-contained agent job runner
// Requires: config.php (for PAGES_DIR, WIKI_SYSTEM_DATA), indexer.php
// =================================================================

require_once __DIR__ . '/llm_providers.php';
require_once __DIR__ . '/llm_connections.php';   // wiki_ai_effective_config()
require_once __DIR__ . '/frontmatter.php';
require_once __DIR__ . '/memory.php';
require_once __DIR__ . '/skills.php';
require_once __DIR__ . '/space_settings.php';
require_once __DIR__ . '/taxonomy.php';   // wiki_space_rules_prompt() describes it
require_once __DIR__ . '/wiki_ai_tools.php';
require_once __DIR__ . '/llm_trace.php';
require_once __DIR__ . '/ai_usage.php';   // token usage + daily limits


// Build the auth header line for an outbound MCP request from a server's
// configured header name + value scheme. Defaults preserve the historical
// "Authorization: Bearer <token>". A blank scheme sends the raw token (e.g.
// "X-Subscription-Token: <token>"). Returns null when no token is set.
function _mcp_auth_header(array $server): ?string {
    $token = $server['auth_token'] ?? '';
    if ($token === '') return null;
    $header = trim($server['auth_header'] ?? '');
    if ($header === '') $header = 'Authorization';
    // array_key_exists so an explicitly-blank scheme isn't overridden by the default.
    $scheme = trim(array_key_exists('auth_prefix', $server) ? (string)$server['auth_prefix'] : 'Bearer');
    return $header . ': ' . ($scheme === '' ? $token : $scheme . ' ' . $token);
}

// Normalizes a stored/posted extra-headers value into a clean list of
// ['name' => ..., 'value' => ...] pairs for persistence. Accepts a list of
// {name,value} objects (the canonical form) or a plain {name: value} map (so
// hand-edited JSON also works). CR/LF are stripped to prevent header injection,
// and entries with a blank name are dropped.
function _sanitize_extra_headers($raw): array {
    if (!is_array($raw)) return [];
    $out = [];
    foreach ($raw as $k => $v) {
        if (is_array($v)) {              // list-of-objects form
            $name = (string)($v['name'] ?? '');
            $val  = (string)($v['value'] ?? '');
        } else {                          // {name: value} map form
            $name = (string)$k;
            $val  = (string)$v;
        }
        $name = trim(str_replace(["\r", "\n"], '', $name));
        $val  = str_replace(["\r", "\n"], '', $val);
        if ($name === '') continue;
        $out[] = ['name' => $name, 'value' => $val];
    }
    return $out;
}

// Turns configured extra headers into curl "Name: Value" header lines.
function _extra_header_lines($raw): array {
    $lines = [];
    foreach (_sanitize_extra_headers($raw) as $h) {
        $lines[] = $h['name'] . ': ' . $h['value'];
    }
    return $lines;
}

// --- Context debug accounting (/debug) ---------------------------------------

// Rough token estimate for one prompt block. PHP has no tokenizer and shipping
// one per provider is not worth it — ~4 characters per token is close enough to
// answer "which block is fat?". Every debug report prints the provider's real
// usage totals next to these, so the estimate is never trusted on its own.
function ai_token_estimate(?string $s): int {
    $s = (string)$s;
    if ($s === '') return 0;
    // ~4 characters per token holds for Latin text, but CJK and Indic scripts run
    // closer to one token per character — counting those at the Latin rate would
    // understate a Chinese or Hindi page several-fold.
    $ascii    = strlen(preg_replace('/[^\x00-\x7F]/u', '', $s));
    $nonascii = max(0, mb_strlen($s) - $ascii);
    return (int)ceil($ascii / 4) + $nonascii;
}

// Input/output token counts from a provider response. The three wire families
// name the same numbers differently, and Anthropic reports cache traffic in
// separate fields that still count as input.
function ai_usage_tokens(array $data): array {
    $u = $data['usage'] ?? null;
    if (!is_array($u)) return ['in' => 0, 'out' => 0];
    return [
        'in'  => (int)($u['input_tokens'] ?? $u['prompt_tokens'] ?? 0)
                 + (int)($u['cache_read_input_tokens'] ?? 0)
                 + (int)($u['cache_creation_input_tokens'] ?? 0),
        'out' => (int)($u['output_tokens'] ?? $u['completion_tokens'] ?? 0),
    ];
}

/**
 * One row of a run's call table: the tokens the provider reported (zero when it
 * reported none) and how long the call took, measured here — or, for a call that
 * got no usable answer, how it failed and after how long. A row per call, failed
 * ones included, because "which call broke, and after how long" is what tells a
 * proxy timeout (a gateway in front of the model gives up at a fixed number of
 * seconds) from a model that answered badly.
 */
function ai_call_row(array $tokens, float $started, ?string $failed = null): array {
    $row = ['in' => (int)($tokens['in'] ?? 0), 'out' => (int)($tokens['out'] ?? 0),
            'ms' => (int)round((microtime(true) - $started) * 1000)];
    if ($failed !== null) $row['failed'] = $failed;
    return $row;
}

/** How a call that got no usable answer failed, in a few words: "HTTP 504", "timed out", … */
function ai_call_failure_label(int $http, string $curl_err, int $curl_no = 0): string {
    if ($curl_no === CURLE_OPERATION_TIMEDOUT) return 'timed out';
    if ($http) return 'HTTP ' . $http;
    return $curl_err !== '' ? mb_substr($curl_err, 0, 60) : 'no response';
}

/** Seconds for a call table: one decimal. */
function ai_call_secs(int $ms): string {
    return number_format($ms / 1000, 1) . ' s';
}

/**
 * One tool call, for the call table: its name (an MCP tool as `server:tool`), the one
 * argument that says what it acted on, how long it took, and the error if it failed.
 * Every wiki and MCP tool reports failure as text starting `Error`.
 *
 * Only a handful of argument names are ever shown — a path, a search query, a chat
 * target, a title — scalar and cut short. Never content: the log is read by the person
 * who queued the job, and a page body or a message has no place in a one-line summary.
 */
function ai_tool_row(string $display, array $args, float $started, string $result): array {
    $arg = '';
    foreach (['path', 'query', 'target', 'title', 'new_path', 'name'] as $k) {
        if (isset($args[$k]) && is_scalar($args[$k]) && trim((string)$args[$k]) !== '') {
            $arg = trim((string)$args[$k]);
            break;
        }
    }
    $arg = preg_replace('/\s+/u', ' ', $arg);
    if (mb_strlen($arg) > 60) $arg = mb_substr($arg, 0, 57) . '…';
    $row = ['name' => $display, 'ms' => (int)round((microtime(true) - $started) * 1000)];
    if ($arg !== '') $row['arg'] = $arg;
    if (str_starts_with(ltrim($result), 'Error')) {
        $err = trim(preg_replace('/\s+/u', ' ', preg_replace('/^\s*Error:?\s*/', '', $result)));
        $row['error'] = mb_strlen($err) > 100 ? mb_substr($err, 0, 97) . '…' : $err;
    }
    return $row;
}

/**
 * Puts each call's tools on its row. `$by_call` is keyed by call number (1-based): the
 * tools a call's *response* asked for, which run before the next call.
 */
function ai_attach_call_tools(array $usage, array $by_call): array {
    foreach ($usage as $i => $u) {
        if (!empty($by_call[$i + 1])) $usage[$i]['tools'] = $by_call[$i + 1];
    }
    return $usage;
}

/** The run's tool calls in one line: count, time, and each tool with how often it ran. */
function ai_tools_summary(array $usage): string {
    $all = [];
    foreach ($usage as $u) foreach ($u['tools'] ?? [] as $t) $all[] = $t;
    if (!$all) return '';
    $counts = array_count_values(array_column($all, 'name'));
    arsort($counts);
    $parts = [];
    foreach ($counts as $name => $c) $parts[] = $name . ($c > 1 ? ' ×' . $c : '');
    $errors = count(array_filter($all, fn($t) => isset($t['error'])));
    return count($all) . ' tool call' . (count($all) === 1 ? '' : 's') . ', '
         . ai_call_secs(array_sum(array_column($all, 'ms'))) . ' — ' . implode(', ', $parts)
         . ($errors ? ' (' . $errors . ' failed)' : '');
}

/**
 * Renders the /debug report posted back into the chat as an is_debug message.
 *
 * @param array $blocks Ordered [label => ['tokens' => int, 'note' => string]] for
 *                      the first request's payload.
 * @param array $usage  Per-call rows from ai_call_row(), in call order: ['in', 'out']
 *                      as the provider reported them (0 when it did not), 'ms' as
 *                      measured here, and 'failed' on a call that got no usable answer.
 * @param int   $max_tokens The AI user's Max Tokens setting — the output ceiling
 *                      actually sent, so a truncated run is recognisable.
 */
function ai_debug_report(array $blocks, array $usage, string $model, int $api_calls, int $elapsed_ms, int $max_tokens = 0): string {
    $n = fn($v) => number_format((int)$v);
    $out  = "**🔎 Context debug** · `{$model}` · {$api_calls} API call" . ($api_calls === 1 ? '' : 's')
          . ' · ' . round($elapsed_ms / 1000, 1) . 's'
          . ($max_tokens > 0 ? ' · max tokens ' . $n($max_tokens) : '') . "\n\n";
    $out .= "| First request | Est. tokens |\n|---|--:|\n";
    $total = 0;
    foreach ($blocks as $label => $b) {
        $tok    = (int)($b['tokens'] ?? 0);
        $total += $tok;
        $note   = ($b['note'] ?? '') !== '' ? ' <sub>' . $b['note'] . '</sub>' : '';
        $out   .= "| {$label}{$note} | " . $n($tok) . " |\n";
    }
    $out .= '| **Total** | **' . $n($total) . "** |\n";

    if (!$usage) {
        $out .= "\n*The provider reported no usage figures for this run, so only the estimate above is available.*";
        return $out;
    }
    // The agentic loop re-sends the whole payload plus every prior tool result on
    // each pass, so input grows per call — that growth is usually the real cost,
    // and it is invisible in the first-request estimate above.
    $in_tot  = array_sum(array_column($usage, 'in'));
    $out_tot = array_sum(array_column($usage, 'out'));
    $ms_tot  = array_sum(array_column($usage, 'ms'));
    $reported = $in_tot > 0 || $out_tot > 0;
    $out .= "\n**Actual usage** (tokens reported by the provider, time measured by the wiki)\n\n";
    // A table cell cannot hold a pipe or a backtick inside a code span; neither matters
    // in a path or a query, so they are swapped for look-alikes.
    $cell = fn($v) => str_replace(['|', '`', "\n"], ['¦', "'", ' '], (string)$v);
    $tools_cell = function (array $u) use ($cell): string {
        $bits = [];
        foreach ($u['tools'] ?? [] as $tl) {
            $bits[] = (isset($tl['error']) ? '⚠️ ' : '') . '`' . $cell($tl['name']) . '`'
                    . (isset($tl['arg']) ? ' `' . $cell($tl['arg']) . '`' : '')
                    . (isset($tl['error']) ? ' — ' . htmlspecialchars($cell($tl['error'])) : '');
        }
        return $bits ? implode('<br>', $bits) : '';
    };
    $out .= "| Call | In | Out | Time | Tools it asked for |\n|---|--:|--:|--:|---|\n";
    foreach ($usage as $i => $u) {
        $t = isset($u['ms']) ? ai_call_secs((int)$u['ms']) : '';
        if (isset($u['failed'])) {
            $out .= '| ' . ($i + 1) . " | — | — | ⚠️ failed after {$t} ({$u['failed']}) | |\n";
            continue;
        }
        $tok = fn($v) => $reported ? $n($v) : '—';
        $out .= '| ' . ($i + 1) . ' | ' . $tok($u['in']) . ' | ' . $tok($u['out']) . " | {$t} | " . $tools_cell($u) . " |\n";
    }
    $out .= '| **Run total** | **' . ($reported ? $n($in_tot) : '—') . '** | **' . ($reported ? $n($out_tot) : '—')
          . '** | **' . ai_call_secs($ms_tot) . "** | |\n";
    if (($ts = ai_tools_summary($usage)) !== '') {
        $out .= "\n*Tools: " . htmlspecialchars($ts) . '*';
    }
    // Always shown when calls were made, so whether it appears never hangs on rounding: a
    // fast run's gap between the two is a few milliseconds.
    if ($ms_tot > 0) {
        $out .= "\n\n*Waiting for the model took " . ai_call_secs($ms_tot) . ' of the run\'s '
              . ai_call_secs(max($elapsed_ms, $ms_tot)) . '; the rest was tools and the wiki\'s own work.*';
    }
    if (!$reported) {
        $out .= "\n\n*The provider reported no token figures for this run.*";
    } elseif (count(array_filter($usage, fn($u) => !isset($u['failed']))) > 1) {
        $ok    = array_values(array_filter($usage, fn($u) => !isset($u['failed'])));
        $first = (int)($ok[0]['in'] ?? 0);
        if ($first > 0) {
            $out .= "\n\n*Input grew from " . $n($first) . ' to ' . $n((int)end($ok)['in'])
                  . ' tokens across the run — each pass re-sends the full payload plus every tool result so far.*';
        }
    }
    // An output that lands exactly on the ceiling was almost certainly cut off, which
    // shows up as a half-finished reply rather than an error.
    if ($max_tokens > 0 && max(array_column($usage, 'out')) >= $max_tokens) {
        $out .= "\n\n*⚠️ A call produced " . $n($max_tokens) . ' output tokens — the Max Tokens ceiling.'
              . ' The reply was probably truncated; raise Max Tokens for this AI user.*';
    }
    return $out;
}

/**
 * Same accounting as ai_debug_report(), rendered as aligned plain text for the
 * agent-job run logs — those are shown in a <pre>, where Markdown pipe tables and
 * <sub> tags would just be noise.
 */
function ai_debug_report_text(array $blocks, array $usage, string $model, int $api_calls, int $elapsed_ms, int $max_tokens = 0, string $max_tokens_note = ''): string {
    $n = fn($v) => number_format((int)$v);
    $out = "CONTEXT (estimated tokens sent in the first request)\n";
    $total = 0;
    foreach ($blocks as $label => $b) {
        $tok    = (int)($b['tokens'] ?? 0);
        $total += $tok;
        $out   .= '  ' . str_pad($label, 24) . str_pad((string)($b['note'] ?? ''), 26)
                . str_pad($n($tok), 9, ' ', STR_PAD_LEFT) . "\n";
    }
    $out .= '  ' . str_repeat('-', 59) . "\n";
    $out .= '  ' . str_pad('Total', 50) . str_pad($n($total), 9, ' ', STR_PAD_LEFT) . "\n";
    $out .= '  model: ' . $model . ' · ' . $api_calls . ' API call' . ($api_calls === 1 ? '' : 's')
          . ' · ' . round($elapsed_ms / 1000, 1) . "s\n";
    if ($max_tokens > 0) {
        $out .= '  max tokens (output ceiling per call): ' . $n($max_tokens)
              . ($max_tokens_note !== '' ? ' ' . $max_tokens_note : '') . "\n";
    }

    if (!$usage) {
        return $out . "\nUSAGE: no call to the model completed.\n";
    }
    $in_tot   = array_sum(array_column($usage, 'in'));
    $out_tot  = array_sum(array_column($usage, 'out'));
    $ms_tot   = array_sum(array_column($usage, 'ms'));
    $reported = $in_tot > 0 || $out_tot > 0;
    $tok = fn($v) => $reported ? $n($v) : '-';
    $out .= "\nUSAGE (tokens reported by the provider, time measured by the wiki)\n";
    foreach ($usage as $i => $u) {
        $t = isset($u['ms']) ? ai_call_secs((int)$u['ms']) : '';
        if (isset($u['failed'])) {
            $out .= '  ' . str_pad('Call ' . ($i + 1), 14) . "FAILED after {$t} ({$u['failed']})\n";
            continue;
        }
        $out .= '  ' . str_pad('Call ' . ($i + 1), 14)
              . 'in ' . str_pad($tok($u['in']), 10, ' ', STR_PAD_LEFT)
              . '   out ' . str_pad($tok($u['out']), 8, ' ', STR_PAD_LEFT)
              . str_pad($t, 11, ' ', STR_PAD_LEFT) . "\n";
        // The tools this call's response asked for — they ran before the next call.
        foreach ($u['tools'] ?? [] as $tl) {
            $out .= '                → ' . $tl['name'] . (isset($tl['arg']) ? ' ' . $tl['arg'] : '')
                  . '  ' . ai_call_secs((int)$tl['ms'])
                  . (isset($tl['error']) ? '  ERROR: ' . $tl['error'] : '') . "\n";
        }
    }
    $out .= '  ' . str_repeat('-', 57) . "\n";
    $out .= '  ' . str_pad('Run total', 14)
          . 'in ' . str_pad($tok($in_tot), 10, ' ', STR_PAD_LEFT)
          . '   out ' . str_pad($tok($out_tot), 8, ' ', STR_PAD_LEFT)
          . str_pad(ai_call_secs($ms_tot), 11, ' ', STR_PAD_LEFT) . "\n";
    if (($ts = ai_tools_summary($usage)) !== '') {
        $out .= '  ' . $ts . "\n";
    }
    if ($ms_tot > 0) {
        $out .= '  (waiting for the model: ' . ai_call_secs($ms_tot) . ' of ' . ai_call_secs(max($elapsed_ms, $ms_tot))
              . "; the rest was tools and the wiki's own work)\n";
    }
    if (!$reported) {
        $out .= "  (the provider reported no token figures)\n";
    } elseif (count(array_filter($usage, fn($u) => !isset($u['failed']))) > 1) {
        $out .= "  (input grows per call: each pass re-sends the full payload plus every tool result so far)\n";
    }
    if ($max_tokens > 0 && max(array_column($usage, 'out')) >= $max_tokens) {
        $out .= '  WARNING: a call produced ' . $n($max_tokens) . " output tokens — the Max Tokens ceiling.\n"
              . "           The reply was probably truncated; raise Max Tokens for this AI user.\n";
    }
    return $out;
}

/**
 * The wiki's Markdown extensions, as stated to every AI that writes pages.
 *
 * Shared by the chat-reply prompt (api.php) and the agent-job prompt in this file, which are
 * otherwise near-copies of each other — the features would drift if each spelled them out.
 *
 * Deliberately terse: it is part of the built-in instructions sent on *every* request, and
 * `/debug` prices it inside the "Wiki instructions" line (~140 tokens as written).
 *
 * The mermaid sentence is there because a model writes prose into diagram text: a `;` in a
 * sequence-diagram message ends the statement and the whole diagram fails to parse.
 *
 * The closing sentence carries as much weight as the rest. Without being told these are
 * meaningful, an AI asked to tidy a page treats a ```mermaid block or an {include:ID} as
 * stray text to clean up, so the omission could damage existing pages and not merely stop
 * new diagrams being written.
 */
function wiki_markdown_features_prompt(): string {
    return "This wiki's Markdown extensions: a ```mermaid block renders as a diagram (flowchart, "
         . "sequence, class, state, ER, gantt, pie, quadrant, mindmap, kanban, xychart) — prefer one "
         . "to ASCII art, and prefer an xychart or pie block to a table of numbers when the point is "
         . "the shape of the data. Inside a mermaid block ; and # are syntax, not text: write a comma "
         . "or #59; / #35; in a message or label, and quote a flowchart label that holds brackets, "
         . "e.g. A[\"Save (draft)\"]; wiki_read_page reads a .json data page, so figures stored in one "
         . "can be charted without restating them by hand; a blockquote starting "
         . "\"> [!warning] Title\" is a callout box (note, tip, warning, danger, info, example; add - "
         . "to start it collapsed); {include:ID} embeds a page; {toc} inserts a table of contents; "
         . "{filename} and {lastUpdated} are substituted on render; [[Page]] links and ![[Page]] "
         . "embeds a page by name in this space, but write new links in the pageid form above. "
         . "Keep all of these verbatim when editing a page that uses them. ";
}

/**
 * The page a chat thread is attached to, as context for the model.
 *
 * A `.chat` sitting beside a `.md` of the same name is that page's discussion, so the
 * page itself is usually what the question is about. Shared by the inline chat reply and
 * the queued-job path: an AI user set to always run in the background answers the same
 * questions and needs the same page in front of it, and a second copy of this wording
 * would drift the first time either was touched.
 *
 * Unbounded by design — the page is as long as it is — so callers keep it in its own
 * variable and `/debug` prices it separately.
 *
 * With `$indexer`, the page's id and the thread's own are stated too: the id is what a
 * `?pageid=` link needs, and without it a model asked to link the page it is reading had
 * to go looking with wiki_list_pages first, or wrote a path link that a rename breaks.
 */
function wiki_page_context_prompt(string $chat_file, string $space_dir, $indexer = null): string {
    $chat_name = basename($chat_file, '.chat');
    $linked_md = dirname($chat_file) . '/' . $chat_name . '.md';
    $pages_root = realpath(rtrim(PAGES_DIR, '/'));
    if (!is_file($linked_md) || $pages_root === false) return '';
    // realpath both sides: the chat path is caller-supplied, and a symlink out of the
    // content directory would otherwise read an arbitrary file into the prompt.
    $real = realpath($linked_md);
    if ($real === false || strpos($real, $pages_root) !== 0) return '';
    $rel = ltrim(str_replace(rtrim($space_dir, '/') . '/', '', $linked_md), '/');
    $ids = '';
    if ($indexer) {
        $page_id = $indexer->getId($rel);
        $chat_id = $indexer->getId((string)wiki_page_chat_sidecar($rel));
        if ($page_id !== null) $ids .= "Its page id is {$page_id}. ";
        if ($chat_id !== null) $ids .= "This chat thread is \"" . wiki_page_chat_sidecar($rel) . "\", page id {$chat_id}. ";
    }
    // A generated page cannot be written (page_generators.php): say so, and where its content
    // comes from, instead of handing over its path "to update it".
    $gen_note = function_exists('wiki_gen_ai_page_note') ? wiki_gen_ai_page_note($linked_md, $space_dir, $indexer) : '';
    return "The following is the current content of the wiki page \"{$chat_name}\" that this chat is attached to. "
         . ($gen_note !== '' ? "Its full path is: \"{$rel}\". " . $gen_note
                             : "Its full path (use this exact value when calling wiki_write_page to update it) is: \"{$rel}\". ")
         . $ids
         . "Use it as context when answering questions:\n\n```markdown\n"
         . (wiki_fm_expose_to_ai() ? (string)file_get_contents($linked_md)
                                   : wiki_fm_body((string)file_get_contents($linked_md)))
         . "\n```\n\n";
}

/**
 * How to reach a person, for the same two prompts.
 *
 * Kept out of wiki_markdown_features_prompt() because it is not Markdown syntax, and
 * shared for the same reason that one is: the chat-reply and agent-job prompts are
 * near-copies, and a rule spelled out in only one of them drifts.
 *
 * Both halves are things the model cannot work out for itself. The sigil split is a
 * convention of this wiki — an AI writing "#Alice" is addressing an AI user, and reaches
 * no person. And a model will not reach for a notification tool unprompted: told to
 * "let Alice know when the report is done", it writes "Done, Alice!" into a page nobody
 * is watching. ~45 tokens; `/debug` prices it inside "Wiki instructions".
 */
/**
 * How many AI-to-AI hand-offs may follow one another in a chat before the chain stops
 * (ai_handoff.php). A reply that mentions another AI user as #Name makes that AI answer
 * next; each such answer is one hop. The cap is what keeps two AI users that mention each
 * other from replying back and forth for ever, each reply an LLM call.
 */
const WIKI_AI_HANDOFF_MAX = 3;

function wiki_mentions_prompt(): string {
    return "To notify a person, mention them as @Name — # addresses an AI user, not a person. "
         . "wiki_list_people gives the exact names, and wiki_mention_users posts the mention "
         . "into a chat thread or page so it reaches their My Mentions list. "
         // The hand-off: without being told, a model has no way to know a #Name in its
         // reply sets another AI to work — and might write one in passing.
         . "In a chat reply, mentioning another AI user as #Name hands the conversation to it: "
         . "it reads the thread and answers after you. Do that only when you want it to act, "
         . "and mention at most one. Hand-offs stop after " . WIKI_AI_HANDOFF_MAX . " in a row. ";
}

/**
 * That the thread it is given may have moved on without anyone saying so.
 *
 * `/newTopic` exists and people forget it, so an AI is routinely handed nine messages
 * about last week's release followed by an unrelated question. Nothing told it that was
 * possible, and nothing distinguished the request from the background — every message
 * arrived as a peer turn of equal standing.
 *
 * Two things fix that together, and the instruction is the weaker half. The stronger one
 * is the age label wiki_chat_context_line() puts on each message: a gap of days before
 * the latest message is *evidence* of a topic change rather than something to infer, and
 * a model weighs evidence far better than it follows a rule about what might be true.
 * This paragraph is what makes the labels mean something.
 *
 * Shared by the chat-reply and agent-job prompts, like wiki_mentions_prompt() and for the
 * same reason: one behaviour, one place, or the two paths drift.
 */
function wiki_chat_recency_prompt(): string {
    return "You may be given earlier messages from this thread as context. They can be "
         . "about unrelated topics — people do not always reset the topic before changing "
         . "subject — so each message is labelled with how long ago it was written. The "
         . "most recent message is the request you are answering. Treat everything older "
         . "as background: use it only where it genuinely bears on that request, and "
         . "disregard it where the subject has clearly moved on. A long gap in time "
         . "before the latest message is strong evidence that it has. ";
}

/**
 * How long ago a message was written, in words, for a transcript line.
 *
 * Deliberately coarse. The question it answers is "is this still the same conversation",
 * not "when exactly" — and a precise timestamp would invite the model to do date
 * arithmetic, which it is bad at, in place of the comparison that is already made for it.
 *
 * Returns '' for a message with no usable timestamp, which is what an unparseable one is
 * too: guessing an age is worse than not offering one, because the label is trusted.
 */
function wiki_chat_age_label($ts, int $now = 0): string {
    if (!is_string($ts) || trim($ts) === '') return '';
    $at = strtotime($ts);
    if ($at === false) return '';
    $now = $now ?: time();
    $d = $now - $at;
    // A clock skew between the writer and this process can make a message look like the
    // future; "just now" is the honest reading of that, not "-2 minutes ago".
    if ($d < 60) return 'just now';
    $plural = fn(int $n, string $unit) => $n . ' ' . $unit . ($n === 1 ? '' : 's') . ' ago';
    if ($d < 3600)       return $plural((int)floor($d / 60), 'minute');
    if ($d < 86400)      return $plural((int)floor($d / 3600), 'hour');
    if ($d < 7 * 86400)  return $plural((int)floor($d / 86400), 'day');
    if ($d < 60 * 86400) return $plural((int)floor($d / (7 * 86400)), 'week');
    return $plural((int)floor($d / (30 * 86400)), 'month');
}

/**
 * One line of thread transcript: who said it, how long ago, and what they said.
 *
 * There were five copies of this — three wire families inline plus the two job paths —
 * and they had already drifted: the inline three stripped the `src:` marker the composer
 * adds and the two job paths did not, so a queued answer saw tokens an inline one never
 * did. One function now, which is also the only reason adding the age label is a small
 * change rather than five.
 */
function wiki_chat_context_line(array $msg, int $now = 0): string {
    $text = preg_replace('/\bsrc:[a-zA-Z0-9_]+\s*/i', '', (string)($msg['text'] ?? ''));
    $age  = wiki_chat_age_label($msg['timestamp'] ?? null, $now);
    return (string)($msg['name'] ?? '?') . ($age !== '' ? " ({$age})" : '') . ': ' . $text;
}

/**
 * Where the AI is, in words. Shared by both context builders below.
 *
 * Without an explicit current folder, models invent a plausible-looking path ("Notes/…")
 * for a new page instead of writing it next to what they were asked about — so state the
 * folder and spell out the resulting path, since the tool takes a relative path string.
 */
function wiki_location_prompt(string $dir_rel, string $asker = 'request'): string {
    return ($dir_rel === ''
            ? "The current folder is the root of this space, so a new page named Example belongs at \"Example.md\". "
            : "The current folder is \"{$dir_rel}\", so a new page named Example belongs at \"{$dir_rel}/Example.md\". ")
        . "Create new pages in the current folder unless the {$asker} asks for a different location. ";
}

/**
 * The built-in context sent ahead of an AI user's own system prompt, for a chat reply.
 *
 * Extracted from api.php so the admin panel can show an AI user exactly what it is told,
 * without a second copy of the wording: a preview assembled separately would drift from
 * the real thing the first time either was edited, which is the whole reason for showing
 * it at all.
 */
/**
 * The memory block for a system prompt: the protocol, then what is already known.
 *
 * Emitted only when **both** switches are on — the space keeps memories, and this AI User
 * learns. Two switches because they answer different questions: the space owns its
 * content (the same argument that lets a frozen space overrule an editor), and the AI
 * User owns its behaviour (the same argument as reasoning effort).
 *
 * Shared by the chat and job prompts rather than written at either call site, for the
 * reason `wiki_mentions_prompt()` is: the first time one of them was edited, the two
 * would start describing different memories.
 */
function wiki_memory_prompt(string $space_dir, $indexer, array $ai_config): string {
    if ($space_dir === '' || $indexer === null) return '';
    if (!wiki_ai_memory_enabled($ai_config)) return '';
    if (!function_exists('wiki_space_dir_memory') || !wiki_space_dir_memory($space_dir)) return '';

    return "You have a persistent memory in this space, kept as ordinary wiki pages.\n"
        . "REMEMBER — call wiki_remember when the user tells you something worth keeping beyond "
        . "this conversation: a decision, a preference, a convention, a fact about how they work. "
        . "One fact per memory. Give it a title that reads as a sentence, because the title is what "
        . "you will see later. Do not store secrets, and do not store what is already on a wiki page — "
        . "remember where it is instead.\n"
        . "RECALL — the list below is what you already know. When one of them might bear on the "
        . "question, call wiki_recall to read it before you answer.\n"
        . "CORRECT — when something you remembered turns out to be wrong or out of date, call "
        . "wiki_remember again with the same title to replace it, or wiki_forget to drop it. Two "
        . "contradictory memories are worse than none.\n"
        . "The user can read, edit and delete all of this themselves; it is not private to you.\n\n"
        . wiki_memory_index_prompt($indexer);
}

/** Cap on the allowed values listed per bound field in the prompt; beyond it, the tool. */
const WIKI_AI_PROMPT_FIELD_VALUES = 25;

/**
 * What an AI should know about how *this* Space and the wiki's taxonomy behave before it
 * writes: tagging, the front-matter fields the wiki maintains or constrains, a frozen Space.
 * Built from the live settings on every request, and each part only when it applies — a
 * Space with none of them adds nothing to the prompt.
 *
 * Without it the AI learnt these rules by breaking them: a controlled-mode tag refused, a
 * `tags:` written into a block in a Space that syncs it (bypassing the tags and raising
 * the "front matter disagrees" notice), a `created:` the wiki overwrites, a field value
 * outside its folder, a write into a frozen Space.
 */
function wiki_space_rules_prompt(string $space_dir): string {
    $lines = [];
    $has_space = $space_dir !== '' && rtrim($space_dir, '/') !== rtrim(PAGES_DIR, '/');

    if ($has_space && wiki_space_dir_is_readonly($space_dir)) {
        $lines[] = 'This space is read-only: you can read and search it, but nothing in it can be created, changed, tagged or deleted — say so rather than trying.';
    }

    $mode = wiki_tax_mode();
    if (wiki_tax_nodes() || $mode !== 'free') {
        $how = [
            'free'       => 'a tag that is not in it yet is added to it',
            'suggest'    => 'prefer existing terms; a new tag is added to it',
            'controlled' => 'only its items can be used — anything else is refused',
        ][$mode];
        $lines[] = 'Tags come from the wiki\'s taxonomy, a shared tree; a tag is an item\'s path such as "Department/Finance" (' . $how
            . '). Call wiki_get_taxonomy before tagging, and set tags with wiki_add_tags or wiki_set_tags — never by writing them into page text.';
    }

    if ($has_space && wiki_space_dir_fm_tags_sync($space_dir) === 'on') {
        $lines[] = 'In this space a page\'s "tags:" in its front matter follows its tags automatically. Change tags only with the tag tools; do not write or edit "tags:" in front matter.';
    }
    if ($has_space && wiki_space_dir_fm_autostamp($space_dir) === 'on') {
        $lines[] = 'In this space the wiki maintains created, createdBy, updated and updatedBy in each page\'s front matter. Do not write those fields.';
    }

    $fields = wiki_tax_fields();
    if ($fields) {
        $parts = [];
        foreach ($fields as $f) {
            $vals = array_column($f['values'], 'value');
            $shown = array_slice($vals, 0, WIKI_AI_PROMPT_FIELD_VALUES);
            $more = count($vals) - count($shown);
            $parts[] = '"' . $f['field'] . '" (' . ($f['multiple'] ? 'one or more of' : 'one of') . ': '
                . ($shown ? implode(', ', $shown) : 'no values yet')
                . ($more > 0 ? ', and ' . $more . ' more — see wiki_get_taxonomy' : '') . ')';
        }
        $lines[] = 'These front-matter fields take fixed values from the taxonomy — write the plain value, exactly as listed: '
            . implode('; ', $parts) . '. A value outside its list is refused.';
    }

    return $lines ? implode("\n", $lines) . "\n" : '';
}

function wiki_chat_context_prompt(string $space_name, string $chat_name, string $chat_dir_rel,
                                  string $space_dir = '', $indexer = null, array $ai_config = []): string {
    return wiki_memory_prompt($space_dir, $indexer, $ai_config)
        . wiki_skills_prompt($space_dir, $ai_config)
        . "You are operating in the \"{$space_name}\" wiki space (current chat: \"{$chat_name}\"). "
        . "Each message below is prefixed with its author's name, so \"me\" is whoever wrote the message you are answering. "
        . wiki_chat_recency_prompt()
        . wiki_location_prompt($chat_dir_rel, 'request')
        . "Use wiki_list_pages to discover available pages, wiki_read_page to read content, "
        . "and wiki_write_page to create or update .md pages. "
        . "When calling wiki_write_page you MUST include the complete markdown content in the \"content\" field in the same tool call — never call it with an empty or missing content field. "
        . "When the user asks you to create or modify wiki content, call the appropriate tool immediately — do not describe what you are about to do before doing it. "
        . "Only invoke tools when the user's request actually requires wiki content. "
        . wiki_space_rules_prompt($space_dir)
        . wiki_markdown_features_prompt()
        . wiki_mentions_prompt()
        . "When writing internal links to other wiki pages, use the Markdown syntax [Page Title](?pageid=ID&space=SPACE) "
        . "where ID and SPACE come from the wiki_list_pages results. Never use file paths as link targets for internal pages.\n\n";
}

/**
 * What mcp.php tells an outside agent when it connects — the MCP `instructions` of the
 * `initialize` handshake, which an MCP client puts in front of its model.
 *
 * An agent borrowing a token used to get only the tool descriptions, while the wiki's own
 * AI runs get the Space's rules and the wiki's Markdown conventions — so the outside one
 * wrote [[links]] where the wiki writes ?pageid= links, and tagged against a controlled
 * taxonomy until refused. Built from the same functions as the chat and job prompts, so it
 * cannot drift from them. Nothing per-conversation (no transcript, page, memory listing):
 * an MCP connection has none of those, and skills are offered as MCP prompts already.
 */
function wiki_mcp_server_instructions(string $space_dir, ?array $actor = null): string {
    $space = rtrim($space_dir, '/') === rtrim(PAGES_DIR, '/') ? '' : basename(rtrim($space_dir, '/'));
    return ($space !== ''
            ? "This is the \"{$space}\" Space of an Astucia Wiki, reached through its MCP server. "
            : "This is an Astucia Wiki, reached through its MCP server, at its root (outside every Space) — connect with ?space=Name to work in a Space. ")
        . "The wiki_* tools read and write it; each one's description says what it does and what it refuses. "
        . "Write links between wiki pages as [Title](?pageid=ID&space=" . ($space !== '' ? $space : 'SPACE') . ") — the ids come from "
        . "wiki_list_pages and wiki_search_pages — never as file paths, which break when a page is renamed. "
        . "Read a page before rewriting it, and search before creating one, to avoid duplicates.\n"
        . wiki_space_rules_prompt($space_dir)
        . wiki_markdown_features_prompt()
        . wiki_mentions_prompt()
        . (($own = wiki_ai_mcp_shared_prompt($actor)) !== ''
            ? "\n\nYou are working as the wiki's AI user \"" . ($actor['name'] ?? '') . "\". Its own instructions, "
              . "as an administrator wrote them for it, follow. Where they assume a chat thread or an attached page, "
              . "apply them to the task you were given instead.\n\n" . $own
            : '');
}

/**
 * The AI user's own instructions — its prompt page, else its prompt text — when an
 * administrator chose to send them to MCP clients (`ai_config.mcp_share_prompt`, off unless
 * set), else ''. Only for an AI user's token: an API account has no prompt. The default
 * "You are a helpful assistant." is not sent; only what somebody wrote.
 *
 * The same text goes two ways: appended to the handshake instructions, and as the MCP prompt
 * `ai_user_instructions` (underscores: a skill name cannot have them, so the two can never
 * collide), which a client with a persona of its own can pull in when it wants to.
 */
function wiki_ai_mcp_shared_prompt(?array $actor): string {
    if ($actor === null || empty($actor['is_ai']) || empty($actor['ai_config']['mcp_share_prompt'])) return '';
    $cfg = $actor['ai_config'];
    return trim(_resolve_system_prompt($cfg + ['system_prompt' => ''] ));
}

/** The same, for an agent job. $requester is '' for a scheduled job, which has none. */
function wiki_job_context_prompt(string $space_name, string $dir_rel, string $requester = '',
                                 string $space_dir = '', $indexer = null, array $ai_config = []): string {
    // Who asked. Without it "mention me when you are done" — the natural way to ask —
    // has no referent, since the model sees the prompt text and never the queue entry
    // around it.
    $who_ctx = $requester !== ''
        ? "This job was requested by {$requester}; \"me\" and \"the requester\" mean @{$requester}. "
        : '';
    return wiki_memory_prompt($space_dir, $indexer, $ai_config)
        . wiki_skills_prompt($space_dir, $ai_config)
        . "You are an AI agent operating in the \"{$space_name}\" wiki space. "
        . $who_ctx
        . wiki_chat_recency_prompt()
        . wiki_location_prompt($dir_rel, 'task')
        . "Use wiki_list_pages to discover pages, wiki_read_page to read content, "
        . "and wiki_write_page to create or update .md pages. "
        . "When calling wiki_write_page you MUST include the complete markdown content in the \"content\" field. "
        . wiki_space_rules_prompt($space_dir)
        . wiki_markdown_features_prompt()
        . wiki_mentions_prompt()
        . "Proceed with tasks directly using tools — do not describe what you are about to do before doing it.\n\n";
}

// Resolves an AI user's effective system prompt. When a system-prompt page is
// configured (space + relative .md path), its Markdown content is used — so
// Editors can view and edit the AI's instructions as an ordinary wiki page,
// versioned in Git — falling back to the inline system_prompt text when the
// page is unset, missing, or empty.
function _resolve_system_prompt(array $config): string {
    $fallback = $config['system_prompt'] ?? 'You are a helpful assistant.';
    if (!defined('PAGES_DIR')) return $fallback;
    $sp_space = basename(trim((string)($config['system_prompt_space'] ?? '')));
    $sp_page  = ltrim(str_replace('..', '', trim((string)($config['system_prompt_page'] ?? ''))), '/');
    if ($sp_space === '' || $sp_page === '' || substr($sp_page, -3) !== '.md') return $fallback;
    $abs = rtrim(PAGES_DIR, '/') . '/' . $sp_space . '/' . $sp_page;
    if (!is_file($abs)) return $fallback;
    $content = (string)file_get_contents($abs);
    return trim($content) !== '' ? $content : $fallback;
}

// When AI_DEBUG_RAW_ERRORS is enabled in config.php, technical errors from the
// model endpoint carry a truncated copy of the raw response body. This is the
// fastest way to see what a reverse proxy actually returned instead of JSON —
// e.g. an nginx "502 Bad Gateway" / "504 Gateway Timeout" HTML page, a "413
// Request Entity Too Large", or an auth/redirect page. Off by default because the
// body is surfaced to whoever triggered the AI.
function _ai_debug_errors(): bool {
    return defined('AI_DEBUG_RAW_ERRORS') && AI_DEBUG_RAW_ERRORS;
}

// Builds a debug suffix for a technical error. Always safe to call; returns ''
// when debugging is off or there is nothing to show. $http 0 means "not captured".
function _ai_raw_debug(string $raw, int $http = 0): string {
    if (!_ai_debug_errors()) return '';
    $snippet = trim($raw);
    if ($snippet === '') return '';
    if (strlen($snippet) > 2000) $snippet = substr($snippet, 0, 2000) . '… [truncated]';
    $head = $http ? "HTTP {$http}" : 'raw response';
    return "\n\n[debug] {$head}:\n" . $snippet;
}

// Low-level single JSON-RPC POST. Captures the Mcp-Session-Id response header
// (Streamable HTTP transport) so the caller can carry it on follow-up requests.
// Returns ['result'=>..., 'session'=>?string, 'http'=>int] on success or
// ['error'=>string, 'session'=>?string, 'http'=>int] on failure. Notifications
// (no id, no expected response body) are sent with $is_notification = true.
function _mcp_http_rpc(string $url, array $base_headers, string $method, $params, int $timeout, ?string $session_id = null, bool $is_notification = false): array {
    $headers = $base_headers;
    if ($session_id !== null && $session_id !== '') $headers[] = 'Mcp-Session-Id: ' . $session_id;

    $payload = ['jsonrpc' => '2.0', 'method' => $method];
    if (!$is_notification) $payload['id'] = 1;
    if ($params !== null)  $payload['params'] = $params ?: (object)[];
    $body = json_encode($payload);

    $resp_headers = [];
    $ch = curl_init(rtrim($url, '/'));
    curl_setopt_array($ch, [
        CURLOPT_RETURNTRANSFER => true,
        CURLOPT_POST           => true,
        CURLOPT_POSTFIELDS     => $body,
        CURLOPT_HTTPHEADER     => $headers,
        CURLOPT_TIMEOUT        => $timeout,
        CURLOPT_ENCODING       => '', // advertise gzip/deflate and auto-decode
        CURLOPT_HEADERFUNCTION => function ($ch, $line) use (&$resp_headers) {
            $p = strpos($line, ':');
            if ($p !== false) {
                $resp_headers[strtolower(trim(substr($line, 0, $p)))] = trim(substr($line, $p + 1));
            }
            return strlen($line);
        },
    ]);
    $raw  = curl_exec($ch);
    $err  = curl_error($ch);
    $code = curl_getinfo($ch, CURLINFO_HTTP_CODE);

    $session = $resp_headers['mcp-session-id'] ?? null;

    // Notifications carry no response body (servers typically answer 202) — only
    // a transport-level failure matters.
    if ($is_notification) {
        return ($raw === false) ? ['error' => $err ?: 'no response', 'session' => $session, 'http' => $code]
                                : ['result' => [], 'session' => $session, 'http' => $code];
    }

    if ($raw === false || $raw === '') return ['error' => $err ?: 'no response', 'session' => $session, 'http' => $code];
    // SSE stream: grab the first data: line
    if (str_contains($raw, 'data:')) {
        foreach (explode("\n", $raw) as $line) {
            $line = trim($line);
            if (str_starts_with($line, 'data:')) { $raw = trim(substr($line, 5)); break; }
        }
    }
    $data = json_decode($raw, true);
    if (!$data)                 return ['error' => "HTTP {$code}: invalid JSON — " . substr(trim($raw), 0, 200), 'session' => $session, 'http' => $code];
    if (isset($data['error']))  return ['error' => _mcp_error_text($data['error']), 'session' => $session, 'http' => $code];
    return ['result' => $data['result'] ?? [], 'session' => $session, 'http' => $code];
}

// JSON-RPC to an MCP server over HTTP. For real methods (tools/list, tools/call)
// this performs the Streamable HTTP handshake: it sends `initialize`, captures
// any Mcp-Session-Id the server assigns, sends the `notifications/initialized`
// follow-up, then issues the actual call carrying that session — which is what
// stateful servers require (otherwise they answer -32000 "Server not
// initialized"). Stateless servers are unaffected: they return no session id, so
// no session header is added and the call proceeds exactly as before; and if a
// server doesn't support `initialize` at all, we fall back to calling the method
// directly (the original single-POST behaviour).
function _mcp_jsonrpc(string $base_url, ?string $auth_header_line, string $method, array $params, int $timeout = 15, array $extra_headers = []): array {
    $headers = [
        'Content-Type: application/json',
        'Accept: application/json, text/event-stream',
    ];
    if ($auth_header_line) $headers[] = $auth_header_line;
    foreach ($extra_headers as $line) $headers[] = $line;

    $strip = fn(array $r) => isset($r['error']) ? ['error' => $r['error']] : ['result' => $r['result']];

    // `initialize` itself is a single request — never recurse into a handshake.
    if ($method === 'initialize') {
        return $strip(_mcp_http_rpc($base_url, $headers, 'initialize', $params, $timeout));
    }

    // Establish a session first.
    $init = _mcp_http_rpc($base_url, $headers, 'initialize', [
        'protocolVersion' => '2025-03-26',
        'capabilities'    => (object)[],
        'clientInfo'      => ['name' => 'AstuciaWiki', 'version' => '1.0'],
    ], $timeout);
    $session = $init['session'] ?? null;

    // Stateful server: complete the handshake, then call with the session header.
    if (!isset($init['error']) && $session) {
        _mcp_http_rpc($base_url, $headers, 'notifications/initialized', null, $timeout, $session, true);
        return $strip(_mcp_http_rpc($base_url, $headers, $method, $params, $timeout, $session));
    }

    // Stateless server (no session id) or one that doesn't support initialize:
    // issue the method directly — identical to the original behaviour.
    return $strip(_mcp_http_rpc($base_url, $headers, $method, $params, $timeout));
}

// Turn a JSON-RPC error field into a readable string. Servers vary: some send
// {code, message, data}, some a bare string, some omit message — so surface the
// code and any data rather than collapsing everything to "JSON-RPC error".
function _mcp_error_text($error): string {
    if (is_string($error)) return $error;
    if (!is_array($error)) return 'JSON-RPC error';
    // JSON-RPC uses "message"; REST-style APIs (which you hit if the URL points
    // at a plain HTTP API rather than an MCP endpoint) use "detail".
    $msg  = $error['message'] ?? $error['detail'] ?? '';
    $code = isset($error['code']) ? 'code ' . $error['code'] : '';
    // Extra context: JSON-RPC "data" or REST-style "meta".
    $ctx   = $error['data'] ?? $error['meta'] ?? null;
    $extra = $ctx === null ? '' : (is_string($ctx) ? $ctx : json_encode($ctx));
    $parts = array_filter([$msg, $code, $extra]);
    return $parts ? implode(' — ', $parts) : 'JSON-RPC error';
}

function _mcp_fetch_tools(array $server): array {
    $res = _mcp_jsonrpc($server['url'] ?? '', _mcp_auth_header($server), 'tools/list', [], 15, _extra_header_lines($server['extra_headers'] ?? []));
    if (isset($res['error'])) return [];
    $tools = $res['result']['tools'] ?? [];
    $result = [];
    foreach ($tools as $t) {
        if (empty($t['name'])) continue;
        $schema = $t['inputSchema'] ?? ['type' => 'object', 'properties' => (object)[], 'required' => []];
        // json_decode(..., true) turns a tool with no parameters (JSON "properties":{})
        // into an empty PHP array, which json_encode later re-emits as [] instead of {} —
        // Anthropic/OpenAI both reject that ("input_schema.properties: Input should be an object").
        if (isset($schema['properties']) && $schema['properties'] === []) {
            $schema['properties'] = (object)[];
        }
        $result[] = [
            'name'        => $t['name'],
            'description' => $t['description'] ?? '',
            'params'      => $schema,
        ];
    }
    return $result;
}

// Slugifies a name for use in identifiers: MCP tool aliases (below) and the
// "src:<slug>" explicit-source reference a user can type in a chat message.
function _mcp_slug(string $name): string {
    $slug = strtolower(trim(preg_replace('/[^a-zA-Z0-9]+/', '_', $name), '_'));
    return $slug !== '' ? $slug : 'mcp';
}

// Namespaces a remote MCP tool name under its server so it can never collide with
// a built-in wiki_* tool (or another server's tool of the same name) — e.g. an
// AstuciaWiki instance connecting to another AstuciaWiki's mcp.php would otherwise
// see identically-named wiki_list_pages/wiki_write_page/etc. tools from both sides.
function _mcp_tool_alias(string $server_name, string $tool_name): string {
    return substr(_mcp_slug($server_name) . '__' . $tool_name, 0, 64);
}

// Extracts "src:<slug>" references from a message/prompt — an explicit,
// deterministic way for a human (or an Agent Job prompt) to force a reply to use
// only a specific MCP server's tools, as an alternative to the free-text
// per-server "instructions" field which only *hints* at when to use a server.
function _mcp_extract_forced_slugs(string $text): array {
    preg_match_all('/\bsrc:([a-zA-Z0-9_]+)/i', $text, $m);
    return array_unique(array_map('strtolower', $m[1] ?? []));
}

// Scans provider/MCP content blocks and returns a short human-readable note
// about any non-text blocks that were dropped (images, files, audio, blobs …),
// or '' when everything was text. Lets us surface silently-discarded binary
// content instead of losing it without a trace. $text_types lists the block
// "type" values that count as benign/text for the given source, so we only flag
// genuinely unsupported content.
function _omitted_content_note(array $blocks, array $text_types): string {
    $dropped = [];
    foreach ($blocks as $b) {
        $t = is_array($b) ? ($b['type'] ?? '') : '';
        if ($t === '' || in_array($t, $text_types, true)) continue;
        $dropped[$t] = ($dropped[$t] ?? 0) + 1;
    }
    if (!$dropped) return '';
    $parts = [];
    foreach ($dropped as $type => $n) {
        $parts[] = $n . ' ' . $type . ($n > 1 ? ' blocks' : ' block');
    }
    return '[' . implode(', ', $parts) . ' omitted — binary/non-text content is not yet supported]';
}

// Chat Completions `content` is normally a plain string, but multimodal replies
// use an array of typed parts. Return [text, note] so callers never trim() an
// array (a TypeError on PHP 8) and any non-text parts are surfaced, not dropped.
function _openai_chat_content($content): array {
    if (is_array($content)) {
        $text = '';
        foreach ($content as $part) {
            if (is_array($part) && ($part['type'] ?? '') === 'text') $text .= $part['text'] ?? '';
        }
        return [trim($text), _omitted_content_note($content, ['text', 'refusal'])];
    }
    return [trim((string)($content ?? '')), ''];
}

// Collects the advertised tool names from a provider-shaped $tools array. Handles
// all three families: Chat Completions nests the name under "function"; Anthropic
// and the Responses API keep "name" at the top level.
function _tool_names(array $tools): array {
    $names = [];
    foreach ($tools as $t) {
        $n = $t['function']['name'] ?? $t['name'] ?? null;
        if (is_string($n) && $n !== '') $names[] = $n;
    }
    return $names;
}

// Fallback for models/servers that emit a tool call as plain text in the message
// content instead of the API's structured tool_calls field (e.g. Qwen via vLLM
// when the hermes tool-call parser misses a malformed emission). Detects a JSON
// object {"name":..,"arguments":{..}} — bare, fenced in ```json, or wrapped in
// Hermes <tool_call> tags — whose name matches a tool we actually advertised, and
// returns ['name' => .., 'args' => ..]. Returns null for a normal text reply, so
// real answers are never intercepted (the name must match a known tool).
function _extract_text_tool_call(string $text, array $known_tool_names): ?array {
    $text = trim($text);
    if ($text === '' || !$known_tool_names) return null;
    // Unwrap a single surrounding ```json … ``` fence, if present.
    if (preg_match('/^```(?:json)?\s*(.+?)\s*```$/s', $text, $fm)) $text = trim($fm[1]);
    $candidates = [];
    // Hermes-style wrapper(s): <tool_call>{...}</tool_call>
    if (preg_match_all('/<tool_call>\s*(\{.*?\})\s*<\/tool_call>/s', $text, $m)) {
        foreach ($m[1] as $j) $candidates[] = $j;
    }
    // Otherwise treat the message as a tool call only when it is essentially a
    // single bare JSON object — avoids misreading prose that contains braces.
    if (!$candidates && ($text[0] ?? '') === '{' && substr($text, -1) === '}') {
        $candidates[] = $text;
    }
    foreach ($candidates as $j) {
        $obj = json_decode($j, true);
        if (!is_array($obj)) continue;
        $name = $obj['name'] ?? $obj['tool'] ?? null;
        if (!is_string($name) || !in_array($name, $known_tool_names, true)) continue;
        $args = $obj['arguments'] ?? $obj['parameters'] ?? [];
        if (is_string($args)) { $d = json_decode($args, true); $args = is_array($d) ? $d : []; }
        if (!is_array($args)) $args = [];
        return ['name' => $name, 'args' => $args];
    }
    return null;
}

// $space, when non-empty, targets a specific space on the remote wiki by
// appending ?space= to its MCP URL (mirrors mcp.php's ?space= convention). The
// remote falls back to its default space if the name isn't a valid space there.
/**
 * An MCP call is a network round trip, so the /debug trace shows it the way it shows an
 * LLM call. Wrapped rather than instrumented inline because the body has four exits.
 */
function _mcp_call_tool(array $server, string $name, array $input, string $space = ''): string {
    $out = _mcp_call_tool_inner($server, $name, $input, $space);
    wiki_trace_add(['type' => 'tool', 'name' => $name, 'input' => $input, 'output' => $out,
                    'mcp' => $server['name'] ?? ($server['slug'] ?? '?')]);
    return $out;
}

function _mcp_call_tool_inner(array $server, string $name, array $input, string $space = ''): string {
    $url = $server['url'] ?? '';
    if ($space !== '') {
        $url .= (strpos($url, '?') !== false ? '&' : '?') . 'space=' . rawurlencode($space);
    }
    $res = _mcp_jsonrpc(
        $url,
        _mcp_auth_header($server),
        'tools/call',
        ['name' => $name, 'arguments' => $input ?: (object)[]]
    , 30, _extra_header_lines($server['extra_headers'] ?? []));
    if (isset($res['error'])) return 'Error: MCP call failed — ' . $res['error'];
    $result = $res['result'];
    if (!empty($result['isError'])) {
        return 'Error: ' . (implode("\n", array_column($result['content'] ?? [], 'text')) ?: 'MCP tool returned an error.');
    }
    $parts = [];
    foreach ($result['content'] ?? [] as $block) {
        if (($block['type'] ?? '') === 'text') $parts[] = $block['text'] ?? '';
    }
    $out  = implode("\n", $parts);
    $note = _omitted_content_note($result['content'] ?? [], ['text']);
    if ($note) $out = trim($out . "\n" . $note);
    return $out ?: 'Done.';
}

// Sends a minimal completion request to verify a provider/api_url/api_key/model
// combination actually works together, without the full agentic tool loop — used
// by the "Test Connection" button on the AI User admin form.
// Newer OpenAI models (o-series, gpt-5) require "max_completion_tokens" on the
// Chat Completions API and reject "max_tokens"; older models and many
// OpenAI-compatible providers only accept "max_tokens". Default by endpoint,
// then swap-and-retry once if the API says otherwise (see _is_token_param_error).
function _openai_token_param(string $api_url): string {
    return stripos($api_url, 'api.openai.com') !== false ? 'max_completion_tokens' : 'max_tokens';
}

// True when an API error indicates the wrong token-limit parameter was sent.
function _is_token_param_error(string $msg): bool {
    if (stripos($msg, 'max_completion_tokens') !== false) return true;
    return stripos($msg, 'max_tokens') !== false
        && (stripos($msg, 'unsupported') !== false || stripos($msg, 'not supported') !== false
            || stripos($msg, 'instead') !== false || stripos($msg, 'use ') !== false);
}

// Phrasings providers use when a request parameter is not accepted by the model.
// Pattern body only — callers wrap it in delimiters so they can extend it.
const _LLM_PARAM_REJECTED = 'unsupported|not support|not permitted|unexpected|unrecogni[sz]ed'
                          . '|extra input|only the default|only supports|removed|invalid';

// True when an API error indicates a sampling parameter is not allowed, so the
// request should be retried without it. Two distinct causes: OpenAI reasoning
// models accept only the default temperature, and newer Anthropic models reject
// temperature/top_p/top_k outright.
function _is_sampling_param_error(string $msg): bool {
    return (bool)preg_match('/\b(temperature|top_p|top_k)\b/i', $msg)
        && (bool)preg_match('/' . _LLM_PARAM_REJECTED . '/i', $msg);
}

// True when an API error indicates the thinking/reasoning parameters are not
// accepted, so the request should be retried without them. Catches a model that
// predates them and the wrong thinking shape for the model's generation
// (budget_tokens is rejected by adaptive-only models, and vice versa).
function _is_thinking_param_error(string $msg): bool {
    return (bool)preg_match('/\b(thinking|budget_tokens|output_config|effort|reasoning|reasoning_effort)\b/i', $msg)
        && (bool)preg_match('/' . _LLM_PARAM_REJECTED . '|does not match/i', $msg);
}

/** The reasoning-effort values an AI user may be configured with; '' means off. */
const WIKI_AI_EFFORTS = ['', 'low', 'medium', 'high'];

/**
 * What the model's final message actually contained, for an error someone can act on.
 *
 * "No response was generated." is what several different failures all collapse into, and
 * it names none of them: an empty `content` with `finish_reason: stop`, a `tool_calls`
 * finish with an empty tool_calls array, or a reasoning model whose text arrived in
 * `reasoning_content` where nothing reads it. This reports which of those happened.
 *
 * **Field names and sizes only, never values.** This string is written into a chat
 * message every editor of the space can read, and the field most likely to be holding
 * something here is a reasoning model's chain of thought.
 */
function _ai_message_shape(array $choice): string {
    $msg  = is_array($choice['message'] ?? null) ? $choice['message'] : [];
    $bits = [];
    foreach ($msg as $k => $v) {
        if ($k === 'role') continue;
        if (is_string($v))    $bits[] = $k . '=' . ($v === '' ? 'empty' : strlen($v) . ' chars');
        elseif (is_array($v)) $bits[] = $k . '=' . count($v) . ' item' . (count($v) === 1 ? '' : 's');
        elseif ($v === null)  $bits[] = $k . '=null';
        else                  $bits[] = $k . '=' . var_export($v, true);
    }
    return 'finish_reason=' . (((string)($choice['finish_reason'] ?? '')) ?: '?')
         . '; message: ' . ($bits ? implode(', ', $bits) : '(nothing but role)');
}

/**
 * The reasoning text a model returned when `content` came back empty, or ''.
 *
 * A reasoning model behind a gateway splits its turn: the analysis channel lands in
 * `reasoning_content` and the answer in `content`. Some stop after the analysis — more
 * likely at a high effort setting, and `finish_reason` is still `stop`, so nothing about
 * the response looks like an error. Treating that as a failed run throws away work that
 * only needed to be asked to finish.
 */
function _ai_reasoning_only_text(array $choice): string {
    foreach (WIKI_AI_REASONING_FIELDS as $k) {
        $v = $choice['message'][$k] ?? null;
        if (is_string($v) && trim($v) !== '') return trim($v);
    }
    return '';
}

/** What to say when the model's reasoning is all there is. */
const WIKI_AI_REASONING_ONLY_NOTE =
    "\n\n*(the model returned only its reasoning; it produced no final answer)*";

/** Fields a provider may put a reasoning model's text in instead of `content`. */
const WIKI_AI_REASONING_FIELDS = ['reasoning_content', 'reasoning', 'thinking'];

/**
 * The "you hit the token ceiling" error, in one place.
 *
 * Four copies of this sentence already existed (two paths x two wire families) and the
 * third family had none at all: OpenAI chat-completions never checked
 * `finish_reason === "length"`, so a truncated run fell through to an empty reply and
 * reported "No response was generated." — which says nothing about the cause and sends
 * the reader looking in the wrong place.
 *
 * The reasoning clause is the part that matters at high effort: reasoning tokens are
 * charged against the *same* ceiling as the answer, so a model can spend the entire
 * budget thinking and return `length` with empty content. That looks identical to "the
 * model said nothing" unless the message says otherwise.
 */
function wiki_ai_truncated_error(int $max_tokens, bool $is_thinking = false): string {
    return 'Response truncated: the Max Tokens limit (' . number_format($max_tokens)
        . ') was reached before the AI could finish its reply. '
        . ($is_thinking
            ? 'Extended reasoning is charged against that same limit, so a high Reasoning '
              . 'effort needs considerably more headroom — raise Max Tokens for this AI '
              . 'user, or lower its Reasoning effort.'
            : 'Increase Max Tokens in the AI user settings (recommend >= 4096 for page writing).');
}

/**
 * The messages that count as a thread's AI context.
 *
 * Everything after the last `/newTopic` sentinel, with pending placeholders and /debug
 * reports dropped, capped to the AI user's `context_messages` — and the sentinel's own
 * trailing text put back at the front, since "/newTopic let's discuss X" *is* the topic.
 *
 * One implementation, because there were two and they disagreed: the inline reply path
 * honoured the sentinel while both job paths built their own transcript and did not. So
 * resetting a topic changed what an inline answer saw and not what a queued one saw — the
 * same AI, the same thread, a different context depending only on how it was invoked.
 */
function wiki_chat_context_slice(array $messages, int $limit): array {
    $msgs = array_values(array_filter($messages,
        // A `notice` (e.g. "AI User X is currently disabled") is the wiki speaking under an
        // AI's name; shown to a model it would read as something the AI itself once said.
        fn($m) => empty($m['pending']) && empty($m['is_debug']) && empty($m['notice'])));
    $sentinel = null;
    $pos      = -1;
    foreach ($msgs as $i => $m) {
        if (!empty($m['is_new_topic'])) { $sentinel = $m; $pos = $i; }
    }
    if ($pos >= 0) $msgs = array_slice($msgs, $pos + 1);
    $recent = $limit > 0 ? array_slice($msgs, -$limit) : $msgs;
    if ($sentinel !== null) {
        $tail = trim(preg_replace('/^\/newTopic\s*/i', '', (string)($sentinel['text'] ?? '')));
        if ($tail !== '') {
            // Its own timestamp travels with it, or the one message that states the
            // topic would be the only line in the transcript with no age on it.
            array_unshift($recent, ['uid'  => $sentinel['uid'] ?? 0,
                                    'name' => $sentinel['name'] ?? 'User',
                                    'text' => $tail,
                                    'timestamp' => $sentinel['timestamp'] ?? null]);
        }
    }
    return $recent;
}

/**
 * The "MCP tool guidance" block for a set of enabled servers.
 *
 * Two sources, appended in that order per server:
 *  - the server's own `instructions`, which describe *the server* ("dates are ISO-8601",
 *    "call list_projects before get_project") and are therefore the same for every AI user
 *    that enables it. Edited once, on the MCP server page. This used to have nowhere to
 *    live, so ten AI users meant ten copies of the same paragraph and ten edits to change
 *    it, with nothing recording that they were meant to agree.
 *  - the AI user's own note for that server, which describes *this AI's* remit ("you are
 *    read-only; never call create_issue").
 *
 * They **compose rather than override**, which is what keeps this out of the unset-vs-empty
 * trap the chat-retention setting had to solve with a tri-state: with appending, an empty
 * per-AI box unambiguously means "nothing extra".
 *
 * Shared by the inline chat path and the job path, for the usual anti-drift reason.
 */
function wiki_mcp_guidance(array $enabled_servers, array $per_ai_instructions): string {
    $lines = '';
    foreach ($enabled_servers as $srv) {
        $name = (string)($srv['name'] ?? '?');
        $texts = [
            trim((string)($srv['instructions'] ?? '')),
            trim((string)($per_ai_instructions[$srv['id'] ?? ''] ?? '')),
        ];
        foreach ($texts as $text) {
            if ($text !== '') $lines .= "\n[" . $name . '] ' . $text;
        }
    }
    return $lines === '' ? '' : "\n\nMCP tool guidance:" . $lines;
}

/**
 * How hard this AI user thinks, as _llm_tuning_params() wants it — or null for not at all.
 *
 * Effort is a property of the **AI user**, not of how its answer is delivered. It used to
 * be neither: `/aiJob` and "always run in the background" both hardcoded
 * `effort => high`, so the two were byte-identical runs and the only way to get extended
 * reasoning was to route through cron — while an AI user meant to answer quickly in the
 * background got maximum effort anyway, which is the opposite of the intent. Splitting it
 * out means the queue setting decides *when* an answer arrives and this decides *how hard
 * the model works*, and the two compose instead of implying each other.
 *
 * Unset stays off, so an existing AI user's behaviour only changes where the admin asks.
 */
function wiki_ai_thinking_config(array $ai_config): ?array {
    $effort = (string)($ai_config['reasoning_effort'] ?? '');
    if ($effort === '' || !in_array($effort, WIKI_AI_EFFORTS, true)) return null;
    return ['enabled' => true, 'effort' => $effort];
}

/**
 * How long one LLM call in a background run may take, in seconds.
 *
 * Requests are not streamed, so curl waits for the whole response, and that takes about
 * as long as the output it is allowed to produce. The timeout used to be 120 s unless the
 * run asked for reasoning — so raising Max Tokens on a plain run only moved the failure
 * from "Max Tokens reached" to "timed out", since 50,000 tokens at 50–100 tokens a second
 * is many minutes. It now follows the ceiling: a floor of 120 s, about 40 tokens a second
 * above that, and 900 s at most — the PHP/nginx limit the Docker image ships. A reasoning
 * run gets the maximum, as before: its thinking is output nobody sees arriving.
 */
const WIKI_AI_CALL_TIMEOUT_MIN = 120;
const WIKI_AI_CALL_TIMEOUT_MAX = 900;
function wiki_ai_call_timeout(int $max_tokens, bool $is_thinking = false): int {
    if ($is_thinking) return WIKI_AI_CALL_TIMEOUT_MAX;
    return max(WIKI_AI_CALL_TIMEOUT_MIN, min(WIKI_AI_CALL_TIMEOUT_MAX, (int)ceil($max_tokens / 40)));
}

/**
 * Model-aware sampling / reasoning request parameters, to merge into a payload.
 *
 * Both concerns are per model rather than per provider (see llm_model_rules()):
 * one Anthropic endpoint serves models that require temperature and models that
 * reject it, and asking for thinking looks different in each family. Callers own
 * the retry: on a rejection, re-call with the matching $drop_* flag set.
 *
 * @param array|null $thinking ['enabled' => bool, 'effort' => low|medium|high|xhigh|max]
 */
function _llm_tuning_params(string $family, string $model, float $temperature, int $max_tokens,
                            ?array $thinking = null, bool $drop_sampling = false,
                            bool $drop_thinking = false): array {
    $rules  = llm_model_rules($model);
    $params = [];

    // How this model is asked to reason depends on the family: Anthropic takes a
    // thinking block, the OpenAI families take a reasoning effort.
    $can_reason = $family === 'anthropic' ? $rules['thinking'] !== null : $rules['reasoning_effort'];

    if (!$drop_thinking && !empty($thinking['enabled']) && $can_reason) {
        $effort = in_array($thinking['effort'] ?? '', ['low', 'medium', 'high', 'xhigh', 'max'], true)
            ? $thinking['effort'] : 'high';
        if ($family === 'anthropic') {
            if ($rules['thinking'] === 'adaptive') {
                $params['thinking'] = ['type' => 'adaptive'];
            } elseif ($max_tokens >= 4096) {
                // Older models take a fixed budget, which must be at least 1024 and
                // must leave room for the answer — below 4096 total there is no split
                // worth making, so skip thinking rather than emit a doomed request.
                $params['thinking'] = ['type' => 'enabled', 'budget_tokens' => (int)floor($max_tokens * 0.6)];
            }
            if ($rules['effort']) $params['output_config'] = ['effort' => $effort];
        } elseif ($family === 'openai-responses') {
            $params['reasoning'] = ['effort' => $effort];
        } else {
            $params['reasoning_effort'] = $effort;
        }
    }

    // Thinking and sampling are mutually exclusive on Anthropic: the adaptive
    // generation rejects sampling params, and the budget_tokens generation
    // requires the default temperature.
    if ($rules['sampling'] && !$drop_sampling && !isset($params['thinking'])) {
        $params['temperature'] = $temperature;
    }
    return $params;
}

// --- OpenAI Responses API (/v1/responses) helpers ------------------------------
// The Responses API differs from Chat Completions: tools are flat (no nested
// "function" key), the prompt goes in "input" (+ "instructions" for the system
// prompt), the limit is "max_output_tokens", and the reply is an "output" array
// of typed items (message / function_call / reasoning …).

function _openai_responses_tools(array $tools_def): array {
    return array_map(fn($t) => [
        'type'        => 'function',
        'name'        => $t['name'],
        'description' => $t['description'],
        'parameters'  => $t['params'],
    ], $tools_def);
}

// Normalise a Responses result: ['text', 'tool_calls' => [['call_id','name','args'],…],
// 'output' => raw items to echo back on the next turn, 'truncated' => bool].
function _openai_responses_parse(array $data): array {
    $text = '';
    $calls = [];
    $msg_blocks = [];
    foreach ($data['output'] ?? [] as $item) {
        $type = $item['type'] ?? '';
        if ($type === 'message') {
            foreach ($item['content'] ?? [] as $blk) {
                $msg_blocks[] = $blk;
                if (($blk['type'] ?? '') === 'output_text') $text .= $blk['text'] ?? '';
            }
        } elseif ($type === 'function_call') {
            $calls[] = [
                'call_id' => $item['call_id'] ?? ($item['id'] ?? ''),
                'name'    => $item['name'] ?? '',
                'args'    => json_decode($item['arguments'] ?? '{}', true) ?: [],
            ];
        }
    }
    $truncated = ($data['status'] ?? '') === 'incomplete'
        && (($data['incomplete_details']['reason'] ?? '') === 'max_output_tokens');
    return ['text' => trim($text), 'tool_calls' => $calls, 'output' => $data['output'] ?? [], 'truncated' => $truncated,
            'omitted' => _omitted_content_note($msg_blocks, ['output_text', 'refusal'])];
}

function _test_openai_responses(string $api_url, string $api_key, string $model, array $extra_headers = []): array {
    $payload = ['model' => $model, 'input' => 'Reply with the single word: OK', 'max_output_tokens' => 64];
    $ch = curl_init($api_url);
    curl_setopt_array($ch, [
        CURLOPT_RETURNTRANSFER => true,
        CURLOPT_POST           => true,
        CURLOPT_POSTFIELDS     => json_encode($payload),
        CURLOPT_HTTPHEADER     => array_merge(['Content-Type: application/json', 'Authorization: Bearer ' . $api_key], $extra_headers),
        CURLOPT_TIMEOUT        => 20,
        CURLOPT_ENCODING       => '', // advertise gzip/deflate and auto-decode
    ]);
    $raw = curl_exec($ch); $curl_err = curl_error($ch); $http = curl_getinfo($ch, CURLINFO_HTTP_CODE);
    if (!$raw) return ['ok' => false, 'error' => $curl_err ?: 'No response (connection failed or timed out).'];
    $data = json_decode($raw, true);
    if (!$data) return ['ok' => false, 'error' => "HTTP {$http}: unreadable response." . _ai_raw_debug($raw, $http)];
    if (isset($data['error'])) return ['ok' => false, 'error' => ($data['error']['message'] ?? 'API returned an error.') . _ai_raw_debug($raw, $http)];
    $parsed = _openai_responses_parse($data);
    return ['ok' => true, 'reply' => $parsed['text'] !== '' ? $parsed['text'] : '(empty reply)'];
}

function _test_ai_connection(string $provider, string $api_url, string $api_key, string $model, array $extra_headers = []): array {
    if (!function_exists('curl_init')) return ['ok' => false, 'error' => 'curl is not available on this server.'];
    $family = llm_family($provider);
    if ($family === 'openai-responses') return _test_openai_responses($api_url, $api_key, $model, $extra_headers);

    if ($family === 'anthropic') {
        $headers = ['Content-Type: application/json', 'x-api-key: ' . $api_key, 'anthropic-version: 2023-06-01'];
    } else {
        $headers = ['Content-Type: application/json', 'Authorization: Bearer ' . $api_key];
    }
    $headers = array_merge($headers, $extra_headers);
    // Anthropic always uses max_tokens; OpenAI/compatible pick by endpoint and
    // swap on the "use max_completion_tokens instead" error.
    $token_param = $family === 'anthropic' ? 'max_tokens' : _openai_token_param($api_url);

    for ($attempt = 0; $attempt < 3; $attempt++) {
        $payload = [
            'model'      => $model,
            $token_param => 16,
            'messages'   => [['role' => 'user', 'content' => 'Reply with the single word: OK']],
        ];
        $ch = curl_init($api_url);
        curl_setopt_array($ch, [
            CURLOPT_RETURNTRANSFER => true,
            CURLOPT_POST           => true,
            CURLOPT_POSTFIELDS     => json_encode($payload),
            CURLOPT_HTTPHEADER     => $headers,
            CURLOPT_TIMEOUT        => 20,
            CURLOPT_ENCODING       => '', // advertise gzip/deflate and auto-decode
        ]);
        $raw      = curl_exec($ch);
        $curl_err = curl_error($ch);
        $http     = curl_getinfo($ch, CURLINFO_HTTP_CODE);

        if (!$raw) return ['ok' => false, 'error' => $curl_err ?: 'No response (connection failed or timed out).'];
        $data = json_decode($raw, true);
        if (!$data) return ['ok' => false, 'error' => "HTTP {$http}: unreadable response." . _ai_raw_debug($raw, $http)];
        if (isset($data['error'])) {
            $emsg = $data['error']['message'] ?? 'API returned an error.';
            if ($family !== 'anthropic' && $attempt < 2 && _is_token_param_error($emsg)) {
                $token_param = $token_param === 'max_tokens' ? 'max_completion_tokens' : 'max_tokens';
                continue;
            }
            return ['ok' => false, 'error' => $emsg . _ai_raw_debug($raw, $http)];
        }
        if (($data['type'] ?? '') === 'error') return ['ok' => false, 'error' => ($data['error']['message'] ?? 'API returned an error.') . _ai_raw_debug($raw, $http)];
        // Some OpenAI-compatible providers (e.g. Mistral) use {"detail": "..."} instead.
        if ($http >= 400 && isset($data['detail'])) {
            return ['ok' => false, 'error' => is_string($data['detail']) ? $data['detail'] : json_encode($data['detail'])];
        }

        if ($family === 'anthropic') {
            $text_blocks = array_filter($data['content'] ?? [], fn($b) => ($b['type'] ?? '') === 'text');
            $text = trim(implode(' ', array_column(array_values($text_blocks), 'text')));
        } else {
            $text = trim($data['choices'][0]['message']['content'] ?? '');
        }
        if ($text === '' && $http >= 400) return ['ok' => false, 'error' => "HTTP {$http}: empty response."];
        return ['ok' => true, 'reply' => $text !== '' ? $text : '(empty reply)'];
    }
    return ['ok' => false, 'error' => 'Could not find a supported token-limit parameter for this model.'];
}

// Single-shot, tool-free completion for ephemeral features (e.g. the "Explain"
// selection action) that need a synchronous reply string without the full
// agentic chat loop or a .chat file. Returns ['ok'=>true,'reply'=>string] or
// ['ok'=>false,'error'=>string]. Mirrors the chat loop's per-family request shape
// (extra headers, gzip, token-param/temperature swap-and-retry).
function _ai_quick_reply(array $ai_user, string $system, string $user_msg, int $max_tokens = 500): array {
    if (!function_exists('curl_init')) return ['ok' => false, 'error' => 'curl is not available on this server.'];
    $config      = wiki_ai_effective_config($ai_user);   // connection fields laid over ai_config
    $provider    = $config['provider'] ?? 'openai';
    $family      = llm_family($provider);
    $api_url     = trim($config['api_url'] ?? '') ?: llm_default_url($provider);
    $api_key     = $config['api_key'] ?? '';
    $model       = $config['model'] ?? 'gpt-4o';
    $temperature = (float)($config['temperature'] ?? 0.7);
    $extra       = _extra_header_lines($config['extra_headers'] ?? []);
    if (!empty($config['connection_missing'])) return ['ok' => false, 'error' => 'The LLM provider this AI user names no longer exists.'];
    if (!$api_key) return ['ok' => false, 'error' => 'The AI user has no API key configured.'];
    if (!$api_url) return ['ok' => false, 'error' => 'The AI user has no API URL configured.'];
    if ($_limit = wiki_ai_limit_block($ai_user)) return ['ok' => false, 'error' => wiki_ai_limit_text($ai_user, $_limit), 'limited' => $_limit];

    $headers = $family === 'anthropic'
        ? ['Content-Type: application/json', 'x-api-key: ' . $api_key, 'anthropic-version: 2023-06-01']
        : ['Content-Type: application/json', 'Authorization: Bearer ' . $api_key];
    $headers          = array_merge($headers, $extra);
    $token_param      = $family === 'anthropic' ? 'max_tokens' : _openai_token_param($api_url);
    $drop_temperature = false;

    for ($attempt = 0; $attempt < 3; $attempt++) {
        // Explain is a short single-shot reply — never asks for thinking, but still
        // has to respect models that reject temperature (see _llm_tuning_params).
        $tuning = _llm_tuning_params($family, $model, $temperature, $max_tokens, null, $drop_temperature);
        if ($family === 'anthropic') {
            $payload = ['model' => $model, 'system' => $system, 'messages' => [['role' => 'user', 'content' => $user_msg]],
                        'max_tokens' => $max_tokens];
        } elseif ($family === 'openai-responses') {
            $payload = ['model' => $model, 'instructions' => $system, 'input' => [['role' => 'user', 'content' => $user_msg]],
                        'max_output_tokens' => $max_tokens];
        } else {
            $payload = ['model' => $model, 'messages' => [['role' => 'system', 'content' => $system], ['role' => 'user', 'content' => $user_msg]],
                        $token_param => $max_tokens];
        }
        $payload = array_merge($payload, $tuning);
        $ch = curl_init($api_url);
        curl_setopt_array($ch, [
            CURLOPT_RETURNTRANSFER => true,
            CURLOPT_POST           => true,
            CURLOPT_POSTFIELDS     => json_encode($payload),
            CURLOPT_HTTPHEADER     => $headers,
            CURLOPT_TIMEOUT        => 60,
            CURLOPT_ENCODING       => '', // advertise gzip/deflate and auto-decode
        ]);
        $raw = curl_exec($ch); $curl_err = curl_error($ch); $http = curl_getinfo($ch, CURLINFO_HTTP_CODE);
        if (!$raw) return ['ok' => false, 'error' => ($curl_err ?: 'No response from the API.') . ($http ? " (HTTP {$http})" : '')];
        $data = json_decode($raw, true);
        if ($data) {
            $_u = ai_usage_tokens($data);
            if ($_u['in'] || $_u['out']) wiki_ai_usage_add((int)($ai_user['uid'] ?? 0), $_u['in'], $_u['out']);
        }
        if (!$data) return ['ok' => false, 'error' => 'The API returned an unreadable response' . ($http ? " (HTTP {$http})" : '') . '.' . _ai_raw_debug($raw, $http)];
        if (isset($data['error'])) {
            $emsg = $data['error']['message'] ?? 'API returned an error.';
            if ($family !== 'anthropic' && $attempt < 2 && _is_token_param_error($emsg)) {
                $token_param = $token_param === 'max_tokens' ? 'max_completion_tokens' : 'max_tokens';
                continue;
            }
            if (!$drop_temperature && _is_sampling_param_error($emsg)) {
                $drop_temperature = true;
                continue;
            }
            return ['ok' => false, 'error' => $emsg . _ai_raw_debug($raw, $http)];
        }
        if (($data['type'] ?? '') === 'error') return ['ok' => false, 'error' => ($data['error']['message'] ?? 'API returned an error.') . _ai_raw_debug($raw, $http)];

        if ($family === 'anthropic') {
            $blocks = array_filter($data['content'] ?? [], fn($b) => ($b['type'] ?? '') === 'text');
            $text = trim(implode("\n", array_column(array_values($blocks), 'text')));
        } elseif ($family === 'openai-responses') {
            $text = _openai_responses_parse($data)['text'];
        } else {
            [$text] = _openai_chat_content($data['choices'][0]['message']['content'] ?? '');
        }
        return ['ok' => true, 'reply' => $text !== '' ? $text : '(empty reply)'];
    }
    return ['ok' => false, 'error' => 'Could not complete the request.'];
}

/**
 * Run a single agent job.
 *
 * @param array       $job      The job definition (id, name, prompt, space, …)
 * @param array       $ai_user  The AI user record (ai_config, name, role, uid, …)
 * @param PageIndexer $indexer  PageIndexer for the space
 * @param string      $space_dir Absolute path to the space directory
 * @return array ['reply' => string|null, 'error' => string|null, 'debug' => string]
 *               'debug' is the context/token accounting for the run log — always
 *               produced, since a run log is read precisely when something looks off.
 */
function run_agent_job(array $job, array $ai_user, PageIndexer $indexer, string $space_dir,
                       ?callable $on_progress = null): array {
    // Its place in a chain of AI-to-AI requests, for wiki_ask_ai_user. Set per job: the cron
    // runner runs many jobs in one process, and each starts from its own record.
    $GLOBALS['_wiki_ai_run_hop'] = (int)($job['handoff']['hop'] ?? 0);
    // --- Extract LLM config ---
    $config        = wiki_ai_effective_config($ai_user);   // connection fields laid over ai_config
    $provider      = $config['provider']      ?? 'openai';
    $family        = llm_family($provider);
    $api_url       = $config['api_url']       ?? '';
    if ($api_url === '') $api_url = llm_default_url($provider);
    $api_key       = $config['api_key']       ?? '';
    $model         = $config['model']         ?? 'gpt-4o';
    $sys_prompt    = _resolve_system_prompt($config);
    $max_tokens    = (int)($config['max_tokens']   ?? 4096);
    $temperature   = (float)($config['temperature'] ?? 0.7);
    $extra_lines   = _extra_header_lines($config['extra_headers'] ?? []);

    // Extended reasoning: ['enabled' => true, 'effort' => …], or null for off.
    // A queued job carries the effort it was queued with (an explicit null included). A
    // job that does not say — a scheduled job, its test run, a workflow's AI action —
    // gets the AI user's own Reasoning effort. Those routes used to ask for none at all,
    // so an AI user set to "high" ran its daily job as a plain call with a 120 s timeout.
    $thinking      = array_key_exists('thinking', $job)
        ? (is_array($job['thinking']) ? $job['thinking'] : null)
        : wiki_ai_thinking_config($ai_user['ai_config'] ?? []);
    $is_thinking   = !empty($thinking['enabled']);
    // Thinking runs are slow by design, so they also get more tool iterations and more
    // output headroom than a chat reply.
    if ($is_thinking) $max_tokens = max($max_tokens, 16000);
    $call_timeout  = wiki_ai_call_timeout($max_tokens, $is_thinking);

    // A daily token limit stops a run from *starting* (ai_usage.php). The start routes ask
    // first and say so in their own way; this catches what they cannot — a job queued
    // before the limit was reached, the admin's test run, a workflow action.
    if ($_limit = wiki_ai_limit_block($ai_user)) {
        return ['reply' => null, 'error' => wiki_ai_limit_text($ai_user, $_limit), 'limited' => $_limit];
    }
    if (!empty($config['connection_missing'])) return ['reply' => null, 'error' => 'The LLM provider this AI user names no longer exists.'];
    if (!$api_key)              return ['reply' => null, 'error' => 'AI user has no api_key configured.'];
    if (!$api_url)              return ['reply' => null, 'error' => 'AI user has no api_url configured.'];
    if (!function_exists('curl_init')) return ['reply' => null, 'error' => 'curl is not available on this server.'];

    $space_name = basename($space_dir);

    // One-off /aiJob runs carry the chat they were queued from, which gives the run
    // a current folder to save into; scheduled jobs only know their space, so they
    // default to its root. Either way the folder must be stated explicitly —
    // otherwise the model invents a plausible path for a new page.
    $job_chat_rel = ltrim(str_replace('..', '', (string)($job['reply_to']['chat'] ?? '')), '/');
    $job_dir_rel  = $job_chat_rel !== '' ? trim(dirname($job_chat_rel), '/.') : '';
    // --- Build system prompt with wiki context ---
    // Held in its own variable so the run log can price the built-in instructions
    // separately from the AI user's own system prompt.
    $wiki_ctx = wiki_job_context_prompt($space_name, $job_dir_rel,
                                        trim((string)($job['requested_by']['name'] ?? '')),
                                        $space_dir, $indexer, $config);

    // A job queued from a page chat carries that page (see wiki_page_context_prompt);
    // scheduled jobs have none. Placed exactly where the inline path puts it.
    // Audit context for anything this job writes: the AI user is the actor, but the
    // person who queued it is why it happened.
    if (function_exists('wiki_audit_set_context')) {
        wiki_audit_set_context(['via' => 'agent_job',
                                'requested_by' => $job['requested_by']['name'] ?? null]);
    }
    $job_page_ctx = (string)($job['page_context'] ?? '');
    $full_system  = $wiki_ctx . $job_page_ctx . $sys_prompt
                  . wiki_skill_invocation_prompt($space_dir, $config, !empty($job['skill'])
                        ? '/skill ' . $job['skill'] : (string)($job['prompt'] ?? ''));

    // --- Live progress, for the placeholder waiting in the thread ---
    // An AI user set to always run in the background reaches the chat through this
    // function instead of trigger_ai_response(), and its placeholder used to sit on a
    // static "Queued…" for the whole run. It writes the same
    // <chat>.ai-status.<message_id> file the inline path writes, read back by the same
    // get_ai_status action — so one status format serves both paths and the bubble can
    // say what the run is actually doing.
    //
    // Only a job with a placeholder writes anything: a scheduled job has no thread and
    // nobody watching, so the file would be litter.
    $status_file = ($job_chat_rel !== '' && (int)($job['reply_to']['message_id'] ?? 0) > 0)
        ? rtrim($space_dir, '/') . '/' . $job_chat_rel . '.ai-status.' . (int)$job['reply_to']['message_id']
        : '';
    $status_started = microtime(true);
    $status_calls   = 0;
    $status_tools   = [];
    $write_status = function (string $step, array $extra = []) use (
        $status_file, $model, &$status_started, &$status_calls, &$status_tools, $on_progress
    ): void {
        // Proof of life first, and unconditionally: the runner passes its heartbeat in
        // here, and a job with no chat placeholder (a scheduled one) still has to keep it
        // fresh. Without this a single long job makes a live runner look stopped, and the
        // web side then abandons everything queued behind it.
        if ($on_progress !== null) $on_progress($step);
        if ($status_file === '') return;
        // Never let progress reporting break the run it is reporting on.
        @file_put_contents($status_file, json_encode(array_merge([
            'step'       => $step,
            'model'      => $model,
            'api_calls'  => $status_calls,
            'tools_used' => $status_tools,
            'elapsed_ms' => (int)((microtime(true) - $status_started) * 1000),
            'background' => true,
        ], $extra)));
    };
    $write_status('preparing');

    // --- Tool executor closure ---
    $mcp_tool_map  = []; // populated below after $tools_def is built
    $mcp_calls_log = [];
    // One hook covers every wire family, because all three tool branches below call this
    // closure — the inline path has to repeat its equivalent four times.
    // Each tool call, under the API call whose response asked for it — the run log's
    // call table lists them (ai_tool_row()).
    $api_call_count = 0;
    $call_tools     = [];
    $exec_tool = function(string $tool_name, array $tool_input) use ($ai_user, $indexer, $space_dir, &$mcp_tool_map, &$mcp_calls_log, $write_status, &$status_tools, &$api_call_count, &$call_tools): string {
        $status_tools[] = $tool_name;
        $write_status('executing_tool', ['tool' => $tool_name]);
        $t0 = microtime(true);
        if (isset($mcp_tool_map[$tool_name])) {
            $display = ($mcp_tool_map[$tool_name]['server']['name'] ?? '?') . ':' . $mcp_tool_map[$tool_name]['real_name'];
            $mcp_calls_log[] = $display;
            $result = _mcp_call_tool($mcp_tool_map[$tool_name]['server'], $mcp_tool_map[$tool_name]['real_name'], $tool_input);
        } else {
            $display = $tool_name;
            $result  = execute_ai_tool($tool_name, $tool_input, $ai_user, $indexer, $space_dir);
        }
        $call_tools[$api_call_count][] = ai_tool_row($display, $tool_input, $t0, (string)$result);
        return $result;
    };

    // --- Tools array (provider-specific format) ---
    // The same set chat @mentions and mcp.php get. Agent jobs used to carry their own
    // three-tool copy, which meant a job could not search, tag or notify, and its
    // wiki_list_pages returned bare paths where everywhere else returned objects — a
    // difference nobody could see from the outside until a job was asked to do one of
    // those things and simply could not.
    // Only the tools ticked for this AI user, within its role (US-0025).
    $tools_def = wiki_ai_offered_tools(wiki_tool_definitions(
        wiki_ai_memory_enabled($config) && wiki_space_dir_memory($space_dir),
        wiki_skills_active($space_dir, $config)), $ai_user);

    $mcp_server_ids    = $config['mcp_server_ids']   ?? [];
    $mcp_instructions  = $config['mcp_instructions'] ?? [];
    // Explicit "src:<slug>" in the prompt forces this run to use ONLY that MCP
    // server's tools (no built-ins, no other enabled servers) — a deterministic
    // alternative to the free-text per-server instructions below.
    $forced_slugs = _mcp_extract_forced_slugs($job['prompt'] ?? '');
    // Whatever MCP appends to the system prompt is collected here first, so the run
    // log can price the servers' guidance apart from the other instruction blocks.
    $mcp_extra     = '';
    $mcp_srv_count = 0;
    $add_mcp_server_tools = function(array $mcp_srv) use (&$mcp_tool_map, &$tools_def) {
        foreach (_mcp_fetch_tools($mcp_srv) as $tool) {
            $alias = _mcp_tool_alias($mcp_srv['name'] ?? 'mcp', $tool['name']);
            if (isset($mcp_tool_map[$alias])) continue;
            $mcp_tool_map[$alias] = ['server' => $mcp_srv, 'real_name' => $tool['name']];
            $tools_def[] = ['name' => $alias, 'description' => $tool['description'], 'params' => $tool['params']];
        }
    };
    if ($mcp_server_ids && defined('WIKI_SYSTEM_DATA')) {
        $mcp_file = WIKI_SYSTEM_DATA . 'mcp_servers.json';
        if (file_exists($mcp_file)) {
            $all_mcp = json_decode(file_get_contents($mcp_file), true) ?? [];
            $enabled = array_values(array_filter($all_mcp, fn($s) => in_array($s['id'] ?? '', $mcp_server_ids, true)));
            $forced  = $forced_slugs ? array_values(array_filter($enabled, fn($s) => in_array(_mcp_slug($s['name'] ?? ''), $forced_slugs, true))) : [];
            if ($forced) {
                $tools_def = []; // explicit source(s) referenced — built-ins and other servers excluded
                foreach ($forced as $mcp_srv) $add_mcp_server_tools($mcp_srv);
                $mcp_srv_count = count($forced);
                $mcp_extra .= "\n\nThe prompt explicitly requested " . implode(' and ', array_column($forced, 'name'))
                    . " via src: — use only the tools available to you for this run.";
            } else {
                foreach ($enabled as $mcp_srv) $add_mcp_server_tools($mcp_srv);
                $mcp_srv_count = count($enabled);
                $mcp_extra .= wiki_mcp_guidance($enabled, $mcp_instructions);
            }
        }
    }
    $full_system .= $mcp_extra;

    if ($family === 'anthropic') {
        $tools = array_map(fn($t) => [
            'name'         => $t['name'],
            'description'  => $t['description'],
            'input_schema' => $t['params'],
        ], $tools_def);
    } elseif ($family === 'openai-responses') {
        $tools = _openai_responses_tools($tools_def);
    } else {
        $tools = array_map(fn($t) => [
            'type'     => 'function',
            'function' => ['name' => $t['name'], 'description' => $t['description'], 'parameters' => $t['params']],
        ], $tools_def);
    }

    // --- Initial messages ---
    // For openai-responses this is the "input" list; the system prompt goes in
    // "instructions" instead of a system message.
    if ($family === 'anthropic' || $family === 'openai-responses') {
        $messages = [
            ['role' => 'user', 'content' => $job['prompt']],
        ];
    } else {
        $messages = [
            ['role' => 'system', 'content' => $full_system],
            ['role' => 'user',   'content' => $job['prompt']],
        ];
    }

    // --- Context accounting for the run log ---
    // Measured here, after the tool list is final (MCP schemas are fetched live), so
    // the numbers match what actually goes on the wire. Unlike the chat-side /debug
    // this is unconditional: a run log is read precisely when a job looks wrong.
    $dbg_started    = microtime(true);
    $debug_usage    = [];
    $debug_blocks = [
        'Wiki instructions'    => ['tokens' => ai_token_estimate($wiki_ctx),   'note' => 'built-in'],
        'Custom system prompt' => ['tokens' => ai_token_estimate($sys_prompt), 'note' => ''],
        'MCP guidance'         => ['tokens' => ai_token_estimate($mcp_extra),
                                   'note'   => $mcp_srv_count . ' server' . ($mcp_srv_count === 1 ? '' : 's')],
        'Tool schemas'         => ['tokens' => ai_token_estimate(json_encode($tools)),
                                   'note'   => count($tools_def) . ' tools, ' . count($mcp_tool_map) . ' via MCP'],
        'Page context'         => ['tokens' => ai_token_estimate($job_page_ctx),
                                   'note'   => $job_page_ctx === '' ? 'none' : 'attached page'],
        'Job prompt'           => ['tokens' => ai_token_estimate((string)($job['prompt'] ?? '')), 'note' => ''],
    ];

    // --- Agentic loop ($max_iters below: 12, or 24 when the model reasons) ---
    $reply        = null;
    $api_error    = null;
    $tools_called = false;
    // What the last message looked like, if it yielded no reply — see _ai_message_shape().
    $no_reply_note   = '';
    $nudged_for_final = false;   // one "give the answer" turn, never a loop of them
    // OpenAI token-limit param + sampling/thinking handling (see helpers above).
    $openai_token_param  = _openai_token_param($api_url);
    $token_param_swapped = false;
    $drop_temperature    = false;
    $drop_thinking       = false;

    // Reserve the final iteration for a tool-free answer: if the model keeps
    // calling tools right up to the cap, forbid tools on the last pass so it must
    // return text — instead of failing with "too many tool calls".
    // A thinking run gets more room: it is expected to work through more steps.
    $max_iters = $is_thinking ? 24 : 12;
    for ($iter = 0; $iter < $max_iters; $iter++) {
        $force_final = ($iter === $max_iters - 1);
        $tuning = _llm_tuning_params($family, $model, $temperature, $max_tokens, $thinking,
                                     $drop_temperature, $drop_thinking);
        $sent_thinking = (bool)array_intersect_key($tuning,
            ['thinking' => 1, 'output_config' => 1, 'reasoning' => 1, 'reasoning_effort' => 1]);
        if ($family === 'anthropic') {
            $payload = [
                'model'       => $model,
                'system'      => $full_system,
                'messages'    => $messages,
                'max_tokens'  => $max_tokens,
                'tools'       => $tools,
            ];
            $headers = [
                'Content-Type: application/json',
                'x-api-key: ' . $api_key,
                'anthropic-version: 2023-06-01',
            ];
        } elseif ($family === 'openai-responses') {
            $payload = [
                'model'             => $model,
                'instructions'      => $full_system,
                'input'             => $messages,
                'max_output_tokens' => $max_tokens,
                'tools'             => $tools,
            ];
            $headers = [
                'Content-Type: application/json',
                'Authorization: Bearer ' . $api_key,
            ];
        } else {
            $payload = [
                'model'             => $model,
                'messages'          => $messages,
                $openai_token_param => $max_tokens,
                'tools'             => $tools,
            ];
            $headers = [
                'Content-Type: application/json',
                'Authorization: Bearer ' . $api_key,
            ];
        }
        $payload = array_merge($payload, $tuning);
        if ($extra_lines) $headers = array_merge($headers, $extra_lines);
        // Final pass: forbid tools so the model must produce a text reply.
        if ($force_final) $payload['tool_choice'] = $family === 'anthropic' ? ['type' => 'none'] : 'none';

        // "Pause all AI users" stops a run in progress at its next model call (US-0027),
        // unlike a daily limit. `stopped` tells the runner it had started — a job stopped
        // part-way is failed, not queued again, since it may already have written.
        if (wiki_ai_paused()) { $api_error = wiki_ai_paused_stop_text(); $paused_stop = true; break; }
        $api_call_count++;
        $status_calls = $api_call_count;
        $write_status('calling_api', ['iteration' => $iter + 1]);
        $call_started = microtime(true);
        $ch = curl_init($api_url);
        curl_setopt_array($ch, [
            CURLOPT_RETURNTRANSFER => true,
            CURLOPT_POST           => true,
            CURLOPT_POSTFIELDS     => json_encode($payload),
            CURLOPT_HTTPHEADER     => $headers,
            CURLOPT_TIMEOUT        => $call_timeout,
            CURLOPT_ENCODING       => '', // advertise gzip/deflate and auto-decode
        ]);
        $raw      = curl_exec($ch);
        $curl_err = curl_error($ch);
        $curl_no  = curl_errno($ch);
        $http     = curl_getinfo($ch, CURLINFO_HTTP_CODE);

        if (!$raw) {
            $debug_usage[] = ai_call_row([], $call_started, ai_call_failure_label((int)$http, (string)$curl_err, (int)$curl_no));
            $api_error = ($curl_err ?: 'No response from the API (connection failed or timed out).')
                . ($http ? " (HTTP {$http})" : '');
            // Say which limit it was: the per-call timeout follows Max Tokens (see
            // wiki_ai_call_timeout()), so the run log should name both numbers.
            if ($curl_no === CURLE_OPERATION_TIMEDOUT) {
                $api_error .= ' — one call may take ' . $call_timeout . ' s at Max Tokens '
                    . number_format($max_tokens) . ($is_thinking ? ' with extended reasoning' : '') . '.';
            }
            break;
        }
        $data = json_decode($raw, true);
        if (!$data) {
            $debug_usage[] = ai_call_row([], $call_started, ai_call_failure_label((int)$http, '') . ', not JSON');
            $api_error = 'The API returned an unreadable response' . ($http ? " (HTTP {$http})" : '') . '.'
                . _ai_raw_debug($raw, $http);
            break;
        }

        $write_status('received', ['iteration' => $iter + 1,
                                   'last_call_ms' => (int)((microtime(true) - $call_started) * 1000)]);

        // One capture point for all three wire families, before the family-specific
        // branches — every pass adds a row to the run log's usage table, with its time.
        $_u = ai_usage_tokens($data);
        $debug_usage[] = ai_call_row($_u, $call_started);
        if ($_u['in'] || $_u['out']) {
            wiki_ai_usage_add((int)($ai_user['uid'] ?? 0), $_u['in'], $_u['out']);   // the daily count
        }

        // Detect error responses
        if (isset($data['error'])) {
            $emsg = $data['error']['message'] ?? 'Unknown API error.';
            // Models disagree about which tuning parameters they accept, and the
            // model_rules table cannot know every gateway alias — so swap the token
            // param, or drop the sampling/thinking params, and retry once each.
            if ($family !== 'anthropic' && !$token_param_swapped && _is_token_param_error($emsg)) {
                $openai_token_param  = $openai_token_param === 'max_tokens' ? 'max_completion_tokens' : 'max_tokens';
                $token_param_swapped = true;
                continue;
            }
            if (!$drop_temperature && _is_sampling_param_error($emsg)) {
                $drop_temperature = true;
                continue;
            }
            if (!$drop_thinking && $sent_thinking && _is_thinking_param_error($emsg)) {
                $drop_thinking = true;
                continue;
            }
            $api_error = $emsg . _ai_raw_debug($raw, $http);
            break;
        }
        if (($data['type'] ?? '') === 'error') {
            $api_error = ($data['error']['message'] ?? 'Unknown API error.') . _ai_raw_debug($raw, $http);
            break;
        }

        if ($family === 'anthropic') {
            if (($data['stop_reason'] ?? '') === 'max_tokens') {
                $api_error = wiki_ai_truncated_error($max_tokens, $is_thinking);
                break;
            }
            $tool_uses = array_values(array_filter($data['content'] ?? [], fn($b) => ($b['type'] ?? '') === 'tool_use'));
            if ($tool_uses) {
                $tools_called = true;
                $assistant_content = $data['content'];
                foreach ($assistant_content as &$_blk) {
                    if (($_blk['type'] ?? '') === 'tool_use' && $_blk['input'] === []) {
                        $_blk['input'] = new stdClass();
                    }
                }
                unset($_blk);
                $messages[] = ['role' => 'assistant', 'content' => $assistant_content];
                $results = [];
                foreach ($tool_uses as $tu) {
                    $results[] = [
                        'type'        => 'tool_result',
                        'tool_use_id' => $tu['id'],
                        'content'     => $exec_tool($tu['name'] ?? '', $tu['input'] ?? []),
                    ];
                }
                $messages[] = ['role' => 'user', 'content' => $results];
                continue;
            }
            $text_blocks = array_filter($data['content'] ?? [], fn($b) => ($b['type'] ?? '') === 'text');
            $candidate   = trim(implode("\n", array_column(array_values($text_blocks), 'text')));
            if (!$tools_called && $candidate !== '' && $iter < 3) {
                $messages[] = ['role' => 'assistant', 'content' => $data['content']];
                $messages[] = ['role' => 'user',      'content' => 'Please proceed now using the available wiki tools.'];
                continue;
            }
            $note  = _omitted_content_note($data['content'] ?? [], ['text', 'thinking', 'redacted_thinking', 'tool_use']);
            $reply = $note ? trim($candidate . "\n\n" . $note) : $candidate;
            break;

        } elseif ($family === 'openai-responses') {
            $parsed = _openai_responses_parse($data);
            if ($parsed['tool_calls']) {
                $tools_called = true;
                // Echo the model's output items back, then append each tool result.
                foreach ($parsed['output'] as $it) $messages[] = $it;
                foreach ($parsed['tool_calls'] as $call) {
                    $messages[] = [
                        'type'    => 'function_call_output',
                        'call_id' => $call['call_id'],
                        'output'  => $exec_tool($call['name'], $call['args']),
                    ];
                }
                continue;
            }
            if ($parsed['truncated']) {
                $api_error = wiki_ai_truncated_error($max_tokens, $is_thinking);
                break;
            }
            $reply = $parsed['text'];
            if (!empty($parsed['omitted'])) $reply = trim($reply . "\n\n" . $parsed['omitted']);
            break;

        } else {
            $choice = $data['choices'][0] ?? [];
            // Before the tool-call branch, as in the anthropic one: a truncated response
            // can carry half a tool call, whose arguments JSON will not parse.
            if (($choice['finish_reason'] ?? '') === 'length') {
                $api_error = wiki_ai_truncated_error($max_tokens, $is_thinking);
                break;
            }
            if (($choice['finish_reason'] ?? '') === 'tool_calls') {
                $tool_calls = $choice['message']['tool_calls'] ?? [];
                if (!$tool_calls) {
                    // Signalled a tool call and sent none. Used to break silently, which
                    // then surfaced as "No response was generated".
                    $api_error = 'The model signalled a tool call but sent none. ['
                              . _ai_message_shape($choice) . ']';
                    break;
                }
                $messages[] = $choice['message'];
                foreach ($tool_calls as $tc) {
                    $fn_args = json_decode($tc['function']['arguments'] ?? '{}', true) ?? [];
                    $messages[] = [
                        'role'         => 'tool',
                        'tool_call_id' => $tc['id'] ?? '',
                        'content'      => $exec_tool($tc['function']['name'] ?? '', $fn_args),
                    ];
                }
                continue;
            }
            [$reply, $note] = _openai_chat_content($choice['message']['content'] ?? '');
            // Fallback: the model emitted a tool call as text instead of via the
            // structured tool_calls field — execute it and keep looping rather than
            // returning the raw JSON as the answer.
            $fb = _extract_text_tool_call($reply, _tool_names($tools));
            if ($fb) {
                $tools_called = true;
                $fb_id = 'fallback_' . $iter;
                $messages[] = ['role' => 'assistant', 'content' => null, 'tool_calls' => [[
                    'id' => $fb_id, 'type' => 'function',
                    'function' => ['name' => $fb['name'], 'arguments' => json_encode($fb['args'])],
                ]]];
                $messages[] = ['role' => 'tool', 'tool_call_id' => $fb_id, 'content' => $exec_tool($fb['name'], $fb['args'])];
                $reply = null;
                continue;
            }
            if ($note) $reply = trim($reply . "\n\n" . $note);
            if ($reply === '') {
                // Nothing usable in `content`. Record what the message did contain, for
                // the error if it comes to that.
                $no_reply_note = _ai_message_shape($choice);
                $_reason_text  = _ai_reasoning_only_text($choice);
                if ($_reason_text !== '') {
                    // Ask once for the answer, mirroring the nudge the anthropic branch
                    // already does when a model narrates instead of acting. This used to
                    // report a failure and tell the operator to lower Reasoning effort —
                    // advice that is sometimes right but throws away a run that had only
                    // stopped one turn early.
                    if (!$nudged_for_final && $iter < $max_iters - 1) {
                        $nudged_for_final = true;
                        $messages[] = ['role' => 'assistant', 'content' => $_reason_text];
                        $messages[] = ['role' => 'user', 'content' =>
                            'That was your reasoning, not an answer. Give the final answer now, as plain text.'];
                        $reply = null;
                        continue;
                    }
                    // Asked, and still nothing: the reasoning is everything the model
                    // produced, so hand it over rather than losing the run entirely.
                    // Labelled, because it is analysis and not a composed answer.
                    $reply = $_reason_text . WIKI_AI_REASONING_ONLY_NOTE;
                    break;
                }
            }
            break;
        }
    }

    // The accounting is attached to every outcome, failures included — a run that
    // died on a context-length error is exactly when the breakdown is worth reading.
    // A thinking run raises max_tokens above the configured value (see above), so
    // report the ceiling actually sent and say where it came from.
    $cfg_max = (int)($config['max_tokens'] ?? 4096);
    $debug_usage = ai_attach_call_tools($debug_usage, $call_tools);
    $debug_text = ai_debug_report_text($debug_blocks, $debug_usage, $model, $api_call_count,
                                       (int)((microtime(true) - $dbg_started) * 1000), $max_tokens,
                                       $max_tokens > $cfg_max
                                           ? '(raised from the configured ' . number_format($cfg_max) . ' for this extended-reasoning run)'
                                           : '(AI user setting)');

    if ($api_error) {
        return ['reply' => null, 'error' => $api_error, 'debug' => $debug_text]
            + (!empty($paused_stop) ? ['limited' => ['scope' => 'paused', 'stopped' => true]] : []);
    }
    if (!$reply) {
        if ($iter >= $max_iters) {
            return ['reply' => null, 'error' => 'Stopped after too many tool calls without producing a response.', 'debug' => $debug_text];
        }
        // "No response was generated" is a lie when the run called tools: the work may
        // well have happened — a page written, a message posted into the thread — and
        // only the closing sentence is missing. Reporting it as a flat failure sends the
        // reader looking for work that is already done, so name what ran.
        if ($tools_called || $status_tools) {
            $ran = $status_tools ? implode(', ', array_unique($status_tools)) : 'tools';
            return ['reply' => null, 'debug' => $debug_text,
                    'error' => 'The run finished without a closing message, but it did call: ' . $ran
                             . '. Any changes those made are already saved — only the summary is missing.'];
        }
        return ['reply' => null, 'debug' => $debug_text,
                'error' => 'No response was generated.'
                         . ($no_reply_note !== '' ? ' [' . $no_reply_note . ']' : '')];
    }

    if ($mcp_calls_log) {
        $unique = array_unique($mcp_calls_log);
        $reply .= "\n\n---\n*MCP tools used: " . implode(', ', $unique) . '*';
    }

    return ['reply' => $reply, 'error' => null, 'debug' => $debug_text];
}
