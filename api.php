<?php
// Astucia Wiki — Copyright (C) 2026 Mads Rotwitt
// Free software under the GNU GPL v3 or later. See LICENSE for the full notice,
// or <https://www.gnu.org/licenses/>. Distributed WITHOUT ANY WARRANTY.
// =================================================================
// PHP WIKI - BACKEND API
// =================================================================

require_once 'config.php';
require_once 'logger.php';
require_once 'mailer.php';
require_once __DIR__ . '/ai_core.php';
require_once __DIR__ . '/agent_jobs.php';
require_once __DIR__ . '/schedule.php';
require_once __DIR__ . '/service_auth.php';
require_once __DIR__ . '/chat_retention.php';
require_once __DIR__ . '/system_prompt_gallery.php';
require_once __DIR__ . '/space_settings.php';
require_once __DIR__ . '/maps.php';
require_once __DIR__ . '/lists.php';      // wiki_list_check() on every .list save
require_once __DIR__ . '/mentions.php';
require_once __DIR__ . '/frontmatter.php';
require_once __DIR__ . '/audit.php';
require_once __DIR__ . '/llm_trace.php';
require_once __DIR__ . '/wikilinks.php';
require_once __DIR__ . '/realtime.php';
require_once __DIR__ . '/page_chat.php';
require_once __DIR__ . '/memory.php';
require_once __DIR__ . '/skills.php';
require_once __DIR__ . '/remember_me.php';
require_once __DIR__ . '/accounts.php';
require_once __DIR__ . '/passwords.php';
require_once __DIR__ . '/setup.php';      // the setup checklist (modules/setup)
require_once __DIR__ . '/ai_handoff.php'; // an AI's reply mentioning another AI user hands off to it

session_start();
wiki_remember_restore();   // OTP "keep me signed in" — before anything reads $_SESSION['user']

// --- Service Token auth (AI users: wk_ai_…, API Accounts: wk_sys_…) ---
$ai_auth_user = resolve_service_token_auth();

// "Pause all AI users" (US-0027) holds an outside agent borrowing an AI user's token too.
// Refused with the reason rather than as an unknown token, so the agent's log says what
// happened. (MCP is refused per tool call, in execute_ai_tool().) API accounts carry on.
if ($ai_auth_user && !empty($ai_auth_user['is_ai']) && wiki_ai_paused()) {
    header('HTTP/1.1 503 Service Unavailable');
    header('Content-Type: application/json');
    echo json_encode(['success' => false, 'paused' => true, 'message' => wiki_ai_paused_text()]);
    exit;
}
// An AI user's token reaches REST only when an administrator allowed it (wiki_ai_rest_allowed);
// mcp.php, where every guard applies, is its door otherwise.
if ($ai_auth_user && !wiki_ai_rest_allowed($ai_auth_user)) {
    header('HTTP/1.1 403 Forbidden');
    header('Content-Type: application/json');
    echo json_encode(['success' => false, 'rest_refused' => true, 'message' => wiki_ai_rest_refused_text()]);
    exit;
}

// --- Role-based access control ---
function get_current_role() {
    global $ai_auth_user;
    if (!AUTHENTICATION_ENABLED) return 'admin';
    // An AI user with no writing tool ticked is a reader on REST (wiki_ai_rest_role).
    if ($ai_auth_user) return wiki_ai_rest_role($ai_auth_user);
    return $_SESSION['user']['role'] ?? 'reader';
}

function get_current_actor() {
    global $ai_auth_user;
    if (!AUTHENTICATION_ENABLED || (!isset($_SESSION['user']) && !$ai_auth_user)) return ['uid' => null, 'name' => null];
    if ($ai_auth_user) return ['uid' => $ai_auth_user['uid'] ?? null, 'name' => $ai_auth_user['name'] ?? null];
    return ['uid' => $_SESSION['user']['uid'] ?? null, 'name' => $_SESSION['user']['name'] ?? null];
}

// Allow unauthenticated visitors as readers when anonymous access is enabled.
$_anonymous_reader = AUTHENTICATION_ENABLED
    && defined('ANONYMOUS_ACCESS_ENABLED') && ANONYMOUS_ACCESS_ENABLED
    && !isset($_SESSION['user']) && !$ai_auth_user;

// If authentication is enabled and neither session, AI token, nor anonymous access is valid, deny.
if (AUTHENTICATION_ENABLED && !$_anonymous_reader && !isset($_SESSION['user']) && !$ai_auth_user) {
    header('HTTP/1.1 401 Unauthorized');
    echo json_encode(['success' => false, 'message' => 'Authentication required.']);
    exit;
}

require_once 'indexer.php';
require_once 'graph.php';
require_once 'content_health.php';
require_once 'search_index.php';
require_once 'index_sync.php';

// An empty draw.io diagram: "Blank diagram", and the fallback for a Space without a
// templates/default.drawio. The same document the bundled default.drawio holds.
const WIKI_BLANK_DRAWIO = '<?xml version="1.0" encoding="UTF-8"?>' . "\n"
    . '<mxfile host="app.diagrams.net"><diagram name="Page-1" id="blank"><mxGraphModel dx="906" dy="1047" grid="1" gridSize="10" guides="1" tooltips="1" connect="1" arrows="1" fold="1" page="1" pageScale="1" pageWidth="827" pageHeight="1169" math="0" shadow="0"><root><mxCell id="0" /><mxCell id="1" parent="0" /></root></mxGraphModel></diagram></mxfile>' . "\n";

// --- API ROUTER ---
if (isset($_REQUEST['action'])) {
    header('Content-Type: application/json');

    if (!is_dir(PAGES_DIR)) {
        mkdir(PAGES_DIR, 0777, true);
    }

    // Resolve active space directory from the request param.
    // Defaults to PAGES_DIR for space-agnostic actions (admin, list_spaces, etc.).
    $space_dir = PAGES_DIR;
    $_sp = trim($_REQUEST['space'] ?? '');
    if ($_sp !== '') {
        $_sp_safe = basename($_sp);
        $_sp_candidate = rtrim(PAGES_DIR, '/') . '/' . $_sp_safe;
        if (is_dir($_sp_candidate) && $_sp_safe[0] !== '.') {
            // ACL: non-admins (session users, AI Users, and API Accounts alike)
            // can only access spaces they are granted. null = all spaces.
            if (AUTHENTICATION_ENABLED) {
                $allowed_spaces = actor_spaces_filter(get_current_role(), $ai_auth_user);
                if ($allowed_spaces !== null && !in_array($_sp_safe, $allowed_spaces, true)) {
                    header('HTTP/1.1 403 Forbidden');
                    echo json_encode(['success' => false, 'message' => 'Access denied to this space.']);
                    exit;
                }
            }
            $space_dir = $_sp_candidate;
        }
    }

    // One-shot migrations, marked by `schema` in users.json. The connections one runs the
    // email one first: each is a step, and they only make sense in order.
    wiki_migrate_llm_connections();
    // Not a numbered step: plain service tokens become hashes whenever any are left.
    wiki_migrate_service_tokens();

    $indexer = new PageIndexer($space_dir);

    // SQLite FTS5 search index (null when SEARCH_ENGINE !== 'sqlite').
    $search_idx = null;
    if (defined('SEARCH_ENGINE') && SEARCH_ENGINE === 'sqlite') {
        try { $search_idx = new SearchIndex(); } catch (\Throwable $_sie) {}
    }
    // Helper: space name for the current request's space_dir.
    function _sidx_space(): string {
        global $space_dir;
        return basename(rtrim($space_dir, '/'));
    }

    // Fills a newly created space directory with its start page and a copy of the
    // app-level templates. Shared by create_space and wiki_ensure_default_space so a
    // space bootstrapped automatically is indistinguishable from a hand-made one.
    function wiki_scaffold_space(string $space_dir_new, ?int $uid = null, ?string $user_name = null): void {
        $main_md = rtrim($space_dir_new, '/') . '/Main.md';
        if (!file_exists($main_md)) {
            // The start page is a tour of the features, kept as a file so it can be edited
            // as Markdown rather than as a PHP string. %APP_TITLE% is the only substitution.
            $tour = @file_get_contents(__DIR__ . '/defaults/Main.md');
            if ($tour === false) $tour = "# Welcome to %APP_TITLE%\n\nFull documentation is at [astucia.wiki](https://astucia.wiki).\n";
            file_put_contents($main_md, str_replace('%APP_TITLE%', APP_TITLE, $tour));
            $sc_indexer = new PageIndexer($space_dir_new);
            $sc_id = $sc_indexer->addPage('Main.md', $uid, $user_name);
            // Stamped like any other new page (create_file does the same), so a Space
            // created with stamping on does not start with the one page that lacks the
            // four fields. Only works if the Space's settings are saved *before* this
            // runs, which is why create_space stores them first.
            if ($sc_id !== null && wiki_space_dir_fm_autostamp($space_dir_new) === 'on') {
                wiki_fm_autostamp_file($main_md, $sc_indexer->getAllPages()[$sc_id] ?? null, $user_name);
            }
        }
        $src_templates = __DIR__ . '/templates';
        $dst_templates = rtrim($space_dir_new, '/') . '/templates';
        if (is_dir($src_templates) && !is_dir($dst_templates) && mkdir($dst_templates, 0755)) {
            foreach (new DirectoryIterator($src_templates) as $tpl) {
                if ($tpl->isDot() || !$tpl->isFile()) continue;
                copy($tpl->getPathname(), $dst_templates . '/' . $tpl->getFilename());
            }
        }
    }

    /**
     * Guarantee that a wiki has at least one Space.
     *
     * Content is meant to live in Spaces: once any Space exists the UI can no longer
     * select PAGES_DIR itself, so anything sitting at the root becomes unreachable.
     * A fresh install therefore gets a "Main" Space rather than being left pointing at
     * the root — and because this runs before the start-page check, the start page is
     * created inside that Space instead of at the root.
     *
     * Deliberately does nothing when the root already holds content files: creating a
     * Space at that point would hide an existing wiki's pages behind a directory the UI
     * cannot open. Such an install keeps working as it always has.
     *
     * @return string|null The Space that was created, or null if nothing was done.
     */
    function wiki_ensure_default_space(): ?string {
        $root = rtrim(PAGES_DIR, '/');
        $entries = @scandir($root);
        if ($entries === false) return null;

        $has_root_content = false;
        foreach ($entries as $e) {
            if ($e === '.' || $e === '..' || $e[0] === '.') continue;
            if (is_dir($root . '/' . $e)) return null;              // a Space already exists
            if ($e === 'index.json' || $e === 'graph.json' || $e === WIKI_TAX_FILE) continue; // sidecars, not content
            if (in_array(strtolower(pathinfo($e, PATHINFO_EXTENSION)), PageIndexer::CONTENT_EXTS, true)) {
                $has_root_content = true;
            }
        }
        if ($has_root_content) return null;   // pre-existing root wiki — leave it alone

        $name = 'Main';
        $dir  = $root . '/' . $name;
        if (!is_dir($dir) && !@mkdir($dir, 0755)) return null;
        // Nobody chose this Space's settings, so it gets what an admin chose for new
        // Spaces — saved before the scaffold, which reads them (stamping the start page).
        wiki_space_policy_set($name, wiki_space_defaults());
        $actor = get_current_actor();
        wiki_scaffold_space($dir, $actor['uid'] ?? null, $actor['name'] ?? null);
        return $name;
    }

    // Pick up content added/removed/edited outside the wiki (rsync, git pull, an editor
    // writing straight into PAGES_DIR). Debounced and lock-guarded, so the common case
    // is one small stamp-file read; see index_sync.php for why this is here rather than
    // in cron or a filesystem watcher. Runs before the action so the request that
    // notices drift already serves the reconciled index.
    if (($_REQUEST['action'] ?? '') !== 'indexfiles') {   // that action rebuilds unconditionally anyway
        try { index_sync_maybe($space_dir, $indexer, $search_idx); } catch (\Throwable $_isy) {}
    }

    // Session timeout check — app-level idle expiry, more reliable than PHP GC.
    if (AUTHENTICATION_ENABLED && isset($_SESSION['user'])) {
        $session_timeout = defined('SESSION_TIMEOUT') ? SESSION_TIMEOUT : 3600;
        $last_activity   = $_SESSION['last_activity'] ?? time();
        if (time() - $last_activity > $session_timeout) {
            session_unset();
            session_destroy();
            echo json_encode(['success' => false, 'session_expired' => true, 'message' => 'Session expired. Please log in again.']);
            exit;
        }
        $_SESSION['last_activity'] = time();
    }

    function sanitize_path($path) {
        global $space_dir, $ai_auth_user;
        $path = str_replace('..', '', $path);
        $path = ltrim($path, '/');
        $abs  = $space_dir . '/' . $path;

        // The wiki-wide taxonomy is at the root of PAGES_DIR, where a space-less request's
        // paths resolve too. It is edited through the Taxonomy admin page and nowhere else.
        if (wiki_tax_is_reserved($abs)) throw new Exception('That name is reserved for the taxonomy.');

        // A Space's skills/ folder is written by administrators only — see skills.php. The
        // flag is set in the bootstrap for writing actions by anyone else, so every action's
        // path is covered here, the folder itself included (create, delete, rename *to* it).
        if (!empty($GLOBALS['_wiki_skill_guard']) && wiki_skill_guarded_abs($abs)) {
            throw new Exception('Only an administrator can change skills.');
        }

        // The ?space= guard in the bootstrap covers the parameter; this covers the path.
        // With no ?space= the base is PAGES_DIR itself, so a *relative* path of
        // "Bravo/secret.md" reaches Bravo without the parameter ever being set and without
        // the guard ever running. Asking which Space the resolved path lands in catches
        // that, and it is asked here because every action's file access comes through this
        // one function.
        if (AUTHENTICATION_ENABLED) {
            $allowed = actor_spaces_filter(get_current_role(), $ai_auth_user);
            if ($allowed !== null) {
                // realpath() for something that exists; for a path being created, resolve
                // the deepest parent that does, since that is what decides the Space.
                $probe = $abs;
                while ($probe !== '' && !file_exists($probe)) {
                    $parent = dirname($probe);
                    if ($parent === $probe) break;
                    $probe = $parent;
                }
                $real = realpath($probe);
                if ($real === false || !wiki_space_allowed($allowed, wiki_path_space($real))) {
                    throw new Exception('Access denied to this space.');
                }
            }
        }
        return $abs;
    }

    // ── Files libraries ─────────────────────────────────────────────────────────────
    // A files library is a directory carrying a `.filesfolder` marker. It holds arbitrary
    // files and, below it, plain subfolders (no marker of their own). Every path into one
    // comes through these two helpers, so the library check, the dot-name rule and the
    // Space guard in sanitize_path() are applied once.

    /** A name of one path segment inside a library: no separators, control characters or dot-prefix. */
    function ff_clean_name(string $name): string {
        // The rule itself is wiki_lib_clean_name() (files_library.php), shared with the AI tools.
        $clean = wiki_lib_clean_name($name);
        if ($clean === '') throw new Exception('Invalid name.');
        return $clean;
    }

    /**
     * [library abs, target dir abs, normalised sub] for `$sub` (a library-relative folder
     * path, '' for the library itself). Each segment is cleaned, so `..`, `.git` and the
     * marker itself are refused rather than resolved.
     */
    function ff_library_dir(string $library_rel, string $sub = ''): array {
        $lib = rtrim(sanitize_path($library_rel), '/');
        if (!is_dir($lib) || !file_exists($lib . '/.filesfolder')) throw new Exception('Not a files library.');
        $parts = array_values(array_filter(explode('/', str_replace('\\', '/', $sub)), fn($p) => $p !== ''));
        $parts = array_map('ff_clean_name', $parts);
        return [$lib, $parts ? $lib . '/' . implode('/', $parts) : $lib, implode('/', $parts)];
    }

    /** Remove a file, or a directory and everything in it. */
    function ff_remove(string $abs): bool {
        if (is_link($abs) || is_file($abs)) return unlink($abs);
        if (!is_dir($abs)) return false;
        foreach (array_diff(scandir($abs), ['.', '..']) as $e) {
            if (!ff_remove($abs . '/' . $e)) return false;
        }
        return rmdir($abs);
    }

    // Returns [abs_path, rel_path, PageIndexer] for a destination that may be in another space.
    // Throws Exception if the space doesn't exist or the user lacks access.
    function resolve_target($new_path_raw, $target_space_name = '') {
        global $space_dir;
        if ($target_space_name !== '' && basename($target_space_name) !== basename($space_dir)) {
            $safe = basename($target_space_name);
            if ($safe[0] === '.') throw new Exception('Invalid target space.');
            $target_base = rtrim(PAGES_DIR, '/') . '/' . $safe;
            if (!is_dir($target_base)) throw new Exception('Target space does not exist.');
            if (AUTHENTICATION_ENABLED) {
                global $ai_auth_user;
                $allowed = actor_spaces_filter(get_current_role(), $ai_auth_user);
                if ($allowed !== null && !in_array($safe, $allowed, true))
                    throw new Exception('Access denied to target space.');
            }
            $clean = ltrim(str_replace('..', '', $new_path_raw), '/');
            // The cross-space branch does not pass through sanitize_path(), so it carries
            // the skills guard itself: a move *into* another Space's skills/ is a write there.
            if (!empty($GLOBALS['_wiki_skill_guard']) && wiki_skill_guarded_abs($target_base . '/' . $clean)) {
                throw new Exception('Only an administrator can change skills.');
            }
            return [$target_base . '/' . $clean, $clean, new PageIndexer($target_base)];
        }
        return [sanitize_path($new_path_raw), ltrim(str_replace('..', '', $new_path_raw), '/'), null];
    }

    // --- Git helpers ---
    require_once __DIR__ . '/git_helpers.php';

    function page_meta($data) {
        return [
            'created'   => $data['created']   ?? null,
            'updated'   => $data['updated']   ?? null,
            'createdBy' => $data['createdBy'] ?? null,
            'updatedBy' => $data['updatedBy'] ?? null,
            'tags'      => $data['tags']      ?? [],
        ];
    }

    function generate_ai_service_token() {
        return 'wk_ai_' . bin2hex(random_bytes(24));
    }

    function generate_api_service_token() {
        return 'wk_sys_' . bin2hex(random_bytes(24));
    }

    // The avatar ids an AI user may carry: exactly the vendored set in avatars/avatars.json.
    // A whitelist, because the id becomes part of an <img> URL in every chat bubble.
    function wiki_ai_avatar_ids(): array {
        static $ids = null;
        if ($ids !== null) return $ids;
        $j = json_decode((string)@file_get_contents(__DIR__ . '/avatars/avatars.json'), true);
        $ids = [];
        foreach ((is_array($j) ? $j : []) as $a) {
            $id = (string)($a['id'] ?? '');
            if (preg_match('/^[a-z0-9-]+$/', $id) && is_file(__DIR__ . "/avatars/$id.svg")) $ids[] = $id;
        }
        return $ids;
    }

    // What every browser is told about every user — get_user_list's payload, and nothing
    // else: no email, no role, no token. One function, because the change stamp below is
    // computed from it and must move exactly when this does.
    function wiki_public_user_list(?array $users = null): array {
        if ($users === null) {
            $f = WIKI_SYSTEM_DATA . 'users.json';
            $users = is_file($f) ? (json_decode((string)file_get_contents($f), true)['users'] ?? []) : [];
        }
        return array_values(array_map(fn($u) => [
            'uid'       => $u['uid']  ?? 0,
            'name'      => $u['name'] ?? '',
            'is_ai'     => !empty($u['is_ai']),
            'is_system' => !empty($u['is_system']),
            // A switched-off AI user stays in the list — its old messages still need its name
            // and avatar — but the composers leave it out of the # type-ahead and focus.
            'disabled'  => wiki_ai_disabled($u),
            // The composer needs this before it sends: a background AI gets an
            // ETA toast, not the waiting modal.
            'always_background' => !empty($u['ai_config']['always_background']),
            // Drawn in every chat bubble and comment (modules/core/avatars.js). An AI
            // user's is set by an admin, a person's in My Preferences.
            'avatar'    => (string)(!empty($u['is_ai']) ? ($u['ai_config']['avatar'] ?? '') : ($u['avatar'] ?? '')),
        ], $users));
    }

    // "Has the user list changed": a hash of the list browsers are actually shown, not of
    // users.json. The file is rewritten for things no browser displays — a login stamps
    // lastLogin, opening My Mentions stamps mentionsSeenAt — and hashing the bytes would
    // send every open browser to refetch the list after each of them. A hash rather than
    // mtime+size because an avatar swap is often the same length ("owl" → "cat") and two
    // saves inside one second would then share both.
    // The chat polls carry it (`users_rev`), so a browser refetches get_user_list once when
    // it moves and never otherwise; it is also what decides whether a request publishes
    // the realtime users event.
    function wiki_users_rev(?array $public = null): string {
        return hash('crc32b', json_encode($public ?? wiki_public_user_list()));
    }

    function _load_mcp_servers(): array {
        if (!defined('WIKI_SYSTEM_DATA')) return [];
        $file = WIKI_SYSTEM_DATA . 'mcp_servers.json';
        return file_exists($file) ? (json_decode(file_get_contents($file), true) ?? []) : [];
    }

    function _save_mcp_servers(array $servers): void {
        if (!defined('WIKI_SYSTEM_DATA')) return;
        file_put_contents(WIKI_SYSTEM_DATA . 'mcp_servers.json', json_encode($servers, JSON_PRETTY_PRINT));
    }

    function _mcp_jsonrpc_test(string $base_url, ?string $auth_header_line, string $method, array $params = [], array $extra_headers = []): array {
        if (!function_exists('curl_init')) return ['ok' => false, 'error' => 'curl not available', 'data' => null];
        $headers = [
            'Content-Type: application/json',
            'Accept: application/json, text/event-stream',
        ];
        if ($auth_header_line) $headers[] = $auth_header_line;
        foreach ($extra_headers as $line) $headers[] = $line;

        // Map a low-level _mcp_http_rpc() result to this function's ok/error/data
        // contract, preserving the HTTP>=400 failure signal for the Test button.
        $as_test = function (array $r): array {
            if (isset($r['error']))         return ['ok' => false, 'error' => $r['error'], 'data' => null];
            if (($r['http'] ?? 200) >= 400) return ['ok' => false, 'error' => 'HTTP ' . ($r['http'] ?? '?'), 'data' => $r['result'] ?? null];
            return ['ok' => true, 'error' => null, 'data' => $r['result'] ?? []];
        };

        // Mirror the runtime MCP client (_mcp_jsonrpc): perform the Streamable HTTP
        // handshake so stateful servers are tested the same way they're used —
        // initialize, capture any Mcp-Session-Id, send the initialized
        // notification, then the real method carrying the session. Stateless
        // servers return no session id and the call proceeds directly; a server
        // that doesn't support initialize falls back to a direct call.
        if ($method === 'initialize') {
            return $as_test(_mcp_http_rpc($base_url, $headers, 'initialize', $params, 15));
        }
        $init = _mcp_http_rpc($base_url, $headers, 'initialize', [
            'protocolVersion' => '2025-03-26',
            'capabilities'    => (object)[],
            'clientInfo'      => ['name' => 'AstuciaWiki', 'version' => '1.0'],
        ], 15);
        $session = $init['session'] ?? null;
        if (!isset($init['error']) && $session) {
            _mcp_http_rpc($base_url, $headers, 'notifications/initialized', null, 15, $session, true);
            return $as_test(_mcp_http_rpc($base_url, $headers, $method, $params, 15, $session));
        }
        return $as_test(_mcp_http_rpc($base_url, $headers, $method, $params, 15));
    }

    function wiki_error_log_dir() {
        if (!defined('LOG_DIR') || !LOG_DIR) return null;
        return rtrim(LOG_DIR, '/') . '/';
    }

    function write_wiki_error($message, $page = '', $actor_name = '', $ip = '') {
        $dir = wiki_error_log_dir();
        if (!$dir) return;
        if (!is_dir($dir)) @mkdir($dir, 0755, true);
        $file = $dir . 'wiki_errors_' . date('Y-m-d') . '.log';
        $line = date('Y-m-d H:i:s') . ' | ' . $page . ' | ' . $actor_name . ' | ' . $ip . ' | ' . str_replace(["\r", "\n"], ' ', $message);
        @file_put_contents($file, $line . "\n", FILE_APPEND | LOCK_EX);
    }

    require_once __DIR__ . '/wiki_ai_tools.php';

    function trigger_ai_response($ai_user, $chat_file, $chat_data, $indexer, $space_dir, $placeholder_id = null) {
        // How far down a chain of AI-to-AI requests this run is (its placeholder's hand-off
        // record), for wiki_ask_ai_user: a question it asks is one hop further.
        $GLOBALS['_wiki_ai_run_hop'] = 0;
        foreach ($chat_data['messages'] ?? [] as $_hm) {
            if ($placeholder_id !== null && (int)($_hm['id'] ?? -1) === (int)$placeholder_id) {
                $GLOBALS['_wiki_ai_run_hop'] = (int)($_hm['handoff']['hop'] ?? 0);
                break;
            }
        }
        $config        = wiki_ai_effective_config($ai_user);   // connection fields laid over ai_config
        $provider      = $config['provider']         ?? 'openai';
        $family        = llm_family($provider);
        $api_url       = $config['api_url']          ?? '';
        if ($api_url === '') $api_url = llm_default_url($provider);
        $api_key       = $config['api_key']          ?? '';
        $model         = $config['model']            ?? 'gpt-4o';
        $system_prompt = _resolve_system_prompt($config);
        $context_msgs  = (int)($config['context_messages'] ?? 10);
        $max_tokens    = (int)($config['max_tokens']       ?? 4096);
        $temperature   = (float)($config['temperature']    ?? 0.7);
        $extra_lines   = _extra_header_lines($config['extra_headers'] ?? []);
        if (!$api_key || !$api_url || !function_exists('curl_init')) return;

        $status_file = $chat_file . '.ai-status.' . (int)$placeholder_id;
        $started_at  = microtime(true);
        $api_call_count = 0;
        $tools_log   = [];
        $write_status = function(string $step, array $extra = []) use ($status_file, &$started_at, &$api_call_count, &$tools_log, $model, $context_msgs) {
            file_put_contents($status_file, json_encode(array_merge([
                'step'             => $step,
                'model'            => $model,
                'context_messages' => $context_msgs,
                'api_calls'        => $api_call_count,
                'tools_used'       => $tools_log,
                'elapsed_ms'       => (int)((microtime(true) - $started_at) * 1000),
            ], $extra)));
        };
        $write_status('preparing');

        $ai_uid     = (int)($ai_user['uid'] ?? -2);
        $space_name = basename($space_dir);
        $chat_name  = basename($chat_file, '.chat');

        // Where the AI is. Without an explicit current folder, models invent a
        // plausible-looking path ("Notes/…") for a new page instead of writing it
        // next to the chat they were asked in — so state the folder and spell out
        // the resulting path, since the tool takes a relative path string.
        $chat_dir_rel = ltrim(str_replace(rtrim($space_dir, '/'), '', dirname($chat_file)), '/');
        // Prepend wiki context so the AI knows where it is and what tools are available.
        // Built by ai_core so the admin panel can show the same text (see
        // admin_ai_builtin_instructions) instead of a copy that drifts.
        $wiki_ctx = wiki_chat_context_prompt($space_name, $chat_name, $chat_dir_rel,
                                            $space_dir, $indexer, $config);

        // The page this chat is attached to, if any. Built by ai_core so the queued-job
        // path (an AI set to always run in the background) gets exactly the same block;
        // kept in its own variable so /debug can price it separately, since it is
        // unbounded and frequently the largest thing in the payload.
        $page_ctx = wiki_page_context_prompt($chat_file, $space_dir, $indexer);

        $full_system = $wiki_ctx . $page_ctx . $system_prompt;
        // `/skill <name>` in the message being answered puts that skill in front of the
        // model rather than leaving it to decide to fetch it.
        $_skill_trig = array_values(array_filter($chat_data['messages'], fn($m) => empty($m['pending']) && empty($m['is_debug'])));
        $full_system .= wiki_skill_invocation_prompt($space_dir, $config, (string)(end($_skill_trig)['text'] ?? ''));
        $debug_on    = !empty($chat_data['debug']);

        // Memory tools only where memory is actually on — see wiki_tool_definitions().
        $tools          = get_wiki_tools($provider,
                              wiki_ai_memory_enabled($config) && wiki_space_dir_memory($space_dir),
                              wiki_skills_active($space_dir, $config), $ai_user);
        $mcp_tool_map_c    = [];
        $mcp_calls_c       = [];
        $mcp_server_ids_c  = $config['mcp_server_ids']   ?? [];
        $mcp_instructions_c = $config['mcp_instructions'] ?? [];

        // Explicit "src:<slug>" in the triggering message forces this reply to use
        // ONLY that MCP server's tools (no built-ins, no other enabled servers) —
        // a deterministic alternative to the free-text per-server instructions
        // below. The type-ahead for this lives in chat.js / page_chat.js.
        $_trig_msgs_c   = array_values(array_filter($chat_data['messages'], fn($m) => empty($m['pending']) && empty($m['is_debug'])));
        $forced_slugs_c = _mcp_extract_forced_slugs(end($_trig_msgs_c)['text'] ?? '');

        $_add_mcp_server_tools_c = function(array $mcp_srv_c) use (&$tools, &$mcp_tool_map_c, $family) {
            foreach (_mcp_fetch_tools($mcp_srv_c) as $mt) {
                // Namespaced alias — a remote server (e.g. another AstuciaWiki's
                // mcp.php) can expose tools named identically to our own
                // built-ins, so the raw name can't be used directly.
                $alias = _mcp_tool_alias($mcp_srv_c['name'] ?? 'mcp', $mt['name']);
                if (isset($mcp_tool_map_c[$alias])) continue;
                $mcp_tool_map_c[$alias] = ['server' => $mcp_srv_c, 'real_name' => $mt['name']];
                if ($family === 'anthropic') {
                    $tools[] = ['name' => $alias, 'description' => $mt['description'], 'input_schema' => $mt['params']];
                } elseif ($family === 'openai-responses') {
                    $tools[] = ['type' => 'function', 'name' => $alias, 'description' => $mt['description'], 'parameters' => $mt['params']];
                } else {
                    $tools[] = ['type' => 'function', 'function' => ['name' => $alias, 'description' => $mt['description'], 'parameters' => $mt['params']]];
                }
            }
        };

        // Everything MCP appends to the system prompt lands here first, so /debug can
        // price the servers' guidance apart from the built-in and custom instructions.
        $mcp_extra_c   = '';
        $mcp_srv_count = 0;
        if ($mcp_server_ids_c && defined('WIKI_SYSTEM_DATA')) {
            $mcp_file_c = WIKI_SYSTEM_DATA . 'mcp_servers.json';
            if (file_exists($mcp_file_c)) {
                $all_mcp_c = json_decode(file_get_contents($mcp_file_c), true) ?? [];
                $enabled_c = array_values(array_filter($all_mcp_c, fn($s) => in_array($s['id'] ?? '', $mcp_server_ids_c, true)));
                $forced_c  = $forced_slugs_c ? array_values(array_filter($enabled_c, fn($s) => in_array(_mcp_slug($s['name'] ?? ''), $forced_slugs_c, true))) : [];

                if ($forced_c) {
                    $tools = []; // explicit source(s) referenced — built-ins and other servers excluded
                    foreach ($forced_c as $mcp_srv_c) $_add_mcp_server_tools_c($mcp_srv_c);
                    $mcp_srv_count = count($forced_c);
                    $mcp_extra_c .= "\n\nThe user explicitly requested " . implode(' and ', array_column($forced_c, 'name'))
                        . " via src: — use only the tools available to you for this reply.";
                } else {
                    foreach ($enabled_c as $mcp_srv_c) $_add_mcp_server_tools_c($mcp_srv_c);
                    $mcp_srv_count = count($enabled_c);
                    $mcp_extra_c .= wiki_mcp_guidance($enabled_c, $mcp_instructions_c);
                }
            }
        }
        $full_system .= $mcp_extra_c;

        // /newTopic sentinels, pending placeholders and /debug reports — see
        // wiki_chat_context_slice(), which the two job paths use as well so a queued
        // answer and an inline one see the same thread.
        $recent = wiki_chat_context_slice($chat_data['messages'], $context_msgs);
        // One "now" for the whole transcript: read per line, two messages written in the
        // same minute could be labelled differently because the loop crossed a second.
        $_ctx_now = time();

        // Build initial message list (provider-specific format)
        if ($family === 'anthropic') {
            $messages = [];
            foreach ($recent as $msg) {
                $role = ((int)($msg['uid'] ?? -1) === $ai_uid) ? 'assistant' : 'user';
                $messages[] = ['role' => $role, 'content' => wiki_chat_context_line($msg, $_ctx_now)];
            }
            // Anthropic requires strictly alternating roles — merge consecutive same-role messages
            $merged = [];
            foreach ($messages as $m) {
                if ($merged && end($merged)['role'] === $m['role']) {
                    $merged[count($merged) - 1]['content'] .= "\n" . $m['content'];
                } else {
                    $merged[] = $m;
                }
            }
            // First message must be user
            while ($merged && $merged[0]['role'] !== 'user') array_shift($merged);
            $messages = $merged;
        } elseif ($family === 'openai-responses') {
            // Responses "input": conversation as role/content items; system → "instructions".
            $messages = [];
            foreach ($recent as $msg) {
                $role = ((int)($msg['uid'] ?? -1) === $ai_uid) ? 'assistant' : 'user';
                $messages[] = ['role' => $role, 'content' => wiki_chat_context_line($msg, $_ctx_now)];
            }
        } else {
            $messages = [['role' => 'system', 'content' => $full_system]];
            foreach ($recent as $msg) {
                $role = ((int)($msg['uid'] ?? -1) === $ai_uid) ? 'assistant' : 'user';
                $messages[] = ['role' => $role, 'content' => wiki_chat_context_line($msg, $_ctx_now)];
            }
        }

        // /debug accounting: price every block of the first request. Measured here,
        // after the tool list is final (MCP schemas are fetched live) and the history
        // window has been sliced, so the numbers match what actually goes on the wire.
        $debug_blocks = [];
        // /debug also records the whole conversation with the model — see llm_trace.php.
        if ($debug_on) wiki_trace_start();
        $debug_usage  = [];
        if ($debug_on) {
            $hist_chars = '';
            foreach ($messages as $_dm) {
                if (($_dm['role'] ?? '') === 'system') continue; // counted as its own blocks below
                if (is_string($_dm['content'] ?? null)) $hist_chars .= $_dm['content'];
            }
            $tool_names = array_map(
                fn($t) => $t['name'] ?? ($t['function']['name'] ?? '?'),
                $tools
            );
            $mcp_tool_n = count($mcp_tool_map_c);
            $debug_blocks = [
                'Wiki instructions'   => ['tokens' => ai_token_estimate($wiki_ctx),     'note' => 'built-in'],
                'Attached page'       => ['tokens' => ai_token_estimate($page_ctx),     'note' => $page_ctx === '' ? 'none' : $chat_name . '.md'],
                'Custom system prompt'=> ['tokens' => ai_token_estimate($system_prompt), 'note' => ''],
                'MCP guidance'        => ['tokens' => ai_token_estimate($mcp_extra_c),   'note' => $mcp_srv_count . ' server' . ($mcp_srv_count === 1 ? '' : 's')],
                'Tool schemas'        => ['tokens' => ai_token_estimate(json_encode($tools)),
                                          'note'   => count($tool_names) . ' tools, ' . $mcp_tool_n . ' via MCP'],
                'Chat history'        => ['tokens' => ai_token_estimate($hist_chars),
                                          'note'   => count($recent) . ' of last ' . $context_msgs],
            ];
        }

        // Agentic loop: call API → execute tools → repeat until text reply ($max_iters below)
        $reply        = null;
        $api_error    = null;
        $tools_called = false; // tracks whether any tool has fired this session
        // OpenAI token-limit param + sampling handling (helpers in ai_core.php).
        $openai_token_param  = _openai_token_param($api_url);
        $token_param_swapped = false;
        $drop_temperature    = false;
        // Whether this AI reasons, for the truncation message: reasoning tokens come out
        // of the same ceiling, which is the usual reason a high-effort run returns nothing.
        $_inline_thinking    = wiki_ai_thinking_config($config) !== null;
        $nudged_for_final    = false;   // one "give the answer" turn, never a loop of them
        // Reserve the final iteration for a tool-free answer: if the model keeps
        // calling tools right up to the cap, forbid tools on the last pass so it
        // must return text — instead of failing with "too many tool calls".
        $max_iters = 10;
        // Every tool call in this loop, whichever wire family asked for it: the four
        // branches below used to repeat this block each. It also records the call for
        // /debug's call table, under the API call whose response asked for it.
        $debug_tools = [];
        $run_tool = function (string $_tname, array $_args) use (
            &$mcp_tool_map_c, &$mcp_calls_c, &$tools_log, &$iter, &$api_call_count, &$debug_tools,
            $debug_on, $write_status, $ai_user, $indexer, $space_dir
        ): string {
            $_is_mcp   = isset($mcp_tool_map_c[$_tname]);
            $_tdisplay = $_is_mcp ? ($mcp_tool_map_c[$_tname]['server']['name'] ?? '?') . ':' . $mcp_tool_map_c[$_tname]['real_name'] : $_tname;
            $tools_log[] = $_tdisplay;
            $write_status('executing_tool', ['tool' => $_tdisplay, 'iteration' => $iter + 1]);
            $_t0 = microtime(true);
            if ($_is_mcp) {
                $mcp_calls_c[] = $_tdisplay;
                $_result = _mcp_call_tool($mcp_tool_map_c[$_tname]['server'], $mcp_tool_map_c[$_tname]['real_name'], $_args);
            } else {
                $_result = execute_ai_tool($_tname, $_args, $ai_user, $indexer, $space_dir);
            }
            if ($debug_on) $debug_tools[$api_call_count][] = ai_tool_row($_tdisplay, $_args, $_t0, (string)$_result);
            return $_result;
        };
        // Cancelled (cancel_pending_chat_message) — stop before spending another model
        // call. What the run has already done through its tools stays done.
        $cancel_marker = $placeholder_id !== null ? wiki_chat_cancel_marker($chat_file, (int)$placeholder_id) : null;
        $was_cancelled = fn() => $cancel_marker !== null && is_file($cancel_marker);
        for ($iter = 0; $iter < $max_iters; $iter++) {
            if ($was_cancelled()) { @unlink($cancel_marker); @unlink($status_file); return; }
            $force_final = ($iter === $max_iters - 1);
            // The AI user's own reasoning effort applies here too: it describes the
            // model, not the delivery route. Note an inline reply is bounded by this
            // request's curl timeout, so a high-effort AI belongs on the queued setting —
            // which is why the two controls sit next to each other in the admin panel.
            $tuning = _llm_tuning_params($family, $model, $temperature, $max_tokens,
                                        wiki_ai_thinking_config($config), $drop_temperature);
            if ($family === 'anthropic') {
                $payload = ['model' => $model, 'system' => $full_system, 'messages' => $messages,
                            'max_tokens' => $max_tokens, 'tools' => $tools];
                $headers = ['Content-Type: application/json', 'x-api-key: ' . $api_key, 'anthropic-version: 2023-06-01'];
            } elseif ($family === 'openai-responses') {
                $payload = ['model' => $model, 'instructions' => $full_system, 'input' => $messages,
                            'max_output_tokens' => $max_tokens, 'tools' => $tools];
                $headers = ['Content-Type: application/json', 'Authorization: Bearer ' . $api_key];
            } else {
                $payload = ['model' => $model, 'messages' => $messages,
                            $openai_token_param => $max_tokens, 'tools' => $tools];
                $headers = ['Content-Type: application/json', 'Authorization: Bearer ' . $api_key];
            }
            $payload = array_merge($payload, $tuning);
            if ($extra_lines) $headers = array_merge($headers, $extra_lines);
            // Final pass: forbid tools so the model must produce a text reply.
            if ($force_final) $payload['tool_choice'] = $family === 'anthropic' ? ['type' => 'none'] : 'none';

            // "Pause all AI users" stops a run in progress at its next model call
            // (US-0027) — unlike a daily limit, which lets a started run finish. Tool
            // calls are refused by execute_ai_tool() meanwhile.
            if (wiki_ai_paused()) { $api_error = wiki_ai_paused_stop_text(); break; }
            $api_call_count++;
            $write_status('calling_api', ['iteration' => $iter + 1]);
            $call_start = microtime(true);
            $ch = curl_init($api_url);
            curl_setopt_array($ch, [
                CURLOPT_RETURNTRANSFER => true, CURLOPT_POST => true,
                CURLOPT_POSTFIELDS     => json_encode($payload),
                CURLOPT_HTTPHEADER     => $headers, CURLOPT_TIMEOUT => 120,
                CURLOPT_ENCODING       => '', // advertise gzip/deflate and auto-decode
            ]);
            $raw      = curl_exec($ch);
            $curl_err = curl_error($ch);
            $http     = curl_getinfo($ch, CURLINFO_HTTP_CODE);
            $last_call_ms = (int)((microtime(true) - $call_start) * 1000);
            wiki_trace_add([
                'type' => 'llm', 'url' => $api_url, 'http' => $http, 'ms' => $last_call_ms,
                // Redacted here, not at render time: the key must never enter the trace.
                'headers'  => wiki_trace_redact_headers($headers),
                'request'  => json_encode($payload),
                'response' => (string)$raw,
                'error'    => $curl_err ?: null,
            ]);
            $write_status('received', ['iteration' => $iter + 1, 'last_call_ms' => $last_call_ms]);

            if (!$raw) {
                if ($debug_on) $debug_usage[] = ai_call_row([], $call_start, ai_call_failure_label((int)$http, (string)$curl_err, curl_errno($ch)));
                $api_error = ($curl_err ?: 'No response from the API (connection failed or timed out).')
                    . ($http ? " (HTTP {$http})" : '');
                break;
            }
            $data = json_decode($raw, true);
            if (!$data) {
                if ($debug_on) $debug_usage[] = ai_call_row([], $call_start, ai_call_failure_label((int)$http, '') . ', not JSON');
                $api_error = 'The API returned an unreadable response' . ($http ? " (HTTP {$http})" : '') . '.'
                    . _ai_raw_debug($raw, $http);
                break;
            }

            // One capture point for all three wire families, before the family-specific
            // branches — every pass adds a row to the /debug usage table, with its time.
            $_u = ai_usage_tokens($data);
            if ($debug_on) $debug_usage[] = ai_call_row($_u, $call_start);
            if ($_u['in'] || $_u['out']) {
                wiki_ai_usage_add((int)($ai_user['uid'] ?? 0), $_u['in'], $_u['out']);   // the daily count
            }

            // Detect error responses before attempting to parse content
            if (isset($data['error'])) {
                // OpenAI-compatible: {"error": {"message": "...", "type": "..."}}
                $emsg = $data['error']['message'] ?? 'Unknown API error.';
                // Models disagree about which tuning parameters they accept, and the
                // model_rules table cannot know every gateway alias — so swap the
                // token param, or drop the sampling params, and retry once each.
                if ($family !== 'anthropic' && !$token_param_swapped && _is_token_param_error($emsg)) {
                    $openai_token_param  = $openai_token_param === 'max_tokens' ? 'max_completion_tokens' : 'max_tokens';
                    $token_param_swapped = true;
                    continue;
                }
                if (!$drop_temperature && _is_sampling_param_error($emsg)) {
                    $drop_temperature = true;
                    continue;
                }
                $api_error = $emsg . _ai_raw_debug($raw, $http);
                break;
            }
            if (($data['type'] ?? '') === 'error') {
                // Anthropic: {"type": "error", "error": {"type": "...", "message": "..."}}
                $api_error = ($data['error']['message'] ?? 'Unknown API error.') . _ai_raw_debug($raw, $http);
                break;
            }

            if ($family === 'anthropic') {
                // If the response was truncated by max_tokens, the tool input JSON is incomplete —
                // content will be missing. Report this immediately rather than looping.
                if (($data['stop_reason'] ?? '') === 'max_tokens') {
                    $api_error = wiki_ai_truncated_error($max_tokens, $_inline_thinking);
                    break;
                }
                // Check for tool calls by content inspection (more reliable than stop_reason alone)
                $tool_uses = array_values(array_filter($data['content'] ?? [], fn($b) => ($b['type'] ?? '') === 'tool_use'));
                if ($tool_uses) {
                    $tools_called = true;
                    // json_decode turns {} into [] in PHP; fix it back so json_encode re-emits {} not []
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
                        $_tool_result = $run_tool($tu['name'] ?? 'unknown', (array)($tu['input'] ?? []));
                        $results[] = [
                            'type'        => 'tool_result',
                            'tool_use_id' => $tu['id'],
                            'content'     => $_tool_result,
                        ];
                    }
                    $messages[] = ['role' => 'user', 'content' => $results];
                    continue;
                }
                $text_blocks = array_filter($data['content'] ?? [], fn($b) => ($b['type'] ?? '') === 'text');
                $candidate   = trim(implode("\n", array_column(array_values($text_blocks), 'text')));
                // If the model gave a planning/acknowledgment response before using any tools,
                // re-prompt it once to actually proceed (handles "I'll do that now!" non-action replies)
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
                    foreach ($parsed['output'] as $it) $messages[] = $it; // echo output items back
                    foreach ($parsed['tool_calls'] as $call) {
                        $_tool_result = $run_tool($call['name'] ?: 'unknown', (array)($call['args'] ?? []));
                        $messages[] = [
                            'type'    => 'function_call_output',
                            'call_id' => $call['call_id'],
                            'output'  => $_tool_result,
                        ];
                    }
                    continue;
                }
                if ($parsed['truncated']) {
                    $api_error = wiki_ai_truncated_error($max_tokens, $_inline_thinking);
                    break;
                }
                $reply = $parsed['text'];
                if (!empty($parsed['omitted'])) $reply = trim($reply . "\n\n" . $parsed['omitted']);
                break;

            } else {
                $choice = $data['choices'][0] ?? [];
                // The third wire family had no truncation check at all, so a run that
                // hit the ceiling reported "No response was generated." See
                // wiki_ai_truncated_error(). Before the tool-call branch, because a
                // truncated response can carry half a tool call.
                if (($choice['finish_reason'] ?? '') === 'length') {
                    $api_error = wiki_ai_truncated_error($max_tokens, $_inline_thinking);
                    break;
                }
                if (($choice['finish_reason'] ?? '') === 'tool_calls') {
                    $tool_calls = $choice['message']['tool_calls'] ?? [];
                    if (!$tool_calls) break;
                    $messages[] = $choice['message'];
                    foreach ($tool_calls as $tc) {
                        $fn_args = json_decode($tc['function']['arguments'] ?? '{}', true) ?? [];
                        $_tool_result = $run_tool($tc['function']['name'] ?? 'unknown', is_array($fn_args) ? $fn_args : []);
                        $messages[] = [
                            'role'         => 'tool',
                            'tool_call_id' => $tc['id'] ?? '',
                            'content'      => $_tool_result,
                        ];
                    }
                    continue;
                }
                [$reply, $note] = _openai_chat_content($choice['message']['content'] ?? '');
                // Fallback: some models/servers (e.g. Qwen via vLLM) emit a tool
                // call as plain text instead of the structured tool_calls field.
                // Execute it and keep looping rather than posting the raw JSON.
                $fb = _extract_text_tool_call($reply, _tool_names($tools));
                if ($fb) {
                    $_tname       = $fb['name'];
                    $_tool_result = $run_tool($_tname, (array)$fb['args']);
                    $fb_id = 'fallback_' . $iter;
                    $messages[] = ['role' => 'assistant', 'content' => null, 'tool_calls' => [[
                        'id' => $fb_id, 'type' => 'function',
                        'function' => ['name' => $_tname, 'arguments' => json_encode($fb['args'])],
                    ]]];
                    $messages[] = ['role' => 'tool', 'tool_call_id' => $fb_id, 'content' => $_tool_result];
                    $reply = null;
                    continue;
                }
                if ($note) $reply = trim($reply . "\n\n" . $note);
                if ($reply === '') {
                    // Same as the job path (see run_agent_job): a reasoning model can stop
                    // after its analysis turn with finish_reason=stop and content=null,
                    // which is not an error and not worth losing the reply over. Ask once,
                    // then hand over what it did produce.
                    $_reason_text = _ai_reasoning_only_text($choice);
                    if ($_reason_text !== '') {
                        if (!$nudged_for_final && $iter < $max_iters - 1) {
                            $nudged_for_final = true;
                            $messages[] = ['role' => 'assistant', 'content' => $_reason_text];
                            $messages[] = ['role' => 'user', 'content' =>
                                'That was your reasoning, not an answer. Give the final answer now, as plain text.'];
                            $reply = null;
                            continue;
                        }
                        $reply = $_reason_text . WIKI_AI_REASONING_ONLY_NOTE;
                    }
                }
                break;
            }
        }

        if ($reply && $mcp_calls_c) {
            $reply .= "\n\n---\n*MCP tools used: " . implode(', ', array_unique($mcp_calls_c)) . '*';
        }

        // If no reply was produced, post a visible error message so the user is not left waiting
        if (!$reply) {
            if ($api_error) {
                $reply = '⚠️ ' . $api_error;
            } elseif ($iter >= $max_iters) {
                $reply = '⚠️ Stopped after too many tool calls without producing a response.';
            } else {
                $reply = '⚠️ No response was generated.';
            }
        }

        // Re-read the file to get the latest state (including any messages posted by others
        // while the AI was thinking). If the file was moved while the AI was processing,
        // file_get_contents() returns false and we bail — the pending placeholder stays visible
        // and will time out gracefully in the UI rather than disappearing silently.
        // Under the thread's lock from the read to the write, and asking once more whether
        // the request was cancelled meanwhile: a cancel takes the same lock, so either it
        // lands first and the reply is dropped, or the reply does and the cancel finds
        // nothing pending. Before, a reply to a cancelled placeholder was posted anyway,
        // as a new message.
        $release_chat = wiki_chat_lock($chat_file);
        try {
        if ($was_cancelled()) { @unlink($cancel_marker); @unlink($status_file); return; }
        $fresh_raw = file_get_contents($chat_file);
        if ($fresh_raw === false) { @unlink($status_file); return; }
        $fresh = json_decode($fresh_raw, true);
        if (!$fresh) { @unlink($status_file); return; }
        $reply_msg_id = null;   // the message the reply became, for the hand-off below
        if ($placeholder_id !== null) {
            $replaced = false;
            foreach ($fresh['messages'] as &$_m) {
                if ((int)($_m['id'] ?? -1) === $placeholder_id) {
                    if (empty($_m['pending'])) break; // already cancelled — don't overwrite
                    $_m['text']      = $reply;
                    $_m['timestamp'] = date('c');
                    unset($_m['pending']);
                    $replaced = true;
                    $reply_msg_id = $placeholder_id;
                    break;
                }
            }
            unset($_m);
            if (!$replaced) {
                $reply_msg_id = (int)$fresh['nextMessageId'];
                $fresh['messages'][] = ['id' => $fresh['nextMessageId'], 'uid' => (int)($ai_user['uid'] ?? 0), 'name' => $ai_user['name'] ?? 'AI', 'timestamp' => date('c'), 'text' => $reply];
                $fresh['nextMessageId']++;
            }
        } else {
            $reply_msg_id = (int)$fresh['nextMessageId'];
            $fresh['messages'][] = ['id' => $fresh['nextMessageId'], 'uid' => (int)($ai_user['uid'] ?? 0), 'name' => $ai_user['name'] ?? 'AI', 'timestamp' => date('c'), 'text' => $reply];
            $fresh['nextMessageId']++;
        }
        // Debug report goes in after the reply so it reads as a footnote to it. It is
        // flagged is_debug, which keeps it out of the context window (see the filters
        // above) and gives it its own bubble style in the client.
        if ($debug_on && $debug_blocks) {
            $debug_usage = ai_attach_call_tools($debug_usage, $debug_tools ?? []);
            $fresh['messages'][] = [
                'id'        => $fresh['nextMessageId'],
                'uid'       => (int)($ai_user['uid'] ?? 0),
                'name'      => $ai_user['name'] ?? 'AI',
                'timestamp' => date('c'),
                'is_debug'  => true,
                'text'      => ai_debug_report($debug_blocks, $debug_usage, $model, $api_call_count,
                                               (int)((microtime(true) - $started_at) * 1000), $max_tokens),
            ];
            $fresh['nextMessageId']++;

            // …and the whole conversation goes to a page beside the chat. Written after
            // the reply is in hand so a failed run still leaves the transcript that
            // explains it, and last of all because it must never delay the answer.
            // Who asked, and what they asked: the last message in the context that is not
            // the AI's own. The thread is the only record of it at this point.
            $_req_name = 'Unknown';
            $_req_text = '';
            foreach (array_reverse($recent) as $_rm) {
                if ((int)($_rm['uid'] ?? -1) === $ai_uid) continue;
                $_req_name = (string)($_rm['name'] ?? 'Unknown');
                $_req_text = (string)($_rm['text'] ?? '');
                break;
            }
            $_trace_md = wiki_trace_markdown(
                $_req_name, $ai_user['name'] ?? 'AI', $model, $provider,
                basename(rtrim($space_dir, '/')), basename($chat_file),
                $_req_text,
                ai_debug_report($debug_blocks, $debug_usage, $model, $api_call_count,
                                (int)((microtime(true) - $started_at) * 1000), $max_tokens));
            $_trace_rel = wiki_trace_write_page($space_dir, $chat_file, $_trace_md, $indexer, $ai_user);
            if ($_trace_rel !== null) {
                $fresh['messages'][count($fresh['messages']) - 1]['text'] .=
                    "\n\n*Full call transcript: [" . basename($_trace_rel, '.md') . "](?pageid="
                    . (string)$indexer->getId($_trace_rel) . '&space=' . rawurlencode(basename(rtrim($space_dir, '/'))) . ")*";
            }
            wiki_trace_stop();
        }
        wiki_chat_write($chat_file, $fresh);
        @unlink($status_file);
        } finally {
            $release_chat();
        }

        // The reply mentions another AI user: hand the thread on (ai_handoff.php). Inline
        // here, in the request that already detached for this reply, unless that AI always
        // works in the background — the hop limit is what bounds the recursion.
        if ($reply_msg_id !== null) {
            $handoff = wiki_ai_handoff_prepare($chat_file, $reply_msg_id, $ai_user);
            if ($handoff !== null) {
                if (!empty($handoff['target']['ai_config']['always_background'])) {
                    wiki_ai_handoff_queue($handoff, $chat_file, $space_dir);
                } else {
                    trigger_ai_response($handoff['target'], $chat_file, $handoff['data'], $indexer, $space_dir, $handoff['placeholder_id']);
                }
            }
        }
    }

    $edit_actions  = ['save', 'create_file', 'save_message_page', 'create_folder', 'create_diagram', 'create_list', 'create_chat', 'create_search',
                      'post_chat_message', 'queue_agent_job', 'toggle_chat_debug', 'delete_chat_message', 'cancel_pending_chat_message', 'cancel_agent_job', 'update_chat_topic', 'purge_chat_messages', 'set_chat_retention', 'toggle_sticky',
                      'create_filesfolder', 'delete', 'move', 'copy_page', 'upload_attachment',
                      'delete_attachment', 'upload_to_folder', 'delete_folder_file', 'create_library_folder', 'update_tags', 'sync_fm_tags',
                      'save_diagram_svg', 'upload_page', 'create_space', 'rename_space', 'set_git_commit', 'commit_snapshot', 'git_restore',
                      'retarget_wikilinks', 'set_frontmatter', 'geocode', 'generator_render', 'generator_detach', 'generator_preview', 'generator_sources', 'generator_create', 'generator_settings'];
    $admin_actions = ['admin_setup_status', 'admin_setup_startup', 'admin_mail_settings', 'admin_mail_test', 'admin_mail_save', 'admin_mail_remove', 'admin_get_generators', 'admin_chat_retention', 'admin_frontmatter_settings', 'admin_map_settings', 'admin_mention_settings', 'admin_ai_memory_settings', 'admin_ai_usage_settings', 'admin_ai_pause', 'admin_system_info', 'admin_prompt_gallery',
                      'admin_set_space_fm_edit', 'admin_set_space_fm_autostamp', 'admin_set_space_fm_tags_sync', 'admin_set_space_memory',
                      'admin_set_space_skills', 'admin_ai_skills_settings', 'admin_skills_list', 'admin_skill_get', 'admin_skill_save',
                      'admin_skill_delete', 'admin_skill_import_stage', 'admin_skill_import_commit',
                      'admin_get_users', 'admin_save_users', 'admin_get_user_requests',
                      'admin_password_link', 'admin_password_temp', 'admin_get_provisioning', 'admin_save_provisioning',
                      'admin_approve_request', 'admin_deny_request', 'admin_link_request',
                      'admin_get_logs', 'admin_get_log_content',
                      'admin_get_error_logs', 'admin_get_error_log_content',
                      'admin_send_test_email', 'admin_get_diag_log',
                      'admin_get_ai_users', 'admin_save_ai_user', 'admin_toggle_ai_user',
                      'admin_get_llm_connections', 'admin_save_llm_connection', 'admin_delete_llm_connection', 'admin_test_llm_connection',
                      'admin_delete_ai_user', 'admin_regenerate_ai_token',
                      'admin_get_api_accounts', 'admin_save_api_account',
                      'admin_delete_api_account', 'admin_regenerate_api_token',
                      'admin_get_agent_jobs', 'admin_preview_schedule', 'admin_save_agent_job', 'admin_toggle_agent_job', 'admin_delete_agent_job', 'admin_run_agent_job', 'admin_agent_job_status', 'admin_get_agent_job_logs',
                      'admin_get_oneoff_job_log',
                      'git_deleted_files', 'git_restore_deleted',
                      'admin_reindex',
                      'admin_get_mcp_servers', 'admin_save_mcp_server', 'admin_delete_mcp_server', 'admin_test_mcp_server',
                      'admin_get_workflows', 'admin_save_workflow', 'admin_delete_workflow', 'admin_toggle_workflow',
                      'admin_get_workflow_runs', 'admin_test_workflow', 'admin_run_workflow', 'admin_workflow_failures',
                      'admin_retention_settings',
                      'admin_realtime_status', 'admin_realtime_test',
                      'admin_audit_config', 'admin_set_audit_enabled', 'admin_get_audit_entries',
                      'admin_ai_builtin_instructions', 'admin_space_settings', 'admin_space_copy_settings', 'admin_space_defaults', 'admin_set_space_readonly', 'admin_merge_space_preflight', 'admin_merge_space', 'admin_delete_space',
                      'admin_taxonomy', 'admin_taxonomy_mode', 'admin_taxonomy_node', 'admin_taxonomy_adopt', 'admin_taxonomy_import'];
    $requested_action = $_REQUEST['action'];
    $current_role     = get_current_role();

    // Audit: describe the target before anything happens to it. A delete removes the
    // index entry, so the id has to be read now or not at all; the whole router is one
    // try/switch/catch, so this one pair of calls covers every content action, from a
    // browser or a service token alike. Returns null unless auditing is on and this
    // action is in scope.
    $_audit_space = rtrim($space_dir, '/') === rtrim(PAGES_DIR, '/') ? '' : basename(rtrim($space_dir, '/'));
    if ($ai_auth_user) {
        wiki_audit_set_context([
            'user'    => $ai_auth_user['name'] ?? null,
            'user_id' => $ai_auth_user['uid'] ?? null,
            'via'     => !empty($ai_auth_user['is_ai']) ? 'ai_token' : 'api_token',
        ]);
    }
    $_audit = wiki_audit_begin($requested_action, $indexer);
    // The users realtime event is decided here rather than at each users.json writer —
    // there are a dozen of them and the next one would forget. Only POSTs can write, so
    // only they pay for the comparison; see the publish after the switch.
    $_users_rev_before = (($_SERVER['REQUEST_METHOD'] ?? '') === 'POST') ? wiki_users_rev() : null;

    if (in_array($requested_action, $edit_actions) && $current_role === 'reader') {
        wiki_audit_finish($_audit, 'failure', 'readers cannot modify content', null, $_audit_space);
        echo json_encode(['success' => false, 'message' => 'Readers cannot modify content.']);
        exit;
    }
    if (in_array($requested_action, $admin_actions) && $current_role !== 'admin') {
        echo json_encode(['success' => false, 'message' => 'Admin access required.']);
        exit;
    }

    // Read-only Spaces: refuse every content-mutating action, whoever the actor is —
    // administrators included, since the mode exists to freeze a space rather than to
    // hint at it. One rule here covers browser sessions, AI Users, API Accounts and
    // chat posting alike, because every content write is an action in $edit_actions;
    // mcp.php and run_ai_agent_jobs.php reach content by their own routes and carry
    // the same check. Space *management* is exempt: create/rename are settings rather
    // than content, and an admin must be able to rename a frozen space.
    // Read-only is stricter than the reader role, so it needs one action the reader
    // role deliberately allows: a chat reaction rewrites the .chat file. Everything
    // else that writes outside $edit_actions is bookkeeping, not content — the
    // pending-message sweep in chat_messages (which would otherwise leave a
    // placeholder spinning forever) and the addPage() calls in list/get_start_page
    // that give an existing file an id.
    // A `space` that no longer exists falls back to PAGES_DIR above, which for a read
    // only shows the wrong tree but for a write puts content at the root — and a folder
    // created there becomes a new Space. A browser left open on a space that another
    // admin deleted (or renamed, or merged away) sends exactly that, so writes are
    // refused instead.
    if ($_sp !== '' && rtrim($space_dir, '/') === rtrim(PAGES_DIR, '/')
        && in_array($requested_action, array_merge($edit_actions, ['toggle_reaction']), true)
        && !in_array($requested_action, ['create_space', 'rename_space'], true)) {
        echo json_encode([
            'success'       => false,
            'space_missing' => basename($_sp),
            'message'       => 'The space "' . basename($_sp) . '" no longer exists. Reload to continue.',
        ]);
        exit;
    }

    $readonly_actions = array_merge($edit_actions, ['toggle_reaction']);
    // Exempt: Space settings, and the two generator actions that only read (a preview, the
    // lists to choose from) — they sit in $edit_actions to keep readers out, not because
    // they write.
    if (in_array($requested_action, $readonly_actions, true)
        && !in_array($requested_action, ['create_space', 'rename_space', 'generator_preview', 'generator_sources'], true)) {
        $_ro_names = [];
        if (rtrim($space_dir, '/') !== rtrim(PAGES_DIR, '/')) {
            $_ro_names[] = basename(rtrim($space_dir, '/'));
        }
        // move/copy into a frozen space is a write to that space, not to this one.
        $_ro_target = trim($_REQUEST['target_space'] ?? '');
        if ($_ro_target !== '') $_ro_names[] = basename($_ro_target);
        foreach ($_ro_names as $_ro_name) {
            if (!wiki_space_is_readonly($_ro_name)) continue;
            wiki_audit_finish($_audit, 'failure', 'space is read-only', null, $_audit_space);
            echo json_encode([
                'success'        => false,
                'readonly_space' => $_ro_name,
                'message'        => 'The space "' . $_ro_name . '" is read-only.',
            ]);
            exit;
        }
    }

    // A generated page's body belongs to its template (page_generators.php). Refused here,
    // before dispatch, for every action that rewrites, removes or moves one page by name —
    // the same shape as the read-only guard above. The generator's own writes never come
    // through api.php actions, so nothing here has to tell them apart.
    $_gen_lock = ['save' => 'file', 'save_message_page' => 'path', 'git_restore' => 'file',
                  'delete' => 'path', 'move' => 'old_path'][$requested_action] ?? null;
    if ($_gen_lock !== null) {
        $_gen_rel = ltrim(str_replace('..', '', (string)($_REQUEST[$_gen_lock] ?? '')), '/');
        if ($requested_action === 'save_message_page' && !preg_match('/\.md$/i', $_gen_rel)) $_gen_rel .= '.md';
        $_gen_hit = $_gen_rel !== '' ? wiki_gen_write_refused(rtrim($space_dir, '/') . '/' . $_gen_rel) : null;
        if ($_gen_hit !== null) {
            wiki_audit_finish($_audit, 'failure', 'page is generated', null, $_audit_space);
            echo json_encode([
                'success'   => false,
                'generated' => $_gen_hit,
                'message'   => wiki_gen_locked_message($_gen_hit),
            ]);
            exit;
        }
    }

    // A files library holds uploaded files, not wiki content: nothing is created, saved,
    // moved or copied in or below one. The sidebar never offers it (New … is off on a
    // library), and this is the rule itself, for every client of these actions. AI users
    // write through execute_ai_tool(), which carries the same check.
    $_lib_targets = [
        'create_file' => 'path', 'create_folder' => 'path', 'create_diagram' => 'path', 'create_list' => 'path',
        'create_chat' => 'path', 'create_search' => 'path', 'create_filesfolder' => 'path',
        'save_message_page' => 'path', 'save' => 'file', 'move' => 'new_path', 'copy_page' => 'new_path',
        'upload_page' => 'folder',
    ];
    if (isset($_lib_targets[$requested_action])) {
        $_lib_rel  = ltrim(str_replace('..', '', (string)($_REQUEST[$_lib_targets[$requested_action]] ?? '')), '/');
        $_lib_ts   = basename(trim((string)($_REQUEST['target_space'] ?? '')));
        $_lib_base = in_array($requested_action, ['move', 'copy_page'], true) && $_lib_ts !== ''
            ? rtrim(PAGES_DIR, '/') . '/' . $_lib_ts : rtrim($space_dir, '/');
        // upload_page names the folder itself; the others name the item being written.
        if ($_lib_rel !== '' && wiki_inside_files_library($_lib_base . '/' . $_lib_rel, $requested_action === 'upload_page')) {
            wiki_audit_finish($_audit, 'failure', 'inside a files library', null, $_audit_space);
            echo json_encode(['success' => false, 'message' => 'A files library holds files only — wiki content cannot be created in it.']);
            exit;
        }
    }

    // Skills are authored by administrators only, and never by an AI whatever its role.
    // Read by sanitize_path() and resolve_target(), which every action's file access goes
    // through — so the rule is on the path a write lands on, not on a list of actions
    // that the next new action would be missing from.
    $GLOBALS['_wiki_skill_guard'] = in_array($requested_action, $readonly_actions, true)
        && ($current_role !== 'admin' || ($ai_auth_user && !empty($ai_auth_user['is_ai'])));

    try {
        switch ($_REQUEST['action']) {
            case 'ping':
                // Lightweight heartbeat — keeps the session alive, returns nothing else.
                echo json_encode(['success' => true]);
                break;

            case 'exists':
                $exists_path = sanitize_path($_GET['file'] ?? '');
                echo json_encode(['success' => true, 'exists' => $exists_path !== '' && file_exists($exists_path) && is_file($exists_path)]);
                break;

            case 'file_mtime':
                // Size is reported alongside mtime because filemtime has 1-second
                // resolution: a write landing in the same second as the reader's
                // baseline is invisible to mtime alone. Callers that only read
                // "mtime" are unaffected.
                $mtime_path = sanitize_path($_GET['file'] ?? '');
                $mtime_ok   = $mtime_path !== '' && file_exists($mtime_path);
                echo json_encode([
                    'success' => true,
                    'mtime'   => $mtime_ok ? (int)filemtime($mtime_path) : 0,
                    'size'    => $mtime_ok ? (int)filesize($mtime_path)  : 0,
                ]);
                break;

            case 'api_schema':
                $scheme   = (!empty($_SERVER['HTTPS']) && $_SERVER['HTTPS'] !== 'off') ? 'https' : 'http';
                $base_url = $scheme . '://' . $_SERVER['HTTP_HOST'] . strtok($_SERVER['REQUEST_URI'], '?');
                echo json_encode([
                    'success' => true,
                    'version' => '1.0',
                    'base_url' => $base_url,
                    'auth' => [
                        'header' => 'Authorization: Bearer <token>',
                        'tokens' => [
                            'system_user' => 'wk_sys_<48hex> — headless integration account',
                            'ai_user'     => 'wk_ai_<48hex>  — AI bot account',
                        ],
                        'note' => 'Tokens are generated in the admin panel. Role (admin/editor/reader) controls write access.',
                    ],
                    'space' => [
                        'param' => 'space',
                        'note'  => 'Add ?space=SpaceName (or POST field space=) to target a specific space. Omit for the default space.',
                    ],
                    'conventions' => [
                        'response_envelope' => '{"success":true, ...} or {"success":false,"message":"reason"}',
                        'paths'             => 'Always relative to the space root, e.g. "Folder/Page.md"',
                        'extensions'        => '.md = Markdown page, .chat = chat thread, .list = structured list, .drawio = diagram',
                    ],
                    'actions' => [
                        [
                            'action'      => 'ping',
                            'method'      => 'GET',
                            'description' => 'Health check / session keepalive.',
                            'params'      => [],
                            'response'    => ['success' => true],
                        ],
                        [
                            'action'      => 'list',
                            'method'      => 'GET',
                            'description' => 'List all files and folders in the space as a recursive tree.',
                            'params'      => [],
                            'response'    => ['success' => true, 'data' => [['name' => 'string', 'path' => 'string', 'type' => 'file|folder', 'id' => 'int|null', 'children' => '...']]],
                        ],
                        [
                            'action'      => 'get',
                            'method'      => 'GET',
                            'description' => 'Read the raw content of any file.',
                            'params'      => [['name' => 'file', 'in' => 'query', 'required' => true, 'description' => 'Relative path, e.g. Notes/Meeting.md']],
                            'response'    => ['success' => true, 'data' => 'string (file content)'],
                        ],
                        [
                            'action'      => 'save',
                            'method'      => 'POST',
                            'description' => 'Overwrite an existing file with new content.',
                            'params'      => [
                                ['name' => 'file',  'in' => 'query', 'required' => true,  'description' => 'Relative path of the file to update'],
                                ['name' => '(body)', 'in' => 'body',  'required' => true,  'description' => 'Raw file content as the POST body (not form-encoded)'],
                            ],
                            'response' => ['success' => true, 'message' => 'File saved successfully.'],
                        ],
                        [
                            'action'      => 'create_file',
                            'method'      => 'POST',
                            'description' => 'Create a new Markdown page, optionally from a template.',
                            'params'      => [
                                ['name' => 'path',     'in' => 'post', 'required' => true,  'description' => 'Relative path including filename, e.g. Reports/Weekly.md'],
                                ['name' => 'template', 'in' => 'post', 'required' => false, 'description' => 'Template name (without .md) from the space templates/ folder'],
                            ],
                            'response' => ['success' => true, 'message' => 'File created.'],
                        ],
                        [
                            'action'      => 'create_folder',
                            'method'      => 'POST',
                            'description' => 'Create a new folder.',
                            'params'      => [
                                ['name' => 'path', 'in' => 'post', 'required' => true, 'description' => 'Relative folder path to create'],
                            ],
                            'response' => ['success' => true, 'message' => 'Folder created.'],
                        ],
                        [
                            'action'      => 'search',
                            'method'      => 'GET',
                            'description' => 'Full-text search across all Markdown pages in the space.',
                            'params'      => [['name' => 'query', 'in' => 'query', 'required' => true, 'description' => 'Search string']],
                            'response'    => ['success' => true, 'data' => [['path' => 'string', 'title' => 'string', 'preview' => 'string', 'score' => 'int']]],
                        ],
                        [
                            'action'      => 'get_pages_by_tag',
                            'method'      => 'GET',
                            'description' => 'Find all pages with a specific tag.',
                            'params'      => [['name' => 'tag', 'in' => 'query', 'required' => true, 'description' => 'Exact tag name']],
                            'response'    => ['success' => true, 'data' => [['id' => 'int', 'path' => 'string']]],
                        ],
                        [
                            'action'      => 'update_tags',
                            'method'      => 'POST',
                            'description' => 'Replace the tag list on a page.',
                            'params'      => [
                                ['name' => 'file', 'in' => 'post', 'required' => true, 'description' => 'Relative path of the page'],
                                ['name' => 'tags', 'in' => 'post', 'required' => true, 'description' => 'Comma-separated tag string, e.g. "report,weekly,q1"'],
                            ],
                            'response' => ['success' => true],
                        ],
                        [
                            'action'      => 'get_path_from_id',
                            'method'      => 'GET',
                            'description' => 'Resolve a stable numeric page ID to its current file path.',
                            'params'      => [['name' => 'id', 'in' => 'query', 'required' => true, 'description' => 'Numeric page ID']],
                            'response'    => ['success' => true, 'path' => 'string'],
                        ],
                        [
                            'action'      => 'chat_messages',
                            'method'      => 'GET',
                            'description' => 'Read messages from a chat file. Supports pagination.',
                            'params'      => [
                                ['name' => 'file',      'in' => 'query', 'required' => true,  'description' => 'Relative path to the .chat file'],
                                ['name' => 'before_id', 'in' => 'query', 'required' => false, 'description' => 'Return messages older than this ID (for pagination)'],
                                ['name' => 'since_id',  'in' => 'query', 'required' => false, 'description' => 'Return only messages newer than this ID (for polling)'],
                                ['name' => 'limit',     'in' => 'query', 'required' => false, 'description' => 'Max messages to return (default 50, max 200)'],
                            ],
                            'response' => ['success' => true, 'messages' => [['id' => 'int', 'name' => 'string', 'text' => 'string', 'timestamp' => 'ISO8601']], 'total' => 'int', 'has_more' => 'bool'],
                        ],
                        [
                            'action'      => 'post_chat_message',
                            'method'      => 'POST',
                            'description' => 'Post a message to a chat thread. Mention an AI user with @Name to trigger a response.',
                            'params'      => [
                                ['name' => 'file', 'in' => 'post', 'required' => true, 'description' => 'Relative path to the .chat file'],
                                ['name' => 'text', 'in' => 'post', 'required' => true, 'description' => 'Message text (Markdown supported; #AiName triggers an AI user, @Name mentions a person)'],
                            ],
                            'response' => ['success' => true, 'data' => '(full updated chat data)'],
                        ],
                        [
                            'action'      => 'create_chat',
                            'method'      => 'POST',
                            'description' => 'Create a new chat thread.',
                            'params'      => [
                                ['name' => 'path',       'in' => 'post', 'required' => true,  'description' => 'Relative path including filename, e.g. Teams/General.chat'],
                                ['name' => 'topic',      'in' => 'post', 'required' => false, 'description' => 'Optional topic banner text'],
                                ['name' => 'git_commit', 'in' => 'post', 'required' => false, 'description' => '"1" to enable automatic git snapshots'],
                            ],
                            'response' => ['success' => true, 'message' => 'Chat created.'],
                        ],
                        [
                            'action'      => 'list_md_templates',
                            'method'      => 'GET',
                            'description' => 'List available Markdown page templates in the space.',
                            'params'      => [],
                            'response'    => ['success' => true, 'templates' => ['array of template names (without .md)']],
                        ],
                    ],
                ], JSON_PRETTY_PRINT);
                break;

            case 'api_agent_instructions':
                $scheme   = (!empty($_SERVER['HTTPS']) && $_SERVER['HTTPS'] !== 'off') ? 'https' : 'http';
                $base_url = $scheme . '://' . $_SERVER['HTTP_HOST'] . strtok($_SERVER['REQUEST_URI'], '?');
                $token    = trim($_GET['token'] ?? 'YOUR_TOKEN_HERE');
                $instructions =
"You are an AI agent with access to the Astucia Wiki API. Use it to read and write wiki content.\n" .
"\n" .
"## Connection\n" .
"\n" .
"API endpoint : {$base_url}\n" .
"Auth header  : Authorization: Bearer {$token}\n" .
"\n" .
"To target a specific space add the parameter:\n" .
"  GET  : ?space=SpaceName\n" .
"  POST : space=SpaceName  (in the form-encoded body)\n" .
"\n" .
"## Response format\n" .
"\n" .
"All responses are JSON: {\"success\":true,...} or {\"success\":false,\"message\":\"reason\"}\n" .
"File paths are always relative to the space root, e.g. \"Folder/Page.md\"\n" .
"File types: .md (Markdown page), .chat (chat thread), .list (structured list)\n" .
"\n" .
"## Page content\n" .
"\n" .
".md pages are Markdown with these wiki extensions:\n" .
"  ```mermaid fenced block  renders as a diagram (flowchart, sequence, state, ER, gantt).\n" .
"                           Write one instead of ASCII art or an image link.\n" .
"                           Inside it ; and # are syntax: write a comma or #59; / #35; in a\n" .
"                           message or label, and quote labels with brackets: A[\"Save (draft)\"].\n" .
"  > [!note] Title          a blockquote starting with [!type] renders as a callout box. Types:\n" .
"                           note, info, abstract, todo, tip, success, question, warning, failure,\n" .
"                           danger, bug, important, example, quote. Suffix the type with - to\n" .
"                           start it collapsed, + to make it foldable but open.\n" .
"  [[Page]] / ![[Page]]     link to, or embed, a page in this space by name. These render,\n" .
"                           but write new links as [Title](?pageid=ID&space=SPACE): that form\n" .
"                           also reaches other spaces and survives the target being renamed.\n" .
"  {include:ID}             embeds the page with that numeric id at this position.\n" .
"  {toc}                    inserts a table of contents built from the page's headings.\n" .
"  {filename} {lastUpdated} substituted when the page renders.\n" .
"Preserve these constructs verbatim when rewriting a page that already uses them.\n" .
"Internal links use [Page Title](?pageid=ID&space=SPACE), never a file path.\n" .
"\n" .
"## Actions\n" .
"\n" .
"### List all files\n" .
"GET {$base_url}?action=list\n" .
"Returns a recursive tree of all files and folders in the space.\n" .
"\n" .
"### Read a file\n" .
"GET {$base_url}?action=get&file=Folder/Page.md\n" .
"Returns: {\"success\":true,\"data\":\"<raw file content>\"}\n" .
"\n" .
"### Save (overwrite) an existing file\n" .
"POST {$base_url}?action=save&file=Folder/Page.md\n" .
"Body: raw file content sent as plain text (not form-encoded)\n" .
"Returns: {\"success\":true,\"message\":\"File saved successfully.\"}\n" .
"\n" .
"### Create a new page\n" .
"POST {$base_url}?action=create_file\n" .
"Body (form-encoded): path=Folder/NewPage.md&template=meeting-notes\n" .
"(template is optional — omit for a blank page; call ?action=list_md_templates for available templates)\n" .
"Returns: {\"success\":true,\"message\":\"File created.\"}\n" .
"\n" .
"### Create a folder\n" .
"POST {$base_url}?action=create_folder\n" .
"Body (form-encoded): path=Folder/SubFolder\n" .
"Returns: {\"success\":true,\"message\":\"Folder created.\"}\n" .
"\n" .
"### Search pages\n" .
"GET {$base_url}?action=search&query=keyword\n" .
"Returns: {\"success\":true,\"data\":[{\"path\":\"...\",\"title\":\"...\",\"preview\":\"...\"},...] }\n" .
"\n" .
"### Get pages by tag\n" .
"GET {$base_url}?action=get_pages_by_tag&tag=tagname\n" .
"Returns: {\"success\":true,\"data\":[{\"id\":1,\"path\":\"Folder/Page.md\"},...] }\n" .
"\n" .
"### Update page tags\n" .
"POST {$base_url}?action=update_tags\n" .
"Body (form-encoded): file=Folder/Page.md&tags=tag1,tag2,tag3\n" .
"Returns: {\"success\":true}\n" .
"\n" .
"### Read a chat thread\n" .
"GET {$base_url}?action=chat_messages&file=Folder/Thread.chat\n" .
"Optional: &before_id=N (older pages), &since_id=N (new only), &limit=50\n" .
"Returns: {\"success\":true,\"messages\":[{\"id\":1,\"name\":\"Alice\",\"text\":\"...\",\"timestamp\":\"ISO8601\"},...],\"total\":N,\"has_more\":false}\n" .
"\n" .
"### Post a message to a chat thread\n" .
"POST {$base_url}?action=post_chat_message\n" .
"Body (form-encoded): file=Folder/Thread.chat&text=Your message here\n" .
"Returns: {\"success\":true,\"data\":{...full updated chat...}}\n" .
"Tip: mention an AI user with #Name in the text to trigger their response (@Name also works).\n" .
"\n" .
"### List available page templates\n" .
"GET {$base_url}?action=list_md_templates\n" .
"Returns: {\"success\":true,\"templates\":[\"default\",\"meeting-notes\",...]}\n" .
"\n" .
"### Full API schema reference\n" .
"GET {$base_url}?action=api_schema\n" .
"Returns a complete machine-readable description of all available actions.\n" .
"\n" .
"## Guidelines\n" .
"\n" .
"- Always check {\"success\":true} before using response data.\n" .
"- Read a file before overwriting it to avoid data loss.\n" .
"- Search before creating pages to avoid duplicates.\n" .
"- File paths are case-sensitive.\n" .
"- When writing Markdown, preserve the existing heading structure of the page.\n" .
"- If an action fails, read the \"message\" field in the response for the reason.";
                echo json_encode(['success' => true, 'instructions' => $instructions]);
                break;

            case 'get_start_page':
                // A missing Main.md is respected, not repaired: deleting the start page
                // used to resurrect it on the next load, which made the delete look
                // broken. The client shows an empty view when "exists" is false.
                $start_rel  = 'Main.md';
                $start_file = sanitize_path($start_rel);
                if (!file_exists($start_file)) {
                    // Drop a stale index entry (no-op if absent) so the page doesn't
                    // linger in the ID map when the file was removed outside the app.
                    $indexer->removePage($start_rel);
                    echo json_encode(['success' => true, 'exists' => false, 'path' => null, 'id' => null]);
                    break;
                }
                $start_id = $indexer->getId($start_rel);
                if (!$start_id) $start_id = $indexer->addPage($start_rel, null, null, true);   // adopt: no workflow
                echo json_encode(['success' => true, 'exists' => true, 'path' => $start_rel, 'id' => $start_id]);
                break;

            case 'list':
                function get_dir_contents($dir, $indexer, $base_dir) {
                    $items = [];
                    $files = scandir($dir);
                    foreach ($files as $file) {
                        if ($file === '.' || $file === '..' || substr($file, -8) === '.uploads') continue;
                        if ($file[0] === '.') continue; // skip hidden files/dirs (.git, .gitignore, etc.)
                        // System sidecars at the space root (PageIndexer index + graph cache) are not content.
                        if ($dir === $base_dir && ($file === 'index.json' || $file === 'graph.json')) continue;
                        if ($dir === rtrim(PAGES_DIR, '/') && $file === WIKI_TAX_FILE) continue;

                        $path = $dir . '/' . $file;
                        $is_dir = is_dir($path);
                        $extension = pathinfo($path, PATHINFO_EXTENSION);

                        if (!$is_dir && !in_array($extension, ['md', 'drawio', 'list', 'chat', 'search', 'json'])) {
                            continue;
                        }

                        $relativePath = str_replace($base_dir . '/', '', $path);

                        if ($is_dir && file_exists($path . '/.filesfolder')) {
                            $items[] = ['name' => $file, 'path' => $relativePath, 'type' => 'filesfolder', 'id' => null, 'tags' => []];
                            continue;
                        }

                        $id = $is_dir ? null : $indexer->getId($relativePath);
                        if (!$is_dir && $id === null) {
                            $id = $indexer->addPage($relativePath, null, null, true);   // adopt: no workflow
                        }

                        $item = [
                            'name' => $file,
                            'path' => $relativePath,
                            'type' => $is_dir ? 'folder' : 'file',
                            'id'   => $id,
                            'tags' => $is_dir ? [] : $indexer->getTags($id),
                            // Read off the index entry that is already in memory rather than
                            // stat()ing every file — the folder view's "Modified" column is the
                            // only consumer, and a whole-tree scandir is expensive enough already.
                            'updated' => $is_dir ? null : ($indexer->getPageData($id)['updated'] ?? null)
                        ];
                        // A page generator's template, so the tree can draw it as one.
                        if (!$is_dir && isset($GLOBALS['_wiki_tree_gen_ids'][(int)$id])) $item['generator'] = true;

                        if ($is_dir) {
                            $item['children'] = get_dir_contents($path, $indexer, $base_dir);
                        }
                        $items[] = $item;
                    }
                    usort($items, function($a, $b) {
                        $aFolder = in_array($a['type'], ['folder', 'filesfolder']);
                        $bFolder = in_array($b['type'], ['folder', 'filesfolder']);
                        if ($aFolder && !$bFolder) return -1;
                        if (!$aFolder && $bFolder) return 1;
                        return strcmp($a['name'], $b['name']);
                    });
                    return $items;
                }
                // Templates are known from the generators' state, not by reading every page's
                // front matter: a template no save has registered yet keeps the page icon until
                // the hourly scan finds it.
                $GLOBALS['_wiki_tree_gen_ids'] = rtrim($space_dir, '/') !== rtrim(PAGES_DIR, '/')
                    ? wiki_gen_template_ids(basename(rtrim($space_dir, '/'))) : [];
                echo json_encode(['success' => true, 'data' => get_dir_contents($space_dir, $indexer, $space_dir)]);
                break;

            case 'get':
                $file_path = sanitize_path($_GET['file']);
                $rel_get   = ltrim(str_replace('..', '', $_GET['file']), '/');
                $ext_get   = pathinfo($rel_get, PATHINFO_EXTENSION);
                if (file_exists($file_path) && is_file($file_path)) {
                    $content      = file_get_contents($file_path);
                    $last_updated = filemtime($file_path);
                    // Front matter is metadata, not content: the renderer, both editors,
                    // {include:ID} and the wikilink embeds all read through this one
                    // action, so stripping here keeps it out of every one of them.
                    //
                    // `size` must stay the size **on disk**, because that is what the
                    // open-page watcher compares against (see file_mtime). Reporting the
                    // stripped length would make the watcher see a mismatch on its very
                    // first poll and reload the page forever.
                    $fm_disk_size   = strlen($content);
                    $fm_raw_get     = $content;    // before stripping, for structure detection
                    $fm_meta        = [];
                    $fm_managed_get = [];
                    $fm_locked_get = [];
                    if ($ext_get === 'md') {
                        $fm_split = wiki_fm_split($content);
                        $content  = $fm_split['body'];
                        $fm_meta  = wiki_fm_ordered($fm_split['meta']);
                        // Which fields the manual editor must not offer at all. A list is
                        // not among them: it is editable as a comma-separated box.
                        $fm_locked_get = wiki_fm_nested_keys($fm_raw_get ?? '');
                        // …and which ones it must show but not let anyone edit, because
                        // the wiki rewrites them on the next save. Letting somebody type
                        // into a field that is about to be overwritten is a trap.
                        // Stamping's four fields, and `tags` where the Space syncs them.
                        $fm_managed_get = wiki_fm_managed_keys($space_dir);
                    }
                    // A .json page is committed on save like a .md (the save reads this
                    // same flag), so it reports the flag too — it used to say "off" while
                    // every save was being committed.
                    if (in_array($ext_get, ['md', 'drawio', 'json'], true)) {
                        $git_commit = $indexer->getGitCommit($rel_get, true);
                    } elseif (in_array($ext_get, ['chat', 'list'], true)) {
                        $decoded    = json_decode($content, true);
                        $git_commit = isset($decoded['git_commit']) ? (bool)$decoded['git_commit'] : false;
                    } else {
                        $git_commit = false;
                    }
                    // "size" lets a client baseline exactly the bytes it rendered, which
                    // mtime alone cannot do at 1-second resolution (see file_mtime).
                    // `rev` is what an editor sends back as `base` on save, so a write over
                    // a change it never saw is refused instead of silently winning.
                    echo json_encode(['success' => true, 'data' => $content, 'lastUpdated' => $last_updated,
                                      'size' => $fm_disk_size, 'git_commit' => $git_commit,
                                      'rev' => wiki_content_rev($ext_get, $fm_raw_get),
                                      'frontmatter' => $fm_meta ?: null,
                                      'frontmatter_nested' => $fm_locked_get ?: null,
                                      'frontmatter_managed' => $fm_managed_get ?: null,
                                      // A generated page cannot be edited (page_generators.php):
                                      // the client refuses edit mode and says where it comes from.
                                      'generated'   => $ext_get === 'md' ? wiki_gen_get_info($fm_meta ?? [], $indexer) : null,
                                      // …and a template says what it generates and how its last render went.
                                      'generator'   => $ext_get === 'md' && rtrim($space_dir, '/') !== rtrim(PAGES_DIR, '/')
                                          ? wiki_gen_template_info(basename(rtrim($space_dir, '/')), (int)$indexer->getId($rel_get), $fm_meta ?? [],
                                                                   actor_spaces_filter(get_current_role(), $ai_auth_user))
                                          : null]);
                } else {
                    echo json_encode(['success' => true, 'data' => '', 'lastUpdated' => time(), 'size' => 0, 'git_commit' => true]);
                }
                break;

            case 'chat_messages':
                $cm_path = sanitize_path($_GET['file']);
                if (!file_exists($cm_path) || !is_file($cm_path)) throw new Exception('Chat file not found.');
                $cm_data  = json_decode(file_get_contents($cm_path), true);
                if ($cm_data === null) throw new Exception('Invalid chat file.');
                // Resolve stale pending messages (AI worker died before responding)
                $cm_stale_timeout = 300; // 5 minutes
                $cm_changed = false;
                foreach ($cm_data['messages'] as &$_cm_msg) {
                    if (empty($_cm_msg['pending'])) continue;
                    // A job-backed placeholder is *meant* to sit pending until the cron
                    // runner picks the job up, which is minutes to hours away — so the
                    // 5-minute sweep above must not touch it. The one case it does own is
                    // the one the runner cannot report on: a job nothing will ever start,
                    // because the runner is not running. Left alone that placeholder spins
                    // forever, with no error anywhere, since logging happens in the runner.
                    if (!empty($_cm_msg['job_id'])) {
                        $cm_abandoned = agent_job_abandon_if_stalled((string)$_cm_msg['job_id']);
                        if ($cm_abandoned !== null) {
                            $_cm_msg['text']      = '⚠️ ' . $cm_abandoned;
                            $_cm_msg['timestamp'] = date('c');
                            unset($_cm_msg['pending']);
                            $cm_changed = true;
                        }
                        continue;
                    }
                    $cm_age = time() - strtotime($_cm_msg['timestamp'] ?? '');
                    if ($cm_age > $cm_stale_timeout) {
                        $_cm_msg['text']    = '⚠️ No response was received. The request may have timed out on the server.';
                        $_cm_msg['timestamp'] = date('c');
                        unset($_cm_msg['pending']);
                        $cm_changed = true;
                    }
                }
                unset($_cm_msg);
                if ($cm_changed) file_put_contents($cm_path, json_encode($cm_data, JSON_PRETTY_PRINT));
                $cm_all   = array_values($cm_data['messages'] ?? []);
                // What a background job is currently doing, so the placeholder is right on
                // the first paint instead of showing "Queued…" until the next status poll.
                // Attached to $cm_all and not inside the sweep above: that loop holds
                // $cm_data by reference and writes it back to disk, and a transient status
                // must never be persisted into the .chat file.
                foreach ($cm_all as &$_cm_s) {
                    if (empty($_cm_s['pending']) || empty($_cm_s['job_id'])) continue;
                    $_cm_sf = $cm_path . '.ai-status.' . (int)($_cm_s['id'] ?? 0);
                    if (!is_file($_cm_sf)) continue;
                    $_cm_sd = json_decode((string)@file_get_contents($_cm_sf), true);
                    if (is_array($_cm_sd)) $_cm_s['ai_status'] = $_cm_sd;
                }
                unset($_cm_s);
                $cm_total = count($cm_all);
                $cm_limit = min(max((int)($_GET['limit'] ?? 50), 1), 200);
                $cm_mtime = filemtime($cm_path);

                if (isset($_GET['since_id'])) {
                    $cm_since = (int)$_GET['since_id'];
                    $cm_new   = array_values(array_filter($cm_all, fn($m) => ($m['id'] ?? 0) > $cm_since));
                    echo json_encode(['success' => true, 'messages' => $cm_new, 'total' => $cm_total, 'mtime' => $cm_mtime,
                                      'users_rev' => wiki_users_rev()]);
                    break;
                }
                if (isset($_GET['before_id'])) {
                    $cm_before = (int)$_GET['before_id'];
                    $cm_older  = array_values(array_filter($cm_all, fn($m) => ($m['id'] ?? 0) < $cm_before));
                    $cm_slice  = array_slice($cm_older, -$cm_limit);
                    echo json_encode(['success' => true, 'messages' => $cm_slice, 'total' => $cm_total,
                                      'has_more' => count($cm_older) > $cm_limit]);
                    break;
                }
                // Initial load: last $cm_limit messages
                $cm_slice = array_slice($cm_all, -$cm_limit);
                echo json_encode([
                    'success'       => true,
                    'messages'      => $cm_slice,
                    'total'         => $cm_total,
                    'has_more'      => $cm_total > $cm_limit,
                    'topic'         => $cm_data['topic'] ?? '',
                    'git_commit'    => isset($cm_data['git_commit']) ? (bool)$cm_data['git_commit'] : false,
                    'nextMessageId' => $cm_data['nextMessageId'] ?? 1,
                    'mtime'         => $cm_mtime,
                    'users_rev'     => wiki_users_rev(),
                    // null means the thread has never chosen and follows the wiki default.
                    // '' means the thread chose *off*, which outranks the default — the
                    // dialog cannot offer that distinction unless it can see it.
                    'retention'         => array_key_exists('retention', $cm_data) ? (string)$cm_data['retention'] : null,
                    'retention_default' => wiki_chat_policy_default(),
                ]);
                break;

            case 'get_ai_status':
                $gs_path = sanitize_path($_GET['file']);
                $gs_status_file = $gs_path . '.ai-status.' . (int)($_GET['id'] ?? 0);
                if (!file_exists($gs_status_file)) {
                    echo json_encode(['success' => true, 'data' => null]);
                } else {
                    $gs_data = json_decode(file_get_contents($gs_status_file), true);
                    echo json_encode(['success' => true, 'data' => $gs_data ?: null]);
                }
                break;

            case 'create_diagram':
                $file_path_raw = $_POST['path'];
                $file_path_sanitized = sanitize_path($file_path_raw);
                // No template parameter means the Space's default.drawio, as it always has.
                // An explicit empty one is the dialog's "Blank diagram", which used to fall
                // through to default.drawio too — so on a Space with a customised default,
                // "blank" was nothing of the sort. And a Space with no default.drawio at all
                // gets an empty diagram rather than an error nobody saw.
                $tpl_name_dg   = isset($_POST['template']) ? basename((string)$_POST['template']) : 'default';
                $template_path = $tpl_name_dg === '' ? null : $space_dir . '/templates/' . $tpl_name_dg . '.drawio';
                if ($template_path !== null && !file_exists($template_path)) {
                    $template_path = $space_dir . '/templates/default.drawio';
                }
                $diagram_xml = ($template_path !== null && file_exists($template_path))
                    ? file_get_contents($template_path) : WIKI_BLANK_DRAWIO;

                if (!file_exists($file_path_sanitized)) {
                    if ($diagram_xml !== false && file_put_contents($file_path_sanitized, $diagram_xml) !== false) {
                        $actor = get_current_actor();
                        $indexer->addPage($file_path_raw, $actor['uid'], $actor['name']);
                        echo json_encode(['success' => true, 'message' => 'Diagram created.']);
                        if ($search_idx) { try { $search_idx->upsertPage(_sidx_space(), ltrim(str_replace('..','', $file_path_raw),'/'), ''); } catch(\Throwable $_e){} }
                        if (function_exists('fastcgi_finish_request')) fastcgi_finish_request();
                        $git_name  = $actor['name'] ?? 'Wiki';
                        $git_email = (AUTHENTICATION_ENABLED && !empty($_SESSION['user']['email'])) ? $_SESSION['user']['email'] : 'wiki@localhost';
                        git_auto_commit($file_path_sanitized, $git_name, $git_email, 'Create ' . basename($file_path_raw));
                    } else {
                        throw new Exception('Could not create diagram file from template.');
                    }
                } else {
                    throw new Exception('A file with that name already exists.');
                }
                break;

            case 'create_list':
                $file_path_raw = $_POST['path'];
                $file_path_sanitized = sanitize_path($file_path_raw);
                $default_list_structure = [
                    "git_commit" => false,
                    "columns" => [
                        ["id" => "col_1", "name" => "ItemId", "type" => "autoincrement", "showInListView" => true],
                        ["id" => "col_2", "name" => "Title", "type" => "text_single", "showInListView" => true]
                    ],
                    "items" => [],
                    "nextItemId" => 1
                ];

                if (!file_exists($file_path_sanitized)) {
                    if (file_put_contents($file_path_sanitized, json_encode($default_list_structure, JSON_PRETTY_PRINT)) !== false) {
                        $actor = get_current_actor();
                        $indexer->addPage($file_path_raw, $actor['uid'], $actor['name']);
                        echo json_encode(['success' => true, 'message' => 'List created.']);
                        if ($search_idx) { try { $search_idx->upsertPage(_sidx_space(), ltrim(str_replace('..','', $file_path_raw),'/'), ''); } catch(\Throwable $_e){} }
                    } else {
                        throw new Exception('Could not create list file.');
                    }
                } else {
                    throw new Exception('A file with that name already exists.');
                }
                break;

            case 'create_chat':
                $file_path_raw = $_POST['path'];
                $file_path_sanitized = sanitize_path($file_path_raw);
                $chat_topic_init  = trim($_POST['topic'] ?? '');
                $chat_git_commit  = isset($_POST['git_commit']) && $_POST['git_commit'] === '1';
                $default_chat = ['topic' => $chat_topic_init, 'git_commit' => $chat_git_commit, 'messages' => [], 'nextMessageId' => 1];
                if (!file_exists($file_path_sanitized)) {
                    if (wiki_chat_write($file_path_sanitized, $default_chat)) {
                        $actor = get_current_actor();
                        $indexer->addPage($file_path_raw, $actor['uid'], $actor['name']);
                        echo json_encode(['success' => true, 'message' => 'Chat created.']);
                        if ($search_idx) { try { $search_idx->upsertPage(_sidx_space(), ltrim(str_replace('..','', $file_path_raw),'/'), ''); } catch(\Throwable $_e){} }
                    } else {
                        throw new Exception('Could not create chat file.');
                    }
                } else {
                    throw new Exception('A file with that name already exists.');
                }
                break;

            case 'create_search':
                $search_path_raw = $_POST['path'];
                $search_path_san = sanitize_path($search_path_raw);
                $default_search  = [
                    'query'  => trim($_POST['query'] ?? ''),
                    'source' => trim($_POST['source'] ?? 'wiki'),
                    'title'  => trim($_POST['title'] ?? ''),
                ];
                if (file_exists($search_path_san)) throw new Exception('A file with that name already exists.');
                if (file_put_contents($search_path_san, json_encode($default_search, JSON_PRETTY_PRINT)) === false) {
                    throw new Exception('Could not create search file.');
                }
                $actor = get_current_actor();
                $indexer->addPage($search_path_raw, $actor['uid'], $actor['name']);
                echo json_encode(['success' => true, 'message' => 'Search created.']);
                break;

            case 'post_chat_message':
                $file_path = sanitize_path($_POST['file']);
                $text = trim($_POST['text'] ?? '');
                if (!$text) throw new Exception('Message cannot be empty.');
                if (mb_strlen($text) > 2000) throw new Exception('Message too long (max 2000 characters).');
                $chat_data = json_decode(file_get_contents($file_path), true);
                if ($chat_data === null) throw new Exception('Invalid chat file.');
                $actor = get_current_actor();
                $is_new_topic = (bool)preg_match('/^\/newTopic(\s|$)/i', $text);
                $is_action    = (bool)preg_match('/^\/me(\s|$)/i', $text);

                // A bare /newTopic straight after another one resets a context that is
                // already empty. Drop it rather than stack a second divider in the thread
                // for a message that changes nothing.
                //
                // Both halves must be *bare*. "/newTopic let's discuss X" carries a real
                // message, so a following bare /newTopic does discard it and is not a
                // no-op; and a bare one followed by "/newTopic and now Y" posts Y. Only
                // the exact repeat is redundant. Any message in between — an AI reply
                // included — means the reset now excludes something, so the last message
                // in the thread is the only one worth comparing against.
                $nt_bare = fn($t) => trim(preg_replace('/^\/newTopic\s*/i', '', (string)$t)) === '';
                if ($is_new_topic && $nt_bare($text)) {
                    $prev_msgs = $chat_data['messages'] ?? [];
                    $prev = $prev_msgs ? end($prev_msgs) : null;
                    if ($prev && !empty($prev['is_new_topic']) && $nt_bare($prev['text'] ?? '')) {
                        echo json_encode(['success' => true, 'data' => $chat_data,
                                          'async_ai' => false, 'queued_job' => null, 'ignored' => 'new_topic']);
                        break;
                    }
                }
                $stored_text  = $is_action ? trim(preg_replace('/^\/me\s*/i', '', $text)) : $text;
                $new_msg = [
                    'id'        => $chat_data['nextMessageId'],
                    'uid'       => AUTHENTICATION_ENABLED ? (int)($actor['uid'] ?? 0) : 0,
                    'name'      => AUTHENTICATION_ENABLED ? ($actor['name'] ?? 'Unknown') : 'Local User',
                    'timestamp' => date('c'),
                    'text'      => $stored_text,
                ];
                if ($is_new_topic) $new_msg['is_new_topic'] = true;
                if ($is_action)    $new_msg['is_action']    = true;
                $chat_data['messages'][] = $new_msg;
                $chat_data['nextMessageId']++;

                // Detect first AI @mention and add a pending placeholder now so the
                // client sees a spinner immediately in the initial response.
                $_pending_ai_user       = null;
                $_pending_placeholder_id = null;
                $_ai_disabled_name      = null;
                if (!$ai_auth_user && !$is_action && defined('WIKI_SYSTEM_DATA') && file_exists(WIKI_SYSTEM_DATA . 'users.json')) {
                    // wiki_match_ai_mention() rather than a loop of its own: which AI a
                    // message addresses has to be answered the same way here and in the
                    // routing below, and a per-name \b boundary let an AI whose name is a
                    // prefix of the mentioned one ("gpt120" for "#gpt120-think") claim it.
                    $_aiu = wiki_match_ai_mention($text,
                        json_decode(file_get_contents(WIKI_SYSTEM_DATA . 'users.json'), true)['users'] ?? []);
                    // A switched-off AI is still *matched* — so "#Atlas Pro" cannot fall
                    // through to an enabled "Atlas" — and answered with a notice in the
                    // thread, where everyone reading it sees why no reply is coming. Stored
                    // with `notice` so the client words it in the reader's language (the
                    // text is the fallback) and wiki_chat_context_slice() keeps it out of
                    // what an AI is shown — it is the wiki speaking, not the AI.
                    if (wiki_ai_disabled($_aiu)) {
                        $_ai_disabled_name = (string)$_aiu['name'];
                        $chat_data['messages'][] = [
                            'id'        => $chat_data['nextMessageId'],
                            'uid'       => (int)($_aiu['uid'] ?? 0),
                            'name'      => $_ai_disabled_name,
                            'timestamp' => date('c'),
                            'text'      => 'AI User ' . $_ai_disabled_name . ' is currently disabled.',
                            'notice'    => 'ai_disabled',
                        ];
                        $chat_data['nextMessageId']++;
                        $_aiu = null;
                    }
                    // Over a daily token limit (ai_usage.php): the same kind of notice,
                    // since a run that never starts must still say why in the thread.
                    // `notice_scope` lets the client word which limit it was.
                    if ($_aiu !== null && ($_ai_limit = wiki_ai_limit_block($_aiu))) {
                        $chat_data['messages'][] = [
                            'id'           => $chat_data['nextMessageId'],
                            'uid'          => (int)($_aiu['uid'] ?? 0),
                            'name'         => (string)$_aiu['name'],
                            'timestamp'    => date('c'),
                            'text'         => wiki_ai_limit_text($_aiu, $_ai_limit),
                            'notice'       => 'ai_limit',
                            'notice_scope' => $_ai_limit['scope'],
                        ];
                        $chat_data['nextMessageId']++;
                        $_aiu = null;
                    }
                    if ($_aiu !== null) {
                        $_pending_placeholder_id = $chat_data['nextMessageId'];
                        $chat_data['messages'][] = [
                            'id'        => $_pending_placeholder_id,
                            'uid'       => (int)($_aiu['uid'] ?? 0),
                            'name'      => $_aiu['name'],
                            'timestamp' => date('c'),
                            'text'      => '',
                            'pending'   => true,
                            // The message it answers, so a cancel can take that message
                            // back (wiki_chat_take_back), and the sender's own reference
                            // for it — the browser may cancel before it has this id.
                            'request_id' => (int)$new_msg['id'],
                        ] + wiki_chat_client_ref();
                        $chat_data['nextMessageId']++;
                        $_pending_ai_user = $_aiu;
                    }
                }

                // "Always run in the background": the AI answers as a queued one-off job
                // rather than inline. Same destination as /aiJob — the placeholder already
                // written above just needs its job_id, which is also what stops the chat
                // poll's stale-pending sweep from timing it out while it waits its turn.
                $_bg_job = null;
                if ($_pending_ai_user !== null && !empty($_pending_ai_user['ai_config']['always_background'])) {
                    $_bg_space = trim(str_replace(rtrim(PAGES_DIR, '/'), '', rtrim($space_dir, '/')), '/');
                    $_bg_id    = 'oneoff_' . date('Ymd-His') . '_' . bin2hex(random_bytes(3));
                    $_bg_rel   = ltrim(str_replace(rtrim($space_dir, '/'), '', $file_path), '/');
                    $_bg_actor = get_current_actor();
                    $_bg_page_ctx = wiki_page_context_prompt($file_path, $space_dir, $indexer);

                    // A job is handed only its prompt, while an inline reply sees the
                    // recent thread. Without the transcript, switching this on would make
                    // the assistant answer every follow-up with no idea what came before.
                    $_bg_history = [];
                    $_bg_ctx = wiki_chat_context_slice($chat_data['messages'],
                        (int)($_pending_ai_user['ai_config']['context_messages'] ?? 10));
                    // The message just posted is quoted on its own below.
                    array_pop($_bg_ctx);
                    $_bg_now = time();
                    foreach ($_bg_ctx as $_bm) {
                        $_bg_history[] = wiki_chat_context_line($_bm, $_bg_now);
                    }
                    $_bg_prompt = ($_bg_history
                            ? "Earlier in this chat thread:\n" . implode("\n", $_bg_history) . "\n\n"
                            : '')
                        . 'Latest message from ' . ($new_msg['name'] ?? 'a user') . ': ' . $text;

                    foreach ($chat_data['messages'] as &$_bm2) {
                        if (($_bm2['id'] ?? null) === $_pending_placeholder_id) {
                            $_bm2['job_id'] = $_bg_id;
                            // Who may cancel it while it waits (cancel_agent_job): the client
                            // shows the button only to them and administrators.
                            $_bm2['job_by'] = (int)($_bg_actor['uid'] ?? 0);
                            break;
                        }
                    }
                    unset($_bm2);

                    $_bg_ahead = 0;
                    $_bg_mine  = 0;
                    foreach (agent_job_queue_read() as $_bq) {
                        if (($_bq['state'] ?? '') !== 'queued') continue;
                        $_bg_ahead++;
                        if ((int)($_bq['requested_by']['uid'] ?? -1) === (int)($_bg_actor['uid'] ?? 0)) $_bg_mine++;
                    }
                    // The same per-user cap /aiJob enforces. Chat makes it far easier to
                    // reach by accident, so rather than rejecting the message — it is
                    // already in the thread — the placeholder resolves to the reason.
                    if ($_bg_mine >= AGENT_JOB_MAX_QUEUED_PER_USER) {
                        foreach ($chat_data['messages'] as &$_bm3) {
                            if (($_bm3['id'] ?? null) !== $_pending_placeholder_id) continue;
                            unset($_bm3['pending']);
                            $_bm3['text'] = 'You already have ' . AGENT_JOB_MAX_QUEUED_PER_USER
                                . ' background jobs waiting. This one was not queued — let those finish and ask again.';
                            break;
                        }
                        unset($_bm3);
                        wiki_chat_write($file_path, $chat_data);
                        echo json_encode(['success' => true, 'data' => $chat_data,
                                          'async_ai' => false, 'queued_job' => null]);
                        break;
                    }
                    // `/skill <name>` from the message itself: the prompt above starts with
                    // the thread's history, not with the message.
                    $_bg_skill = wiki_skill_invocation($text);
                    agent_job_queue_mutate(function (array &$jobs) use (
                        $_bg_id, $_bg_actor, $_pending_ai_user, $_bg_space, $_bg_prompt, $_bg_rel,
                        $_pending_placeholder_id, $_bg_page_ctx, $_bg_skill
                    ) {
                        $jobs[] = [
                            'id'           => $_bg_id,
                            'state'        => 'queued',
                            'created_at'   => date('c'),
                            'requested_by' => ['uid' => $_bg_actor['uid'] ?? 0, 'name' => $_bg_actor['name'] ?? 'Local User'],
                            'ai_user_uid'  => (int)($_pending_ai_user['uid'] ?? 0),
                            'ai_user_name' => $_pending_ai_user['name'] ?? 'AI',
                            'space'        => $_bg_space,
                            'prompt'       => $_bg_prompt,
                            'skill'        => $_bg_skill,
                            // A page chat's page travels with the job; run_agent_job puts
                            // it in the system prompt, where the inline path has it.
                            'page_context' => $_bg_page_ctx,
                            'reply_to'     => ['chat' => $_bg_rel, 'message_id' => $_pending_placeholder_id],
                            // Queueing says *when* the answer arrives; how hard the model
                            // thinks is the AI user's own setting, the same on all three
                            // run paths. This used to be a hardcoded effort => high, which
                            // made "always run in the background" the most expensive mode
                            // in the product rather than the quick one it was meant to be.
                            'thinking'     => wiki_ai_thinking_config($_pending_ai_user['ai_config'] ?? []),
                            'started_at'   => null, 'finished_at' => null, 'log_file' => null, 'error' => null,
                        ];
                    });
                    $_bg_job = ['job_id' => $_bg_id, 'eta_minutes' => agent_job_eta_minutes($_bg_ahead),
                                'ai_user' => $_pending_ai_user['name'] ?? 'AI'];
                    $_pending_ai_user = null;   // queued, so nothing runs inline
                }

                // Auto-purge rides on the write this request was going to make anyway, so
                // it costs nothing and a trim can never land without the message that
                // triggered it. It runs after the AI placeholder has been appended, which
                // is why the policy protects pending messages carrying a job_id.
                $_purged = wiki_chat_autopurge($chat_data);
                if ($_purged > 0) wiki_audit_chat_purge($file_path, $_purged, 'auto');

                wiki_chat_write($file_path, $chat_data);
                // Tell whoever this message names, now, rather than leaving it to the
                // badge's scan — a backgrounded tab runs no timer, so the scan is exactly
                // what does not happen while somebody is away from the wiki. '' as the
                // "before" text: a new message is new in its entirety.
                wiki_mention_announce($stored_text, '', (int)($actor['uid'] ?? 0));
                echo json_encode(['success' => true, 'data' => $chat_data,
                                  'async_ai' => $_pending_ai_user !== null, 'queued_job' => $_bg_job,
                                  'ai_disabled' => $_ai_disabled_name]);

                if ($_pending_ai_user !== null) {
                    // Release session lock immediately so chat-poll requests are not blocked
                    // while the AI processes (which can take minutes for complex queries).
                    ignore_user_abort(true);
                    set_time_limit(0);
                    if (session_id()) session_write_close();
                    if (function_exists('fastcgi_finish_request')) fastcgi_finish_request();
                    trigger_ai_response($_pending_ai_user, $file_path, $chat_data, $indexer, $space_dir, $_pending_placeholder_id);
                }
                break;

            case 'chat_retention_preview':
                // What would this policy remove, right now. Auto-purge is silent and
                // irreversible, so the dialog shows a number before anything is enabled.
                $cp_path = sanitize_path($_REQUEST['file'] ?? '');
                $cp_pol  = (string)($_REQUEST['policy'] ?? '');
                $cp_inherit = ($cp_pol === 'inherit');
                if ($cp_inherit) $cp_pol = wiki_chat_policy_default();
                if (!wiki_chat_policy_valid($cp_pol)) throw new Exception('Unknown retention policy.');
                $cp_data = json_decode((string)@file_get_contents($cp_path), true);
                if ($cp_data === null) throw new Exception('Invalid chat file.');
                $cp_msgs = $cp_data['messages'] ?? [];
                [$cp_keep, $cp_gone] = wiki_chat_apply_policy($cp_msgs, $cp_pol);
                echo json_encode(['success' => true,
                    'total' => count($cp_msgs), 'keeps' => count($cp_keep), 'removes' => count($cp_gone),
                    // So the dialog can label "Use the wiki default" with what that is.
                    'default' => wiki_chat_policy_default(), 'resolved' => $cp_pol, 'inherited' => $cp_inherit]);
                break;

            case 'set_chat_retention':
                $cr_path = sanitize_path($_POST['file'] ?? '');
                $cr_pol  = (string)($_POST['policy'] ?? '');
                if ($cr_pol !== 'inherit' && !wiki_chat_policy_valid($cr_pol)) throw new Exception('Unknown retention policy.');
                $cr_data = json_decode((string)@file_get_contents($cr_path), true);
                if ($cr_data === null) throw new Exception('Invalid chat file.');
                if ($cr_pol === 'inherit') {
                    // Removing the key is the only way back to following the wiki default.
                    // Without this a thread is pinned the first time the dialog is saved and
                    // can never inherit again.
                    unset($cr_data['retention']);
                } else {
                    // Stored even when '' — that is the thread saying "off", which has to
                    // outrank a wiki-wide default rather than fall through to it.
                    $cr_data['retention'] = $cr_pol;
                }
                // Applied at once: a policy that did nothing until the next message would
                // look broken on a thread that is already over the limit.
                $cr_gone = wiki_chat_autopurge($cr_data);
                if ($cr_gone > 0) wiki_audit_chat_purge($cr_path, $cr_gone, 'auto');
                wiki_chat_write($cr_path, $cr_data);
                echo json_encode(['success' => true, 'removed' => $cr_gone, 'data' => $cr_data,
                    'retention' => array_key_exists('retention', $cr_data) ? (string)$cr_data['retention'] : null]);
                break;

            case 'admin_prompt_gallery':
                // Fetched here, by the server, and only because an administrator asked —
                // see system_prompt_gallery.php for why that matters.
                $g = wiki_gallery_get(!empty($_REQUEST['refresh']));
                echo json_encode(['success' => true,
                    'prompts' => $g['prompts'], 'source' => $g['source'],
                    'updated' => $g['updated'] ?? null, 'url' => $g['url']]);
                break;

            case 'admin_chat_retention':
                // The wiki-wide default, for threads that have never chosen one.
                if (isset($_POST['policy'])) {
                    $ap = (string)$_POST['policy'];
                    if (!wiki_chat_policy_valid($ap)) throw new Exception('Unknown retention policy.');
                    if (!wiki_setting_set(WIKI_CHAT_POLICY_KEY, $ap)) throw new Exception('Could not save the setting.');
                    wiki_audit_log('update', 'success', ['object' => 'settings.json',
                        'object_type' => 'setting', 'change_type' => 'chat_retention_default', 'value' => $ap]);
                }
                echo json_encode(['success' => true,
                    'policy'  => wiki_chat_policy_default(),
                    'options' => WIKI_CHAT_POLICIES]);
                break;

            case 'set_frontmatter':
                // Manual metadata editing. Unlike every other page write this one does not
                // ride along with a page save: the panel is open in read mode, so it is its
                // own write and its own commit. That was a deliberate choice — the
                // alternative was making the panel editable only in edit mode.
                $fm_path = sanitize_path($_POST['file'] ?? '');
                $fm_rel  = ltrim(str_replace('..', '', $_POST['file'] ?? ''), '/');
                if (strtolower(pathinfo($fm_rel, PATHINFO_EXTENSION)) !== 'md') {
                    throw new Exception('Only Markdown pages carry front matter.');
                }
                // Per-Space, and checked here rather than trusted from the client: the
                // client hides the editor, this refuses it. Answered before the page is
                // looked for, because the policy is a property of the Space — otherwise
                // "is this allowed at all" comes back as "Page not found".
                if (wiki_space_dir_fm_edit($space_dir) !== 'manual') {
                    throw new Exception('Editing page metadata is turned off for this Space.');
                }
                if (!is_file($fm_path)) throw new Exception('Page not found.');

                $fm_updates  = json_decode((string)($_POST['updates'] ?? '{}'), true);
                $fm_removals = json_decode((string)($_POST['removals'] ?? '[]'), true);
                if (!is_array($fm_updates) || !is_array($fm_removals)) throw new Exception('Malformed request.');

                $fm_raw      = (string)file_get_contents($fm_path);
                $fm_existing = wiki_fm_split($fm_raw)['meta'];
                // Only a *nested* value is off limits now: a list round-trips through the
                // panel and is written back in its own style (see wiki_fm_emit_field).
                $fm_kinds  = wiki_fm_value_kinds($fm_raw);
                $fm_nested = [];
                foreach ($fm_kinds as $fm_kk => $fm_kind) {
                    if ($fm_kind === 'nested') $fm_nested[] = strtolower($fm_kk);
                }
                // With stamping on, the four maintained fields are the wiki's. The client
                // draws them read-only; this is what makes that true, since a client-side
                // rule is a hint and not a guard.
                $fm_stamping = wiki_space_dir_fm_autostamp($space_dir) === 'on';
                $fm_managed  = array_map('strtolower', wiki_fm_managed_keys($space_dir));

                // Validation, because a typed value must not be able to break the block —
                // a stray line break would put the rest of the value into the document as
                // loose YAML, and a key that is not a plain scalar cannot be found again.
                $fm_clean = [];
                foreach ($fm_updates as $fm_k => $fm_v) {
                    $fm_k = trim((string)$fm_k);
                    if (!preg_match('/^[A-Za-z_][A-Za-z0-9_.\- ]*$/', $fm_k)) {
                        throw new Exception('Invalid field name: ' . $fm_k);
                    }
                    // A list arrives as an array. Each item is a scalar on one line, for
                    // the same reason a scalar value is: a line break would end the line
                    // and drop the rest of the value into the document as loose YAML.
                    if (is_array($fm_v)) {
                        $fm_items = [];
                        foreach ($fm_v as $fm_item) {
                            if (is_array($fm_item)) throw new Exception('Field "' . $fm_k . '" cannot hold nested items.');
                            $fm_item = (string)$fm_item;
                            if (preg_match('/[\r\n]/', $fm_item)) throw new Exception('A value cannot contain a line break: ' . $fm_k);
                            if (strlen($fm_item) > 2000) throw new Exception('Field "' . $fm_k . '" has an item that is too long.');
                            if (trim($fm_item) !== '') $fm_items[] = $fm_item;
                        }
                        if (count($fm_items) > 200) throw new Exception('Field "' . $fm_k . '" has too many values.');
                        if (in_array(strtolower($fm_k), $fm_nested, true)) {
                            throw new Exception('Field "' . $fm_k . '" holds a nested value; edit that in a text editor.');
                        }
                        if (in_array(strtolower($fm_k), $fm_managed, true)) {
                            throw new Exception('Field "' . $fm_k . '" is maintained by the wiki for this Space and would be overwritten on the next save.');
                        }
                        $fm_clean[$fm_k] = $fm_items;
                        continue;
                    }
                    // A key that *currently* holds a list or a nested mapping is refused
                    // for the same reason: the writer drops continuation lines when a key
                    // becomes a scalar, so this would silently delete their structure.
                    // Checked against the block text — a parsed nested mapping is a string
                    // and is_array() would wave it through (see wiki_fm_structured_keys).
                    if (in_array(strtolower($fm_k), $fm_nested, true)) {
                        throw new Exception('Field "' . $fm_k . '" holds a nested value; edit that in a text editor.');
                    }
                    if (in_array(strtolower($fm_k), $fm_managed, true)) {
                        throw new Exception('Field "' . $fm_k . '" is maintained by the wiki for this Space and would be overwritten on the next save.');
                    }
                    $fm_v = (string)$fm_v;
                    if (preg_match('/[\r\n]/', $fm_v)) throw new Exception('A field value cannot contain a line break: ' . $fm_k);
                    if (strlen($fm_v) > 2000) throw new Exception('Field "' . $fm_k . '" is too long.');
                    $fm_clean[$fm_k] = $fm_v;
                }
                // A field bound to a branch of the taxonomy takes only that branch's items,
                // spelled as the tree spells them (taxonomy.php).
                foreach ($fm_clean as $fm_k => $fm_v) {
                    try { $fm_clean[$fm_k] = wiki_tax_field_check((string)$fm_k, $fm_v); }
                    catch (WikiTaxonomyException $e) {
                        wiki_audit_finish($_audit, 'failure', $e->getMessage(), null, $_audit_space);
                        echo json_encode(['success' => false, 'refused' => true, 'message' => $e->getMessage()]);
                        exit;
                    }
                }
                $fm_drop = [];
                foreach ($fm_removals as $fm_r) {
                    $fm_r = trim((string)$fm_r);
                    if ($fm_r !== '') $fm_drop[] = $fm_r;
                }

                // The panel edits the block it was handed at page load. Refuse a blind
                // overwrite of a file that has moved on since — same mtime+size signal the
                // open-page watcher uses, and for the same reason (filemtime has 1-second
                // resolution, so size is what catches a write in the same second).
                $fm_base_m = isset($_POST['base_mtime']) ? (int)$_POST['base_mtime'] : 0;
                $fm_base_s = isset($_POST['base_size'])  ? (int)$_POST['base_size']  : -1;
                if ($fm_base_m > 0 && $fm_base_s >= 0) {
                    clearstatcache(true, $fm_path);
                    if (filemtime($fm_path) !== $fm_base_m || filesize($fm_path) !== $fm_base_s) {
                        echo json_encode(['success' => false, 'stale' => true,
                            'message' => 'The page changed on disk since you opened it. Reload and try again.']);
                        break;
                    }
                }

                $fm_new = wiki_fm_set($fm_raw, $fm_clean, $fm_drop);
                if ($fm_new === $fm_raw) {
                    // Nothing actually changed: no write, no commit, no index touch. An
                    // edit that changes nothing should not appear in the history.
                    clearstatcache(true, $fm_path);
                    echo json_encode(['success' => true, 'unchanged' => true,
                                      'frontmatter' => wiki_fm_ordered($fm_existing) ?: null,
                                      'lastUpdated' => filemtime($fm_path), 'size' => strlen($fm_raw)]);
                    break;
                }
                if (($sk_folder = wiki_skill_file_folder_abs($fm_path)) !== null) {
                    $sk_errs = wiki_skill_validate($fm_new, $sk_folder);
                    if ($sk_errs) throw new Exception('This skill was not saved: ' . implode(' ', array_column($sk_errs, 'message')));
                }
                if (file_put_contents($fm_path, $fm_new) === false) throw new Exception('Failed to save metadata.');

                $actor = get_current_actor();
                $indexer->updateModified($_POST['file'], $actor['uid'] ?? null, $actor['name'] ?? null);
                // The FTS index holds the *body*, which this cannot change — front matter
                // is stripped on the way in (see the save action), so there is nothing to
                // re-index and a no-op upsert would only cost a write.
                //
                // Stamping does run, with `changed` true: editing a page's metadata is
                // editing the page, so `updated` moving is right even though the body did
                // not. The body-changed rule exists to stop *no-op saves* churning git,
                // and this is not one — something was deliberately changed.
                $fm_final = $fm_new;
                if ($fm_stamping) {
                    $fm_entry_now = $indexer->getAllPages()[$indexer->getId($fm_rel)] ?? null;
                    if (wiki_fm_autostamp_file($fm_path, $fm_entry_now, $actor['name'] ?? null, true) !== null) {
                        $fm_final = (string)file_get_contents($fm_path);
                    }
                }
                clearstatcache(true, $fm_path);
                echo json_encode([
                    'success'     => true,
                    'frontmatter' => wiki_fm_ordered(wiki_fm_split($fm_final)['meta']) ?: null,
                    'frontmatter_nested' => wiki_fm_nested_keys($fm_final) ?: null,
                    'frontmatter_managed' => wiki_fm_managed_keys($space_dir) ?: null,
                    'lastUpdated' => filemtime($fm_path),
                    'size'        => strlen($fm_final),
                ]);
                if ($indexer->getGitCommit($fm_rel, true)) {
                    if (function_exists('fastcgi_finish_request')) fastcgi_finish_request();
                    $fm_git_name  = $actor['name'] ?? 'Wiki';
                    $fm_git_email = (AUTHENTICATION_ENABLED && !empty($_SESSION['user']['email']))
                        ? $_SESSION['user']['email'] : 'wiki@localhost';
                    git_auto_commit($fm_path, $fm_git_name, $fm_git_email,
                                    'Update metadata of ' . basename($fm_rel));
                }
                break;

            case 'admin_system_info':
                // Everything an operator would otherwise have to ssh in to find out.
                // The server half; the browser reports the CDN libraries itself, because
                // for three of the four the version is whatever jsdelivr served *that
                // browser* and is not knowable here at all.
                $si_lock = [];
                $si_lock_file = __DIR__ . '/composer.lock';
                if (is_file($si_lock_file)) {
                    $si_json = json_decode((string)@file_get_contents($si_lock_file), true) ?: [];
                    foreach (($si_json['packages'] ?? []) as $si_p) {
                        $si_lock[] = ['name' => (string)($si_p['name'] ?? ''),
                                      'version' => (string)($si_p['version'] ?? '')];
                    }
                }
                // Extensions the features actually depend on, named so a missing one
                // reads as a cause rather than a curiosity.
                $si_ext = [];
                foreach (['curl' => 'AI, MCP and realtime publishing',
                          'pdo_sqlite' => 'FTS5 search',
                          'mbstring' => 'non-ASCII titles and search',
                          'openssl' => 'OIDC login',
                          'zip' => 'importing AI skills from a zip file',
                          'json' => 'everything'] as $si_name => $si_why) {
                    $si_ext[] = ['name' => $si_name, 'loaded' => extension_loaded($si_name), 'why' => $si_why];
                }
                echo json_encode([
                    'success'  => true,
                    'wiki'     => is_file(__DIR__ . '/VERSION')
                        ? trim((string)file_get_contents(__DIR__ . '/VERSION')) : '',
                    'php'      => PHP_VERSION,
                    'server'   => $_SERVER['SERVER_SOFTWARE'] ?? '',
                    'sqlite'   => class_exists('SQLite3') ? SQLite3::version()['versionString'] : '',
                    'search'   => defined('SEARCH_ENGINE') ? (string)SEARCH_ENGINE : '',
                    'auth'     => wiki_auth_mode(),
                    'realtime' => wiki_realtime_enabled(),
                    'mercure'  => wiki_mercure_version(),
                    'composer' => $si_lock,
                    'ext'      => $si_ext,
                ]);
                break;

            case 'admin_ai_memory_settings':
                // The house default for "does this AI User learn". Per-AI values still
                // win, including an explicit 'off' — see the note on the tri-state in
                // admin_save_ai_user.
                if (isset($_POST['enabled'])) {
                    $aim_on = in_array($_POST['enabled'], ['1', 'true'], true);
                    if (!wiki_setting_set('ai_memory_default', $aim_on)) {
                        throw new Exception('Could not save the setting — is WIKI_SYSTEM_DATA writable?');
                    }
                    wiki_audit_log('update', 'success', ['object' => 'settings.json',
                        'object_type' => 'setting', 'change_type' => 'ai_memory_default',
                        'value' => $aim_on ? '1' : '0']);
                }
                echo json_encode(['success' => true, 'enabled' => (bool)wiki_setting('ai_memory_default', false)]);
                break;

            // Admin → Content → Retention policies: the logs and run histories (retention.php).
            // GET returns the settings plus, per log, what it holds and what its limit would
            // remove — computed from the values in the query when given, so the tab can show
            // the effect of a change before it is saved. POST saves; POST run=1 sweeps now.
            case 'admin_retention_settings':
                require_once __DIR__ . '/retention.php';
                $rt_deleted = null;
                if ($_SERVER['REQUEST_METHOD'] === 'POST') {
                    if (($_POST['run'] ?? '') === '1') $rt_deleted = wiki_retention_sweep();
                    else wiki_retention_save($_POST);
                }
                $rt_cfg  = wiki_retention_all();
                $rt_scan = [];
                foreach (array_keys(WIKI_RETENTION_LOGS) as $rt_item) {
                    $rt_days = isset($_GET[$rt_item . '_days']) && is_numeric($_GET[$rt_item . '_days'])
                        ? max(0, (int)$_GET[$rt_item . '_days']) : $rt_cfg[$rt_item . '_days'];
                    $rt_scan[$rt_item] = wiki_retention_scan($rt_item, $rt_days);
                }
                echo json_encode(['success' => true, 'settings' => $rt_cfg, 'fields' => WIKI_RETENTION_FIELDS,
                    'scan' => $rt_scan, 'log_dir' => wiki_retention_log_root() !== null,
                    'deleted' => $rt_deleted]);
                break;

            case 'admin_mention_settings':
                // How far back My Mentions looks. A mention is not a record the wiki
                // stores — it is found by reading content — so this is a cutoff on the
                // scan rather than a deletion, and nothing is destroyed by shortening
                // it. 0 means no limit, which is what every wiki did before the setting
                // existed; the default for a wiki that has never set it is 90.
                if (isset($_POST['days'])) {
                    $mn_days = max(0, (int)$_POST['days']);
                    if (!wiki_setting_set('mention_retention_days', $mn_days)) {
                        throw new Exception('Could not save the setting — is WIKI_SYSTEM_DATA writable?');
                    }
                    wiki_audit_log('update', 'success', ['object' => 'settings.json',
                        'object_type' => 'setting', 'change_type' => 'mention_retention_days',
                        'value' => (string)$mn_days]);
                }
                echo json_encode(['success' => true,
                    'days' => (int)wiki_setting('mention_retention_days', WIKI_MENTION_DAYS_DEFAULT)]);
                break;

            case 'admin_frontmatter_settings':
                // How the wiki treats a page's own `---` metadata block. Reading and
                // preserving it is unconditional — these are the choices that are not.
                if (isset($_POST['expose_ai'])) {
                    $fm_exp = in_array($_POST['expose_ai'], ['1', 'true'], true);
                    if (!wiki_setting_set('frontmatter_expose_ai', $fm_exp)) {
                        throw new Exception('Could not save the setting — is WIKI_SYSTEM_DATA writable?');
                    }
                    wiki_audit_log('update', 'success', ['object' => 'settings.json',
                        'object_type' => 'setting', 'change_type' => 'frontmatter_expose_ai',
                        'value' => $fm_exp ? '1' : '0']);
                }
                echo json_encode(['success' => true, 'expose_ai' => wiki_fm_expose_to_ai()]);
                break;

            case 'geocode':
                // Insert → Map: look an address up, once, while an author inserts a map —
                // the block then stores the coordinates. An $edit_action because only
                // somebody who can write a page has a reason to ask; see maps.php for why
                // it goes through the server at all.
                if (!wiki_map_settings()['enabled']) throw new Exception('Maps are switched off on this wiki.');
                $gc_q = trim((string)($_GET['q'] ?? ''));
                if ($gc_q === '') throw new Exception('Type an address to look up.');
                if (mb_strlen($gc_q) > 300) throw new Exception('That address is too long.');
                $gc_lang = preg_match('/^[a-z]{2}(-[A-Za-z]{2})?$/', (string)($_GET['lang'] ?? '')) ? $_GET['lang'] : '';
                try {
                    $gc = wiki_geocode($gc_q, $gc_lang);
                } catch (\Throwable $e) {
                    throw new Exception('The address could not be looked up: ' . $e->getMessage());
                }
                echo json_encode(['success' => true, 'results' => $gc['results'], 'cached' => $gc['cached']]);
                break;

            case 'admin_map_settings':
                if ($_SERVER['REQUEST_METHOD'] === 'POST') {
                    $ms_in = json_decode((string)($_POST['settings'] ?? ''), true);
                    if (!is_array($ms_in)) throw new Exception('No settings were sent.');
                    try {
                        $ms_ok = wiki_map_settings_save($ms_in);
                    } catch (InvalidArgumentException $e) {
                        throw new Exception($e->getMessage());
                    }
                    if (!$ms_ok) throw new Exception('Could not save the setting — is WIKI_SYSTEM_DATA writable?');
                    wiki_audit_log('update', 'success', ['object' => 'settings.json',
                        'object_type' => 'setting', 'change_type' => 'maps',
                        'value' => json_encode(wiki_map_settings())]);
                }
                echo json_encode(['success' => true, 'settings' => wiki_map_settings(),
                                  'defaults' => ['geocoder' => WIKI_MAP_GEOCODER_DEFAULT,
                                                 'tiles' => array_map(fn($l) => $l['url'], WIKI_MAP_TILES_DEFAULT)]]);
                break;

            case 'toggle_chat_debug':
                // /debug — per-thread context accounting. The flag has to live in the
                // chat file because trigger_ai_response reads it server-side, long after
                // the request that set it has finished. Turning it off sweeps the reports
                // so a thread never accumulates them.
                $td_path = sanitize_path($_POST['file'] ?? '');
                if (!is_file($td_path)) throw new Exception('Chat file not found.');
                $td_data = json_decode(file_get_contents($td_path), true);
                if ($td_data === null) throw new Exception('Invalid chat file.');
                $td_on   = empty($td_data['debug']);
                $td_removed = 0;
                if ($td_on) {
                    $td_data['debug'] = true;
                } else {
                    unset($td_data['debug']);
                    $td_before = count($td_data['messages'] ?? []);
                    $td_data['messages'] = array_values(array_filter($td_data['messages'] ?? [], fn($m) => empty($m['is_debug'])));
                    $td_removed = $td_before - count($td_data['messages']);
                }
                wiki_chat_write($td_path, $td_data);
                echo json_encode(['success' => true, 'debug' => $td_on, 'removed' => $td_removed, 'data' => $td_data]);
                break;

            case 'queue_agent_job':
                // One-off AI job from the chat prompt (/aiJob #AiUser <prompt>).
                // This request only *accepts* the job: it appends the request and a
                // pending placeholder to the thread, queues the work, and answers with
                // an ETA. run_ai_agent_jobs.php executes it and fills the placeholder
                // in — deliberately unlike post_chat_message, which runs the AI inline.
                if (!defined('WIKI_SYSTEM_DATA')) throw new Exception('WIKI_SYSTEM_DATA is not configured.');
                $qj_path = sanitize_path($_POST['file'] ?? '');
                if (!is_file($qj_path)) throw new Exception('Chat file not found.');
                $qj_prompt = trim($_POST['prompt'] ?? '');
                // Read before the thread history is put in front of the prompt, which
                // would push `/skill <name>` off the start where it is recognised.
                $qj_skill  = wiki_skill_invocation($qj_prompt);
                if ($qj_prompt === '') throw new Exception('The job needs a prompt.');
                if (mb_strlen($qj_prompt) > 4000) throw new Exception('Job prompt too long (max 4000 characters).');

                // The AI user is explicit — no focus fallback. An expensive background
                // job should never run on a guess about who was meant.
                $qj_ai_name = ltrim(trim($_POST['ai_user'] ?? ''), '#@');
                if ($qj_ai_name === '') throw new Exception('Specify the AI user to run the job: /aiJob #AiUser <prompt>');
                $qj_users = is_file(WIKI_SYSTEM_DATA . 'users.json')
                    ? (json_decode(file_get_contents(WIKI_SYSTEM_DATA . 'users.json'), true)['users'] ?? []) : [];
                $qj_ai = null;
                foreach ($qj_users as $_qu) {
                    if (empty($_qu['is_ai'])) continue;
                    if (mb_strtolower((string)($_qu['name'] ?? '')) === mb_strtolower($qj_ai_name)) { $qj_ai = $_qu; break; }
                }
                if (!$qj_ai) throw new Exception('No AI user named "' . $qj_ai_name . '".');
                if (wiki_ai_disabled($qj_ai)) throw new Exception('The AI user "' . ($qj_ai['name'] ?? $qj_ai_name) . '" is switched off.');
                if ($qj_limit = wiki_ai_limit_block($qj_ai)) throw new Exception(wiki_ai_limit_text($qj_ai, $qj_limit));

                // The job runs later, outside this session — so the AI user's own space
                // grant is what authorises it, checked here while we still can.
                $qj_space = trim(str_replace(rtrim(PAGES_DIR, '/'), '', rtrim($space_dir, '/')), '/');
                $qj_ai_spaces = $qj_ai['spaces'] ?? null;
                if ($qj_ai_spaces !== null && $qj_space !== '' && !in_array($qj_space, (array)$qj_ai_spaces, true)) {
                    throw new Exception('"' . ($qj_ai['name'] ?? 'That AI user') . '" does not have access to this space.');
                }

                $qj_actor = get_current_actor();
                $qj_uid   = AUTHENTICATION_ENABLED ? ($qj_actor['uid'] ?? null) : 0;
                $qj_ahead = 0;
                $qj_mine  = 0;
                foreach (agent_job_queue_read() as $_qq) {
                    if (($_qq['state'] ?? '') !== 'queued') continue;
                    $qj_ahead++;
                    if ((int)($_qq['requested_by']['uid'] ?? -1) === (int)$qj_uid) $qj_mine++;
                }
                if ($qj_mine >= AGENT_JOB_MAX_QUEUED_PER_USER) {
                    throw new Exception('You already have ' . AGENT_JOB_MAX_QUEUED_PER_USER
                        . ' jobs waiting. Let those finish before queuing more.');
                }

                $qj_chat = json_decode((string)file_get_contents($qj_path), true);
                if ($qj_chat === null) throw new Exception('Invalid chat file.');
                $qj_id   = 'oneoff_' . date('Ymd-His') . '_' . bin2hex(random_bytes(3));
                $qj_rel  = ltrim(str_replace(rtrim($space_dir, '/'), '', $qj_path), '/');
                // The same two things the background chat path gives a job, because a job
                // queued from a thread is about that thread whichever way it was asked
                // for. The typed prompt still comes last, so it remains the instruction.
                $qj_page_ctx = wiki_page_context_prompt($qj_path, $space_dir, $indexer);
                // What the person typed, for the message in the thread. $qj_prompt gains the
                // thread's transcript below, which is for the AI — it used to be what the
                // thread showed too, transcript and all.
                $qj_typed = $qj_prompt;
                $qj_history  = [];
                $qj_now      = time();
                foreach (wiki_chat_context_slice($qj_chat['messages'] ?? [],
                             (int)($qj_ai['ai_config']['context_messages'] ?? 10)) as $_qm) {
                    $qj_history[] = wiki_chat_context_line($_qm, $qj_now);
                }
                if ($qj_history) {
                    $qj_prompt = "Earlier in this chat thread:\n" . implode("\n", $qj_history)
                               . "\n\nThe request: " . $qj_prompt;
                }

                // The request, as the user typed it, so the thread reads normally.
                $qj_chat['messages'][] = [
                    'id'        => $qj_chat['nextMessageId'],
                    'uid'       => AUTHENTICATION_ENABLED ? (int)($qj_actor['uid'] ?? 0) : 0,
                    'name'      => AUTHENTICATION_ENABLED ? ($qj_actor['name'] ?? 'Unknown') : 'Local User',
                    'timestamp' => date('c'),
                    'text'      => '/aiJob #' . ($qj_ai['name'] ?? $qj_ai_name) . ' ' . $qj_typed,
                ];
                $qj_req_id = (int)$qj_chat['nextMessageId'];
                $qj_chat['nextMessageId']++;
                // Placeholder the runner fills in. 'job_id' marks it as job-backed so
                // the chat poll's stale-pending sweep leaves it alone (see chat_messages).
                $qj_msg_id = $qj_chat['nextMessageId'];
                $qj_chat['messages'][] = [
                    'id'        => $qj_msg_id,
                    'uid'       => (int)($qj_ai['uid'] ?? 0),
                    'name'      => $qj_ai['name'] ?? 'AI',
                    'timestamp' => date('c'),
                    'text'      => '',
                    'pending'   => true,
                    'job_id'    => $qj_id,
                    'job_by'    => (int)$qj_uid,
                    'request_id' => $qj_req_id,
                ] + wiki_chat_client_ref();
                $qj_chat['nextMessageId']++;

                $qj_eta = agent_job_eta_minutes($qj_ahead);
                agent_job_queue_mutate(function (array &$jobs) use (
                    $qj_id, $qj_actor, $qj_uid, $qj_ai, $qj_space, $qj_prompt, $qj_rel, $qj_msg_id,
                    $qj_page_ctx, $qj_skill
                ) {
                    $jobs[] = [
                        'id'           => $qj_id,
                        'state'        => 'queued',
                        'created_at'   => date('c'),
                        'requested_by' => ['uid' => $qj_uid, 'name' => $qj_actor['name'] ?? 'Local User'],
                        'ai_user_uid'  => (int)($qj_ai['uid'] ?? 0),
                        'ai_user_name' => $qj_ai['name'] ?? 'AI',
                        'space'        => $qj_space,
                        'prompt'       => $qj_prompt,
                        'skill'        => $qj_skill,
                        // The page a page-chat thread is attached to, as the background
                        // chat path has always passed. Without it /aiJob asked in a page
                        // chat could not see the page, while mentioning the same AI in the
                        // same thread could — same destination, different information.
                        'page_context' => $qj_page_ctx,
                        'reply_to'     => ['chat' => $qj_rel, 'message_id' => $qj_msg_id],
                        // Effort is the AI user's setting, not something /aiJob decides:
                        // queuing is about when the answer arrives, not how hard the model
                        // works. See wiki_ai_thinking_config().
                        'thinking'     => wiki_ai_thinking_config($qj_ai['ai_config'] ?? []),
                        'started_at'   => null,
                        'finished_at'  => null,
                        'log_file'     => null,
                        'error'        => null,
                    ];
                });

                // Written only after the job is safely queued: a placeholder with no job
                // behind it would spin until the stale sweep gave up on it.
                wiki_chat_write($qj_path, $qj_chat);
                echo json_encode([
                    'success'     => true,
                    'job_id'      => $qj_id,
                    'eta_minutes' => $qj_eta,
                    'ai_user'     => $qj_ai['name'] ?? 'AI',
                    'queued_ahead' => $qj_ahead,
                    'data'        => $qj_chat,
                ]);
                break;

            case 'ai_explain':
                // Ephemeral, synchronous "explain this selection" — a single tool-free
                // completion returned as text (no .chat file, no placeholder message).
                $ex_text = trim($_POST['text'] ?? '');
                if ($ex_text === '') throw new Exception('No text provided.');
                if (mb_strlen($ex_text) > 4000) $ex_text = mb_substr($ex_text, 0, 4000);
                $ex_uid = isset($_POST['uid']) && $_POST['uid'] !== '' ? (int)$_POST['uid'] : null;
                // Resolve an AI user accessible in the current space (explicit uid wins,
                // else the first is_ai user whose space grant covers this space).
                $ex_users = defined('WIKI_SYSTEM_DATA') && file_exists(WIKI_SYSTEM_DATA . 'users.json')
                    ? (json_decode(file_get_contents(WIKI_SYSTEM_DATA . 'users.json'), true)['users'] ?? []) : [];
                $ex_space = basename(trim($_REQUEST['space'] ?? ''));
                $ex_ai = null;
                foreach ($ex_users as $_eu) {
                    if (empty($_eu['is_ai']) || wiki_ai_disabled($_eu)) continue;
                    if ($ex_uid !== null) { if ((int)($_eu['uid'] ?? -1) === $ex_uid) { $ex_ai = $_eu; break; } continue; }
                    $_esp = $_eu['spaces'] ?? null;
                    if ($_esp === null || $ex_space === '' || in_array($ex_space, (array)$_esp, true)) { $ex_ai = $_eu; break; }
                }
                if (!$ex_ai) throw new Exception('No AI user is available to explain the selection.');
                $ex_page = trim($_POST['page'] ?? '');
                $ex_page = $ex_page !== '' ? preg_replace('/\.[^.]+$/', '', basename($ex_page)) : '';
                $ex_system = 'You are a concise explainer embedded in a wiki reader. Explain or define the user\'s '
                    . 'selected text in 2–4 short sentences of plain prose. Be direct — no preamble, no restating '
                    . 'the request, no Markdown headings.';
                $ex_user = ($ex_page !== '' ? "Selected from the wiki page \"{$ex_page}\".\n\n" : '')
                    . "Selected text:\n\"\"\"\n{$ex_text}\n\"\"\"";
                $ex_res = _ai_quick_reply($ex_ai, $ex_system, $ex_user, 400);
                echo json_encode([
                    'success' => $ex_res['ok'],
                    'reply'   => $ex_res['reply'] ?? null,
                    'ai'      => $ex_ai['name'] ?? '',
                    'message' => $ex_res['error'] ?? null,
                ]);
                break;

            case 'delete_chat_message':
                $file_path = sanitize_path($_POST['file']);
                $msg_id = (int)($_POST['id'] ?? 0);
                $chat_data = json_decode(file_get_contents($file_path), true);
                if ($chat_data === null) throw new Exception('Invalid chat file.');
                $idx = null;
                foreach ($chat_data['messages'] as $i => $msg) {
                    if ((int)$msg['id'] === $msg_id) { $idx = $i; break; }
                }
                if ($idx === null) throw new Exception('Message not found.');
                $current_uid  = AUTHENTICATION_ENABLED ? (int)($_SESSION['user']['uid'] ?? 0) : 0;
                $current_role = get_current_role();
                if ((int)($chat_data['messages'][$idx]['uid'] ?? -1) !== $current_uid && $current_role !== 'admin') {
                    throw new Exception('Permission denied.');
                }
                array_splice($chat_data['messages'], $idx, 1);
                wiki_chat_write($file_path, $chat_data);
                echo json_encode(['success' => true, 'data' => $chat_data]);
                break;

            case 'cancel_pending_chat_message':
                // Cancel an inline AI reply. Named by the placeholder's `id`, or by the
                // `ref` the browser sent with the message — the modal's Cancel can come
                // before the browser has heard the placeholder's id. The run is told through
                // its marker file and stops before its next model call; the request is taken
                // back into the composer when it is the canceller's own (page_chat.php).
                // A queued job is cancel_agent_job's: its run is not in a process to tell.
                $file_path = sanitize_path($_POST['file']);
                $msg_id = (int)($_POST['id'] ?? 0);
                $cp_ref = (string)($_POST['ref'] ?? '');
                $cp_uid = AUTHENTICATION_ENABLED ? (int)($_SESSION['user']['uid'] ?? -1) : 0;
                $cp_restore = null;
                $cp_release = wiki_chat_lock($file_path);
                try {
                    $chat_data = json_decode((string)file_get_contents($file_path), true);
                    if ($chat_data === null) throw new Exception('Invalid chat file.');
                    $cp_msg = null;
                    foreach ($chat_data['messages'] as $_cm) {
                        if (empty($_cm['pending']) || !empty($_cm['job_id'])) continue;
                        if (($msg_id > 0 && (int)($_cm['id'] ?? -1) === $msg_id)
                            || ($cp_ref !== '' && ($_cm['client_ref'] ?? '') === $cp_ref)) { $cp_msg = $_cm; break; }
                    }
                    if ($cp_msg === null) throw new Exception('No pending message found with that ID.');
                    $msg_id = (int)$cp_msg['id'];
                    // Who asked may cancel, and an administrator. A placeholder from before
                    // `request_id` names nobody, and stays as open as it always was.
                    if (isset($cp_msg['request_id']) && get_current_role() !== 'admin') {
                        foreach ($chat_data['messages'] as $_cm) {
                            if ((int)($_cm['id'] ?? -1) === (int)$cp_msg['request_id'] && (int)($_cm['uid'] ?? -1) !== $cp_uid) {
                                throw new Exception('Only the person who asked, or an administrator, can cancel this.');
                            }
                        }
                    }
                    @touch(wiki_chat_cancel_marker($file_path, $msg_id));
                    $cp_restore = wiki_chat_take_back($chat_data, $msg_id, $cp_uid);
                    if ($cp_restore === null) {
                        foreach ($chat_data['messages'] as &$_cm) {
                            if ((int)($_cm['id'] ?? -1) !== $msg_id) continue;
                            $_cm['text'] = '⚠️ Request cancelled.';
                            $_cm['timestamp'] = date('c');
                            unset($_cm['pending']);
                            break;
                        }
                        unset($_cm);
                    }
                    wiki_chat_write($file_path, $chat_data);
                } finally {
                    $cp_release();
                }
                echo json_encode(['success' => true, 'data' => $chat_data, 'restore_text' => $cp_restore]);
                break;

            case 'cancel_agent_job':
                // Cancel a job-backed placeholder's job while it is still waiting for the
                // runner. The queue is the authority: the job is switched to `cancelled`
                // under the queue lock, and only if it is still `queued`, so it can never
                // race a runner claiming it — whichever takes the lock first wins, and a job
                // that has started is refused rather than half-stopped. Only then does the
                // placeholder change. The requester or an administrator may cancel.
                $cj_path = sanitize_path($_POST['file'] ?? '');
                $cj_msg  = (int)($_POST['id'] ?? 0);
                if (!is_file($cj_path)) throw new Exception('Chat file not found.');
                $cj_chat = json_decode((string)file_get_contents($cj_path), true);
                if (!is_array($cj_chat['messages'] ?? null)) throw new Exception('Invalid chat file.');
                $cj_job = null;
                foreach ($cj_chat['messages'] as $_cjm) {
                    if ((int)($_cjm['id'] ?? -1) === $cj_msg && !empty($_cjm['pending']) && !empty($_cjm['job_id'])) {
                        $cj_job = (string)$_cjm['job_id'];
                        break;
                    }
                }
                if ($cj_job === null) throw new Exception('This job is no longer waiting — it may already have finished.');
                $cj_actor = get_current_actor();
                $cj_uid   = AUTHENTICATION_ENABLED ? (int)($cj_actor['uid'] ?? -1) : 0;
                $cj_admin = get_current_role() === 'admin';
                $cj_rel   = ltrim(str_replace(rtrim($space_dir, '/'), '', $cj_path), '/');
                $cj_res = agent_job_queue_mutate(function (array &$jobs) use ($cj_job, $cj_uid, $cj_admin, $cj_rel, $cj_msg, $cj_actor) {
                    foreach ($jobs as &$j) {
                        if (($j['id'] ?? '') !== $cj_job) continue;
                        // The placeholder must be the one this job replies to, or any thread
                        // the caller can write could name another thread's job.
                        if (($j['reply_to']['chat'] ?? '') !== $cj_rel || (int)($j['reply_to']['message_id'] ?? 0) !== $cj_msg) return 'missing';
                        if (!$cj_admin && (int)($j['requested_by']['uid'] ?? -1) !== $cj_uid) return 'denied';
                        if (($j['state'] ?? '') !== 'queued') return 'started';
                        $j['state']        = 'cancelled';
                        $j['finished_at']  = date('c');
                        $j['cancelled_by'] = ['uid' => $cj_uid, 'name' => $cj_actor['name'] ?? 'Local User'];
                        agent_job_announce($j);
                        return 'ok';
                    }
                    return 'missing';
                });
                if ($cj_res === 'denied')  throw new Exception('Only the person who asked for this job, or an administrator, can cancel it.');
                if ($cj_res === 'started') throw new Exception('The job has already started and can no longer be cancelled.');
                $cj_who = AUTHENTICATION_ENABLED ? ($cj_actor['name'] ?? '') : '';
                // 'missing': no queue entry behind the placeholder (pruned, or the queue file
                // was lost) — nothing will ever run it, so it is resolved rather than refused.
                // The lock the runner's delivery takes, so the placeholder is never rewritten
                // by both at once.
                $cj_release = wiki_chat_lock($cj_path);
                try {
                    $cj_chat = json_decode((string)file_get_contents($cj_path), true);
                    // The asker's own request goes back into their composer, to be changed
                    // and sent again (page_chat.php); otherwise the placeholder says who
                    // cancelled it.
                    $cj_restore = wiki_chat_take_back($cj_chat, $cj_msg, $cj_uid);
                    if ($cj_restore === null) {
                        foreach ($cj_chat['messages'] as &$_cjm) {
                            if ((int)($_cjm['id'] ?? -1) !== $cj_msg) continue;
                            unset($_cjm['pending']);
                            // Stored in English for every other reader of the file (exports,
                            // AI transcripts); `notice` lets the chat views word it in the
                            // reader's language.
                            $_cjm['text']         = '⚠️ Job cancelled' . ($cj_who !== '' ? ' by ' . $cj_who : '') . ' before it started.';
                            $_cjm['notice']       = 'job_cancelled';
                            $_cjm['cancelled_by'] = $cj_who;
                            $_cjm['timestamp']    = date('c');
                            break;
                        }
                        unset($_cjm);
                    }
                    wiki_chat_write($cj_path, $cj_chat);
                } finally {
                    $cj_release();
                    @unlink($cj_path . '.ai-status.' . $cj_msg);
                }
                echo json_encode(['success' => true, 'data' => $cj_chat, 'restore_text' => $cj_restore]);
                break;

            case 'update_chat_topic':
                $file_path = sanitize_path($_POST['file']);
                $new_topic = trim($_POST['topic'] ?? '');
                $chat_data = json_decode(file_get_contents($file_path), true);
                if ($chat_data === null) throw new Exception('Invalid chat file.');
                $chat_data['topic'] = $new_topic;
                wiki_chat_write($file_path, $chat_data);
                echo json_encode(['success' => true, 'data' => $chat_data]);
                break;

            case 'purge_chat_messages':
                $file_path = sanitize_path($_POST['file']);
                $keep = max(0, (int)($_POST['keep'] ?? 0));
                $chat_data = json_decode(file_get_contents($file_path), true);
                if ($chat_data === null) throw new Exception('Invalid chat file.');
                $_before = count($chat_data['messages'] ?? []);
                // Pinned messages and a queued job's placeholder survive, as they do
                // auto-purge: the cron runner writes its answer into that placeholder, and
                // a purge that removed it left the answer with nowhere to go.
                [$chat_data['messages']] = wiki_chat_purge_keep_last($chat_data['messages'] ?? [], $keep);
                $_gone = $_before - count($chat_data['messages']);
                if ($_gone > 0) wiki_audit_chat_purge($file_path, $_gone, 'manual');
                wiki_chat_write($file_path, $chat_data);
                echo json_encode(['success' => true, 'data' => $chat_data]);
                break;

            case 'set_git_commit':
                $file_path_sgc = sanitize_path($_POST['file']);
                $rel_sgc       = ltrim(str_replace('..', '', $_POST['file']), '/');
                $ext_sgc       = pathinfo($rel_sgc, PATHINFO_EXTENSION);
                $enabled_sgc   = ($_POST['enabled'] ?? '0') === '1';
                if (in_array($ext_sgc, ['md', 'drawio', 'json'], true)) {
                    $indexer->setGitCommit($rel_sgc, $enabled_sgc);
                } elseif (in_array($ext_sgc, ['chat', 'list'], true)) {
                    if (!file_exists($file_path_sgc)) throw new Exception('File not found.');
                    $data_sgc = json_decode(file_get_contents($file_path_sgc), true);
                    if ($data_sgc === null) throw new Exception('Invalid file.');
                    $data_sgc['git_commit'] = $enabled_sgc;
                    file_put_contents($file_path_sgc, json_encode($data_sgc, JSON_PRETTY_PRINT));
                }
                echo json_encode(['success' => true, 'git_commit' => $enabled_sgc]);
                break;

            case 'git_restore':
                $file_path_gr = sanitize_path($_POST['file']);
                $rel_gr       = ltrim(str_replace('..', '', $_POST['file']), '/');
                $hash_gr      = preg_replace('/[^a-f0-9]/i', '', $_POST['hash'] ?? '');
                if (strlen($hash_gr) < 7) throw new Exception('Invalid commit hash.');
                $git_root_gr  = find_git_root();
                if (!$git_root_gr) throw new Exception('No git repository found.');
                $git_relpath_gr = $git_root_gr['prefix'] . $rel_gr;
                $show = git_run(['show', $hash_gr . ':' . $git_relpath_gr], $git_root_gr['root']);
                if ($show['code'] !== 0) throw new Exception('Could not retrieve file at that revision.');
                if (file_put_contents($file_path_gr, $show['output']) === false) throw new Exception('Could not write file.');
                $actor_gr  = get_current_actor();
                $git_name  = $actor_gr['name'] ?? 'Wiki';
                $git_email = (AUTHENTICATION_ENABLED && !empty($_SESSION['user']['email'])) ? $_SESSION['user']['email'] : 'wiki@localhost';
                echo json_encode(['success' => true]);
                if (function_exists('fastcgi_finish_request')) fastcgi_finish_request();
                git_auto_commit($file_path_gr, $git_name, $git_email, 'Restore ' . basename($rel_gr) . ' to ' . substr($hash_gr, 0, 8));
                break;

            case 'commit_snapshot':
                $file_path_cs = sanitize_path($_POST['file']);
                $rel_cs       = ltrim(str_replace('..', '', $_POST['file']), '/');
                if (!file_exists($file_path_cs)) throw new Exception('File not found.');
                $actor_cs  = get_current_actor();
                $git_name  = $actor_cs['name'] ?? 'Wiki';
                $git_email = (AUTHENTICATION_ENABLED && !empty($_SESSION['user']['email'])) ? $_SESSION['user']['email'] : 'wiki@localhost';
                $msg_cs    = trim($_POST['message'] ?? '') ?: 'Snapshot: ' . basename($rel_cs);
                git_auto_commit($file_path_cs, $git_name, $git_email, $msg_cs);
                echo json_encode(['success' => true]);
                break;

            case 'toggle_sticky':
                $file_path = sanitize_path($_POST['file']);
                $msg_id    = (int)($_POST['id'] ?? 0);
                $chat_data = json_decode(file_get_contents($file_path), true);
                if ($chat_data === null) throw new Exception('Invalid chat file.');
                $idx = null;
                foreach ($chat_data['messages'] as $i => $msg) {
                    if ((int)$msg['id'] === $msg_id) { $idx = $i; break; }
                }
                if ($idx === null) throw new Exception('Message not found.');
                $current_uid  = AUTHENTICATION_ENABLED ? (int)($_SESSION['user']['uid'] ?? 0) : 0;
                $current_role = get_current_role();
                if ((int)($chat_data['messages'][$idx]['uid'] ?? -1) !== $current_uid && $current_role !== 'admin') {
                    throw new Exception('Permission denied.');
                }
                $chat_data['messages'][$idx]['sticky'] = !($chat_data['messages'][$idx]['sticky'] ?? false);
                wiki_chat_write($file_path, $chat_data);
                echo json_encode(['success' => true, 'data' => $chat_data]);
                break;

            case 'toggle_reaction':
                $allowed_reactions = ['👍','👎','❤️','😂','😮','🎉','🔥'];
                $file_path   = sanitize_path($_POST['file']);
                $msg_id      = (int)($_POST['id'] ?? 0);
                $emoji       = $_POST['emoji'] ?? '';
                if (!in_array($emoji, $allowed_reactions, true)) throw new Exception('Invalid emoji.');
                $current_uid = AUTHENTICATION_ENABLED ? (int)($_SESSION['user']['uid'] ?? 0) : 0;
                $chat_data   = json_decode(file_get_contents($file_path), true);
                if ($chat_data === null) throw new Exception('Invalid chat file.');
                $idx = null;
                foreach ($chat_data['messages'] as $i => $msg) {
                    if ((int)$msg['id'] === $msg_id) { $idx = $i; break; }
                }
                if ($idx === null) throw new Exception('Message not found.');
                if (!isset($chat_data['messages'][$idx]['reactions']) || !is_array($chat_data['messages'][$idx]['reactions'])) {
                    $chat_data['messages'][$idx]['reactions'] = (object)[];
                }
                $reactions = &$chat_data['messages'][$idx]['reactions'];
                $reactions = (array)$reactions;
                if (!isset($reactions[$emoji])) $reactions[$emoji] = [];
                $uid_pos = array_search($current_uid, $reactions[$emoji], true);
                if ($uid_pos !== false) {
                    array_splice($reactions[$emoji], $uid_pos, 1);
                } else {
                    $reactions[$emoji][] = $current_uid;
                }
                if (empty($reactions[$emoji])) unset($reactions[$emoji]);
                $chat_data['messages'][$idx]['reactions'] = empty($reactions) ? (object)[] : $reactions;
                wiki_chat_write($file_path, $chat_data);
                echo json_encode(['success' => true, 'data' => $chat_data]);
                break;

            case 'get_user_list':
                $users_file = WIKI_SYSTEM_DATA . 'users.json';
                if (!defined('WIKI_SYSTEM_DATA') || !file_exists($users_file)) {
                    echo json_encode(['success' => true, 'data' => []]);
                    break;
                }
                $user_list = wiki_public_user_list();
                echo json_encode(['success' => true, 'data' => $user_list, 'rev' => wiki_users_rev($user_list)]);
                break;

            case 'ai_token_usage':
                // /aiTokenUsage: tokens per AI user over the last seven days, beside the
                // limits. For the people who can start AI work — editors and admins; a reader
                // or an AI user gets a refusal. Names and numbers only, nothing secret.
                if (get_current_role() === 'reader' || !empty($ai_auth_user['is_ai'])) {
                    throw new Exception('Only editors and administrators can see AI token usage.');
                }
                $atu_users = file_exists(WIKI_SYSTEM_DATA . 'users.json')
                    ? (json_decode(file_get_contents(WIKI_SYSTEM_DATA . 'users.json'), true)['users'] ?? []) : [];
                echo json_encode(['success' => true, 'data' => wiki_ai_usage_report($atu_users, 7)]);
                break;

            case 'admin_ai_pause':
                // "Pause all AI users" (US-0027). POST paused=1|0 sets it; either way the
                // answer is the current state. The record says who paused and when, for the
                // banner; lifting it stamps `ai_resumed_at`, which keeps scheduled jobs from
                // catching up on the times they missed (run_ai_agent_jobs.php).
                if (isset($_POST['paused'])) {
                    $aip_on     = $_POST['paused'] === '1';
                    $aip_before = wiki_ai_paused();
                    if ($aip_on && !$aip_before) {
                        $aip_actor = get_current_actor();
                        if (!wiki_setting_set('ai_pause', ['at' => date('c'), 'by' => (string)($aip_actor['name'] ?? ''),
                                'by_uid' => $aip_actor['uid'] ?? null])) throw new Exception('Could not save the setting.');
                    } elseif (!$aip_on && $aip_before) {
                        if (!wiki_setting_set('ai_pause', null) || !wiki_setting_set('ai_resumed_at', date('c'))) {
                            throw new Exception('Could not save the setting.');
                        }
                    }
                    if ($aip_on !== (bool)$aip_before) {
                        wiki_audit_log('update', 'success', ['object' => 'ai_pause', 'object_type' => 'setting',
                            'change_type' => 'ai_pause', 'detail' => $aip_on ? 'paused' : 'resumed']);
                    }
                }
                echo json_encode(['success' => true, 'paused' => wiki_ai_paused()]);
                break;

            case 'admin_ai_usage_settings':
                // The wiki-wide daily token limit (0 = none), and today's total beside it.
                if (isset($_POST['limit'])) {
                    $aus_limit = max(0, (int)$_POST['limit']);
                    $aus_before = wiki_ai_daily_limit();
                    if (!wiki_setting_set('ai_daily_token_limit', $aus_limit)) throw new Exception('Could not save the setting.');
                    if ($aus_before !== $aus_limit) {
                        wiki_audit_log('update', 'success', ['object' => 'ai_daily_token_limit', 'object_type' => 'setting',
                            'change_type' => 'ai_daily_token_limit', 'detail' => $aus_before . ' -> ' . $aus_limit]);
                    }
                }
                echo json_encode(['success' => true, 'limit' => wiki_ai_daily_limit(), 'used_today' => wiki_ai_usage_used_today()]);
                break;

            case 'get_ai_users_overview':
                // Richer AI-user list for the /aiUsers chat command: model + the MCP
                // servers enabled for each. Non-secret only (no api_url / api_key / token).
                $aio_users_file = WIKI_SYSTEM_DATA . 'users.json';
                if (!defined('WIKI_SYSTEM_DATA') || !file_exists($aio_users_file)) {
                    echo json_encode(['success' => true, 'data' => []]);
                    break;
                }
                $aio_all   = json_decode(file_get_contents($aio_users_file), true)['users'] ?? [];
                $aio_srv   = _load_mcp_servers();
                $aio_names = [];
                foreach ($aio_srv as $s) { if (!empty($s['id'])) $aio_names[$s['id']] = $s['name'] ?? ''; }
                $aio_out = [];
                foreach ($aio_all as $u) {
                    if (empty($u['is_ai'])) continue;
                    $cfg = wiki_ai_effective_config($u);
                    $ids = $cfg['mcp_server_ids'] ?? [];
                    $servers = [];
                    foreach ((is_array($ids) ? $ids : []) as $id) {
                        if (isset($aio_names[$id]) && $aio_names[$id] !== '') $servers[] = $aio_names[$id];
                    }
                    $aio_out[] = [
                        'name'        => $u['name'] ?? '',
                        'disabled'    => wiki_ai_disabled($u),
                        'provider'    => $cfg['provider'] ?? '',
                        'model'       => $cfg['model'] ?? '',
                        'mcp_servers' => $servers,
                    ];
                }
                echo json_encode(['success' => true, 'data' => $aio_out]);
                break;

            case 'get_llm_providers':
                // Provider registry (id, label, default_url) for the Admin → AI form.
                echo json_encode(['success' => true, 'data' => array_map(fn($p) => [
                    'id'          => $p['id'],
                    'label'       => $p['label'],
                    'default_url' => $p['default_url'],
                ], llm_providers())]);
                break;

            case 'list_skills':
                // Non-admin, read-only: the skills that apply in this space (name and
                // description), for the /skill type-ahead in chat. Empty when the space
                // has skills switched off — offering a name that would only be refused is
                // worse than offering none.
                $ls_out = [];
                if (wiki_space_dir_skills($space_dir)) {
                    foreach (wiki_skills_list($space_dir) as $ls_s) {
                        $ls_out[] = ['name' => $ls_s['name'], 'description' => $ls_s['description']];
                    }
                }
                echo json_encode(['success' => true, 'data' => $ls_out]);
                break;

            case 'list_mcp_servers':
                // Non-admin, read-only: name + slug only (no url/token) — used by the
                // src: type-ahead in chat/Page Chat. Whether a given AI User can
                // actually use a server is still gated by its own mcp_server_ids.
                $mcp_list_out = array_map(fn($s) => [
                    'name'        => $s['name'] ?? '',
                    'slug'        => _mcp_slug($s['name'] ?? ''),
                    'wiki_native' => !empty($s['wiki_native']),
                ], _load_mcp_servers());
                echo json_encode(['success' => true, 'data' => array_values($mcp_list_out)]);
                break;

            case 'get_path_from_id':
                $id = $_GET['pageid'];
                $path = $indexer->getPath($id);
                if ($path) {
                    echo json_encode(['success' => true, 'path' => $path, 'id' => $id]);
                } else {
                    // Fallback: search all other accessible spaces so cross-space links work.
                    $_gpfi_allowed = AUTHENTICATION_ENABLED ? actor_spaces_filter(get_current_role(), $ai_auth_user) : null;
                    $found_path  = null;
                    $found_space = null;
                    foreach (scandir(PAGES_DIR) as $_sf) {
                        if ($_sf === '.' || $_sf === '..' || $_sf[0] === '.') continue;
                        if ($_gpfi_allowed !== null && !in_array($_sf, $_gpfi_allowed, true)) continue;
                        $candidate = PAGES_DIR . '/' . $_sf;
                        if (!is_dir($candidate) || rtrim($candidate, '/') === rtrim($space_dir, '/')) continue;
                        $other_idx = new PageIndexer($candidate);
                        $other_path = $other_idx->getPath($id);
                        if ($other_path) { $found_path = $other_path; $found_space = $_sf; break; }
                    }
                    if ($found_path) {
                        echo json_encode(['success' => true, 'path' => $found_path, 'id' => $id, 'space' => $found_space]);
                    } else {
                        throw new Exception('Page ID not found.');
                    }
                }
                break;
            
            case 'retarget_wikilinks':
                // After a page is renamed or moved, `[[Old name]]` elsewhere in the space no
                // longer resolves — a wikilink names its target instead of identifying it. This
                // finds those links and, only when apply=1, rewrites them.
                //
                // The one place wikilink source text is modified, and never without being asked:
                // the client calls this first with apply=0 to get a count for the confirmation.
                $rw_old = ltrim(str_replace('..', '', $_POST['old_path'] ?? $_GET['old_path'] ?? ''), '/');
                $rw_new = ltrim(str_replace('..', '', $_POST['new_path'] ?? $_GET['new_path'] ?? ''), '/');
                $rw_apply = !empty($_POST['apply']) || !empty($_GET['apply']);
                if ($rw_old === '' || $rw_new === '') throw new Exception('old_path and new_path are required.');

                $rw_pages = $indexer->getAllPages();
                $rw_files = [];
                $rw_total = 0;
                foreach ($rw_pages as $rw_id => $rw_data) {
                    $rw_rel = (string)($rw_data['path'] ?? '');
                    // Only Markdown bodies carry wikilinks; a .list or .chat is structured JSON
                    // and rewriting inside it would corrupt the file.
                    if ($rw_rel === '' || strtolower(pathinfo($rw_rel, PATHINFO_EXTENSION)) !== 'md') continue;
                    if ($rw_rel === $rw_new) continue;                 // the renamed page itself
                    $rw_abs = sanitize_path($rw_rel);
                    if (!is_file($rw_abs)) continue;
                    $rw_raw = file_get_contents($rw_abs);
                    if (strpos($rw_raw, '[[') === false) continue;     // cheap reject
                    // A generated page's links come from its template; fixing the template
                    // fixes them on the next render, and the page itself is not writable.
                    if (wiki_gen_page_generated($rw_abs) !== null) continue;
                    // Retarget the body and put the block back untouched: the wiki never
                    // rewrites somebody's front matter, not even to fix a link in it.
                    $rw_fm   = wiki_fm_split($rw_raw);
                    $rw_body = $rw_fm['body'];
                    [$rw_out, $rw_n] = wikilink_retarget($rw_body, $rw_old, $rw_new);
                    if ($rw_n === 0) continue;
                    $rw_out = wiki_fm_join($rw_fm['block'], $rw_out);
                    $rw_total += $rw_n;
                    $rw_files[] = ['id' => (string)$rw_id, 'path' => $rw_rel, 'links' => $rw_n];
                    if (!$rw_apply) continue;
                    if (file_put_contents($rw_abs, $rw_out) === false) continue;
                    // Same bookkeeping as a normal save, so the change is not invisible to the
                    // index, full-text search or the modified-by column.
                    $rw_actor = get_current_actor();
                    $indexer->updateModified($rw_rel, $rw_actor['uid'], $rw_actor['name']);
                    if ($search_idx) {
                        try { $search_idx->upsertPage(_sidx_space(), $rw_rel, $rw_out); } catch (\Throwable $_e) {}
                    }
                }
                echo json_encode([
                    'success' => true, 'applied' => $rw_apply,
                    'links'   => $rw_total, 'pages' => count($rw_files), 'files' => $rw_files,
                ]);
                break;

            case 'get_backlinks':
                $target_id = intval($_GET['pageid'] ?? 0);
                if (!$target_id) {
                    echo json_encode(['success' => true, 'backlinks' => []]);
                    break;
                }
                $pattern    = 'pageid=' . $target_id;
                $all_pages  = $indexer->getAllPages();
                $backlinks  = [];
                // A wikilink names its target rather than carrying its id, so the substring
                // search below cannot see one. Resolving every wikilink in a candidate page and
                // comparing ids is what makes an imported Obsidian vault show backlinks at all.
                $bl_resolve = wikilink_resolver($all_pages);
                foreach ($all_pages as $bl_id => $bl_data) {
                    if (!isset($bl_data['path'])) continue;
                    $bl_path = sanitize_path($bl_data['path']);
                    if (!file_exists($bl_path)) continue;
                    // Body only, so this agrees with the graph, which also reads
                    // through wiki_fm_body — a link declared in an `aliases:` list is
                    // metadata, and counting it here but not there is two answers.
                    $bl_body = wiki_fm_body(file_get_contents($bl_path));
                    if (strpos($bl_body, $pattern) !== false
                        || in_array((string)$target_id, wikilink_ids($bl_body, $bl_resolve), true)) {
                        $backlinks[] = [
                            'id'    => $bl_id,
                            'path'  => $bl_data['path'],
                            'title' => basename($bl_data['path'], '.' . pathinfo($bl_data['path'], PATHINFO_EXTENSION)),
                        ];
                    }
                }
                echo json_encode(['success' => true, 'backlinks' => $backlinks]);
                break;

            case 'get_graph':
                // Full knowledge graph for the current space: page + folder
                // nodes, and reference / containment / affinity edges.
                // Optional focus scoping: ?root=<pageid>&hops=<n> filters to the
                // neighbourhood of one page (used by the per-page focus view).
                $graph = new WikiGraph($space_dir, $indexer);
                $full  = $graph->build();
                $root  = (string)($_GET['root'] ?? '');
                $hops  = max(1, min(4, intval($_GET['hops'] ?? 2)));
                if ($root !== '') {
                    $related = $graph->related($root, $hops);
                    $keep    = [$root => true];
                    foreach ($related as $r) $keep[$r['id']] = true;
                    // Keep folder/other nodes that sit on a kept edge too.
                    foreach ($full['edges'] as $e) {
                        if (isset($keep[$e['source']]) || isset($keep[$e['target']])) {
                            $keep[$e['source']] = true;
                            $keep[$e['target']] = true;
                        }
                    }
                    $full['nodes'] = array_values(array_filter($full['nodes'], fn($n) => isset($keep[$n['id']])));
                    $full['edges'] = array_values(array_filter($full['edges'], fn($e) => isset($keep[$e['source']]) && isset($keep[$e['target']])));
                }
                echo json_encode(['success' => true, 'root' => $root, 'nodes' => $full['nodes'], 'edges' => $full['edges']]);
                break;

            case 'get_related':
                // Related pages for one page, nearest first (see-also / MCP).
                $rel_root = (string)($_GET['pageid'] ?? '');
                $rel_hops = max(1, min(4, intval($_GET['hops'] ?? 1)));
                if ($rel_root === '') { echo json_encode(['success' => true, 'related' => []]); break; }
                $rel_graph = new WikiGraph($space_dir, $indexer);
                echo json_encode(['success' => true, 'related' => $rel_graph->related($rel_root, $rel_hops)]);
                break;

            case 'content_health':
                // Broken links, stale and empty pages in the current Space (see
                // content_health.php). Read-only, so it is in neither guard list: a reader may
                // see it, they simply have no button for it — the report only names pages they
                // can already read. Links into another Space are checked against the same
                // allowlist the ?space= gate used, so nothing is said about a Space they cannot see.
                $ch_allowed = AUTHENTICATION_ENABLED ? actor_spaces_filter(get_current_role(), $ai_auth_user) : null;
                $ch_report  = wiki_content_health($space_dir, $indexer, $ch_allowed, [
                    'stale_days' => intval($_GET['stale_days'] ?? WIKI_HEALTH_STALE_DAYS),
                ]);
                echo json_encode(['success' => true] + $ch_report);
                break;

            case 'get_pages_by_tag':
                $tag = $_GET['tag'] ?? '';
                $_gpt_all = !empty($_GET['all_spaces']);
                // A term includes everything below it: `Finance` finds `Finance/Budget`.
                $_gpt_hit = function ($tags) use ($tag): bool {
                    foreach ((array)$tags as $t) if (wiki_tax_under((string)$t, (string)$tag)) return true;
                    return false;
                };

                // Helper: extract header + preview lines from page content.
                $extract_preview = function(string $content): array {
                    // Front matter is not a preview. Unconditional: no content type other
                    // than Markdown opens with a `---` block, so there is nothing to gate.
                    $lines   = explode("\n", wiki_fm_body($content));
                    $header  = '';
                    $preview = [];
                    foreach ($lines as $line) {
                        if ($header === '' && substr(trim($line), 0, 1) === '#') {
                            $header = trim($line);
                        } elseif ($header !== '' && count($preview) < 3 && trim($line) !== '') {
                            $preview[] = trim($line);
                        }
                    }
                    return [$header, implode(' ', $preview)];
                };

                if (!$_gpt_all) {
                    // Current space only.
                    $results = [];
                    foreach ($indexer->getAllPages() as $id => $data) {
                        if (!isset($data['tags']) || !$_gpt_hit($data['tags'])) continue;
                        $abs = sanitize_path($data['path']);
                        if (!file_exists($abs)) continue;
                        [$hdr, $prv] = $extract_preview(file_get_contents($abs));
                        $results[] = array_merge(['id' => $id, 'path' => $data['path'], 'header' => $hdr, 'preview' => $prv], page_meta($data));
                    }
                    echo json_encode(['success' => true, 'data' => $results]);
                } else {
                    // All accessible spaces.
                    $_gpt_spaces = [];
                    foreach (scandir(PAGES_DIR) as $_sf) {
                        if ($_sf === '.' || $_sf === '..' || $_sf[0] === '.') continue;
                        if (is_dir(rtrim(PAGES_DIR, '/') . '/' . $_sf)) $_gpt_spaces[] = $_sf;
                    }
                    if (AUTHENTICATION_ENABLED) {
                        $_gpt_allowed = actor_spaces_filter(get_current_role(), $ai_auth_user);
                        if ($_gpt_allowed !== null) {
                            $_gpt_spaces = array_values(array_filter($_gpt_spaces, fn($s) => in_array($s, $_gpt_allowed, true)));
                        }
                    }
                    $results = [];
                    foreach ($_gpt_spaces as $_gpt_sp) {
                        $_gpt_dir = rtrim(PAGES_DIR, '/') . '/' . $_gpt_sp;
                        if (!file_exists($_gpt_dir . '/index.json')) continue;
                        $_gpt_idx = new PageIndexer($_gpt_dir);
                        foreach ($_gpt_idx->getAllPages() as $id => $data) {
                            if (!isset($data['tags']) || !$_gpt_hit($data['tags'])) continue;
                            $abs = rtrim($_gpt_dir, '/') . '/' . ltrim($data['path'], '/');
                            if (!file_exists($abs)) continue;
                            [$hdr, $prv] = $extract_preview(file_get_contents($abs));
                            $results[] = array_merge(['id' => $id, 'path' => $data['path'], 'space' => $_gpt_sp, 'header' => $hdr, 'preview' => $prv], page_meta($data));
                        }
                    }
                    echo json_encode(['success' => true, 'data' => $results, 'cross_space' => true]);
                }
                break;

            case 'search':
                $query = trim($_GET['query'] ?? '');
                if (empty($query)) {
                    echo json_encode(['success' => true, 'data' => []]);
                    break;
                }

                if ($search_idx !== null) {
                    // ── SQLite FTS5 path ──────────────────────────────────────
                    $all_spaces_req = !empty($_GET['all_spaces']);

                    // Determine which spaces the user may access.
                    $allowed_spaces = AUTHENTICATION_ENABLED ? actor_spaces_filter(get_current_role(), $ai_auth_user) : null;

                    if (!$all_spaces_req) {
                        // Single-space mode: restrict to the current space.
                        $cur_sp = _sidx_space();
                        $fts_rows = $search_idx->search($query, [$cur_sp], false);
                    } else {
                        $fts_rows = $search_idx->search($query, $allowed_spaces, true);
                    }

                    // Hydrate results with metadata from each space's index.json.
                    $space_indexers = []; // lazy cache
                    $results = [];
                    foreach ($fts_rows as $row) {
                        if (wiki_is_template_path($row['path']) || wiki_is_memory_path($row['path']) || wiki_is_skill_path($row['path'])) continue;
                        $sp = $row['space'];
                        if (!isset($space_indexers[$sp])) {
                            $sp_dir = rtrim(PAGES_DIR, '/') . '/' . $sp;
                            if (!is_dir($sp_dir)) continue;
                            $space_indexers[$sp] = new PageIndexer($sp_dir);
                        }
                        $idx   = $space_indexers[$sp];
                        $pg_id = $idx->getId($row['path']);
                        if (!$pg_id) continue;
                        $data  = $idx->getAllPages()[$pg_id] ?? null;
                        if (!$data) continue;

                        $preview = $row['snippet'] !== '…' ? $row['snippet'] : ($row['preview'] ?? '');
                        $results[] = array_merge([
                            'id'      => $pg_id,
                            'path'    => $row['path'],
                            'space'   => $sp,
                            'header'  => $row['title'],
                            'preview' => $preview,
                        ], page_meta($data));
                    }
                    echo json_encode([
                        'success'     => true,
                        'data'        => $results,
                        'engine'      => 'sqlite',
                        'cross_space' => $all_spaces_req,
                    ]);
                } else {
                    // ── Basic (per-file stripos) path ─────────────────────────
                    $all_pages = $indexer->getAllPages();
                    $results = [];
                    foreach ($all_pages as $id => $data) {
                        if (!isset($data['path']) || pathinfo($data['path'], PATHINFO_EXTENSION) !== 'md') {
                            continue;
                        }
                        if (wiki_is_template_path($data['path']) || wiki_is_memory_path($data['path']) || wiki_is_skill_path($data['path'])) continue;
                        $full_path = sanitize_path($data['path']);
                        if (!file_exists($full_path)) continue;
                        // Body only, or every page matches "status" and the snippet
                        // for a real hit near the top of a page is a block of YAML — and an
                        // HTML page's text, not its markup (wiki_fm_search_text).
                        $content = wiki_fm_search_text(file_get_contents($full_path));

                        $content_pos = stripos($content, $query);
                        $path_pos    = stripos($data['path'], $query);

                        if ($content_pos !== false || $path_pos !== false) {
                            $lines  = explode("\n", $content);
                            $header = '';
                            foreach ($lines as $line) {
                                if (substr(trim($line), 0, 1) === '#') { $header = trim($line); break; }
                            }

                            $preview = '';
                            if ($content_pos !== false) {
                                $start   = max(0, $content_pos - 50);
                                $length  = strlen($query) + 100;
                                $snippet = htmlspecialchars(substr($content, $start, $length));
                                $preview = '...' . preg_replace(
                                    '/' . preg_quote($query, '/') . '/i',
                                    '<mark>$0</mark>', $snippet
                                ) . '...';
                            } else {
                                $pl = [];
                                foreach ($lines as $line) {
                                    if (!empty($header) && count($pl) < 2 && trim($line) !== '') {
                                        $pl[] = trim($line);
                                    }
                                }
                                $preview = htmlspecialchars(implode(' ', $pl));
                            }

                            $results[] = array_merge([
                                'id'      => $id,
                                'path'    => $data['path'],
                                'header'  => $header,
                                'preview' => $preview,
                            ], page_meta($data));
                        }
                    }
                    echo json_encode(['success' => true, 'data' => $results]);
                }
                break;

            case 'advanced_search':
                // Deterministic advanced search powering .search content files.
                // Compact query language (see parse_search_query): free text +
                // tag:<v> + updated:<Nd> + src:<slug>. No LLM.
                $adv_raw    = trim($_REQUEST['q'] ?? '');
                $adv_parsed = parse_search_query($adv_raw);
                if ($adv_parsed['src'] === null && $adv_parsed['text'] === '' && !$adv_parsed['filters']) {
                    echo json_encode(['success' => false, 'message' => 'Empty query. Enter text, tag:<name>, updated:<days>, or src:<source>.']);
                    break;
                }

                // ── MCP source path ─────────────────────────────────────────
                if ($adv_parsed['src'] !== null) {
                    if (get_current_role() === 'reader') {
                        echo json_encode(['success' => false, 'message' => 'Searching MCP sources requires editor access.']);
                        break;
                    }
                    $adv_srv = null;
                    foreach (_load_mcp_servers() as $_asrv) {
                        if (_mcp_slug($_asrv['name'] ?? '') === $adv_parsed['src']) { $adv_srv = $_asrv; break; }
                    }
                    if (!$adv_srv) {
                        echo json_encode(['success' => false, 'message' => "Unknown MCP source '{$adv_parsed['src']}'."]);
                        break;
                    }
                    $adv_native = !empty($adv_srv['wiki_native']);

                    // Structured filters only work against an Astucia Wiki source.
                    if ($adv_parsed['filters'] && !$adv_native) {
                        echo json_encode(['success' => false, 'message' => "The MCP source \"{$adv_srv['name']}\" doesn't support tag: or updated: filters. Remove them, or mark the server as an Astucia Wiki in Admin → AI → MCP Servers."]);
                        break;
                    }

                    if ($adv_native) {
                        // Speak our own dialect: call wiki_search_pages directly.
                        $adv_args = [];
                        if ($adv_parsed['text'] !== '') $adv_args['query'] = $adv_parsed['text'];
                        if ($adv_parsed['days'] > 0)     $adv_args['updated_within_days'] = $adv_parsed['days'];
                        if ($adv_parsed['tags'])         $adv_args['tags'] = $adv_parsed['tags'];
                        $adv_txt = _mcp_call_tool($adv_srv, 'wiki_search_pages', $adv_args);
                        if (str_starts_with($adv_txt, 'Error:')) {
                            echo json_encode(['success' => false, 'message' => $adv_txt]);
                            break;
                        }
                        $adv_rows = json_decode($adv_txt, true);
                        if (is_array($adv_rows)) {
                            echo json_encode(['success' => true, 'mode' => 'wiki', 'source' => $adv_srv['name'], 'data' => $adv_rows]);
                        } else {
                            echo json_encode(['success' => true, 'mode' => 'text', 'source' => $adv_srv['name'], 'text' => $adv_txt]);
                        }
                        break;
                    }

                    // Generic MCP: text-only against a search-like tool.
                    // Hybrid tool selection — use the server's configured search
                    // tool if set, else a name heuristic (exact "search" wins,
                    // then any name matching search/find/query/lookup/retrieve).
                    $adv_tools    = _mcp_fetch_tools($adv_srv);
                    $adv_cfg_tool = trim($adv_srv['search_tool'] ?? '');
                    $adv_cfg_arg  = trim($adv_srv['search_arg'] ?? '');
                    $adv_tool     = null;
                    if ($adv_cfg_tool !== '') {
                        foreach ($adv_tools as $_at) {
                            if (strcasecmp($_at['name'], $adv_cfg_tool) === 0) { $adv_tool = $_at; break; }
                        }
                        if (!$adv_tool) {
                            echo json_encode(['success' => false, 'message' => "Configured search tool \"{$adv_cfg_tool}\" not found on \"{$adv_srv['name']}\"."]);
                            break;
                        }
                    } else {
                        foreach ($adv_tools as $_at) {
                            if (strcasecmp($_at['name'], 'search') === 0) { $adv_tool = $_at; break; }
                        }
                        if (!$adv_tool) {
                            foreach ($adv_tools as $_at) {
                                if (preg_match('/search|find|query|lookup|retrieve/i', $_at['name'])) { $adv_tool = $_at; break; }
                            }
                        }
                        if (!$adv_tool) {
                            echo json_encode(['success' => false, 'message' => "No search tool found on \"{$adv_srv['name']}\". Set one under this server in Admin → AI → MCP Servers."]);
                            break;
                        }
                    }
                    // Pick the argument to receive the text: configured arg wins,
                    // else "query", else the tool's first property.
                    $adv_props = $adv_tool['params']['properties'] ?? [];
                    if (is_object($adv_props)) $adv_props = (array)$adv_props;
                    $adv_argname = $adv_cfg_arg !== '' ? $adv_cfg_arg
                        : (isset($adv_props['query']) ? 'query' : (array_key_first($adv_props) ?: 'query'));
                    $adv_txt = _mcp_call_tool($adv_srv, $adv_tool['name'], [$adv_argname => $adv_parsed['text']]);
                    echo json_encode([
                        'success' => !str_starts_with($adv_txt, 'Error:'),
                        'mode'    => 'text',
                        'source'  => $adv_srv['name'],
                        'tool'    => $adv_tool['name'],
                        'text'    => $adv_txt,
                        'message' => str_starts_with($adv_txt, 'Error:') ? $adv_txt : null,
                    ]);
                    break;
                }

                // ── Current wiki path ───────────────────────────────────────
                $adv_data = wiki_search_pages($adv_parsed['text'], $indexer, $space_dir, $adv_parsed['days'], $adv_parsed['tags'], $adv_parsed['fields']);
                echo json_encode(['success' => true, 'mode' => 'wiki', 'source' => _sidx_space(), 'data' => $adv_data]);
                break;

            case 'advanced_search_read':
                // Fetch a single remote page from a wiki-native MCP source (for the
                // Advanced Search result lightbox). Editor+, like remote searching.
                if (get_current_role() === 'reader') {
                    echo json_encode(['success' => false, 'message' => 'Reading remote pages requires editor access.']);
                    break;
                }
                $asr_slug  = strtolower(trim($_REQUEST['src'] ?? ''));
                $asr_path  = ltrim(str_replace('..', '', $_REQUEST['path'] ?? ''), '/');
                $asr_space = trim($_REQUEST['remote_space'] ?? '');
                if ($asr_path === '') {
                    echo json_encode(['success' => false, 'message' => 'Missing page path.']);
                    break;
                }
                $asr_srv = null;
                foreach (_load_mcp_servers() as $_rs) {
                    if (_mcp_slug($_rs['name'] ?? '') === $asr_slug) { $asr_srv = $_rs; break; }
                }
                if (!$asr_srv) {
                    echo json_encode(['success' => false, 'message' => "Unknown MCP source '{$asr_slug}'."]);
                    break;
                }
                if (empty($asr_srv['wiki_native'])) {
                    echo json_encode(['success' => false, 'message' => "\"{$asr_srv['name']}\" is not an Astucia Wiki source."]);
                    break;
                }
                $asr_txt = _mcp_call_tool($asr_srv, 'wiki_read_page', ['path' => $asr_path], $asr_space);
                if (str_starts_with($asr_txt, 'Error:')) {
                    echo json_encode(['success' => false, 'message' => $asr_txt]);
                    break;
                }
                echo json_encode(['success' => true, 'content' => $asr_txt, 'path' => $asr_path, 'source' => $asr_srv['name']]);
                break;

            case 'mcp_list_tools':
                // Editor+ MCP Tool Explorer: list a server's tools with schemas.
                if (get_current_role() === 'reader') {
                    echo json_encode(['success' => false, 'message' => 'MCP Tool Explorer requires editor access.']);
                    break;
                }
                $mlt_slug = strtolower(trim($_REQUEST['source'] ?? ''));
                $mlt_srv  = null;
                foreach (_load_mcp_servers() as $_ms) {
                    if (_mcp_slug($_ms['name'] ?? '') === $mlt_slug) { $mlt_srv = $_ms; break; }
                }
                if (!$mlt_srv) { echo json_encode(['success' => false, 'message' => 'Unknown MCP source.']); break; }
                echo json_encode(['success' => true, 'source' => $mlt_srv['name'], 'tools' => _mcp_fetch_tools($mlt_srv)]);
                break;

            case 'mcp_invoke_tool':
                // Editor+ MCP Tool Explorer: call one tool with JSON arguments.
                if (get_current_role() === 'reader') {
                    echo json_encode(['success' => false, 'message' => 'MCP Tool Explorer requires editor access.']);
                    break;
                }
                $mit_slug = strtolower(trim($_POST['source'] ?? ''));
                $mit_tool = trim($_POST['tool'] ?? '');
                $mit_args = json_decode($_POST['arguments'] ?? '{}', true);
                if (!is_array($mit_args)) $mit_args = [];
                if (!$mit_tool) { echo json_encode(['success' => false, 'message' => 'Tool name is required.']); break; }
                $mit_srv = null;
                foreach (_load_mcp_servers() as $_ms) {
                    if (_mcp_slug($_ms['name'] ?? '') === $mit_slug) { $mit_srv = $_ms; break; }
                }
                if (!$mit_srv) { echo json_encode(['success' => false, 'message' => 'Unknown MCP source.']); break; }
                $mit_txt = _mcp_call_tool($mit_srv, $mit_tool, $mit_args);
                echo json_encode([
                    'success' => !str_starts_with($mit_txt, 'Error:'),
                    'text'    => $mit_txt,
                    'message' => str_starts_with($mit_txt, 'Error:') ? $mit_txt : null,
                ]);
                break;

            case 'get_mentions':
                // Every space the user can read, pages and chat threads alike — see
                // mentions.php for what counts and how "new" is decided.
                $mention_name = trim($_GET['name'] ?? '');
                $mention_uid  = (int)($_GET['uid'] ?? 0);
                $mn_since     = wiki_mentions_since($mention_uid);
                $mn_allowed   = AUTHENTICATION_ENABLED
                    ? actor_spaces_filter(get_current_role(), $ai_auth_user) : null;
                echo json_encode([
                    'success' => true,
                    'data'    => wiki_scan_mentions($mention_name, $mention_uid, $mn_allowed, $mn_since),
                    'cutoff_days' => (int)wiki_setting('mention_retention_days', WIKI_MENTION_DAYS_DEFAULT),
                    'since'   => $mn_since,
                ]);
                break;

            case 'realtime_ticket': {
                // A subscriber ticket for whoever is asking. The response says whether
                // realtime is available at all, so the client can decide between
                // subscribing and staying on its poller without a second round trip.
                if (!wiki_realtime_enabled()) {
                    echo json_encode(['success' => true, 'enabled' => false]);
                    break;
                }
                $rt_role    = AUTHENTICATION_ENABLED ? get_current_role() : 'admin';
                $rt_allowed = AUTHENTICATION_ENABLED
                    ? actor_spaces_filter($rt_role, $ai_auth_user) : null;
                $rt_actor   = get_current_actor();
                $rt_uid     = (int)($rt_actor['uid'] ?? 0);
                $rt_token   = wiki_realtime_subscribe_token($rt_allowed, $rt_uid);

                // A browser gets the ticket in a cookie the hub reads for itself: a query
                // parameter would put a bearer credential into every access log and
                // Referer — and since Mercure 1.0 there is no query parameter to put it in,
                // so a token client has to send the value as a bearer header. It has no
                // cookie jar either way, which is why only it is told the value.
                //
                // The name has to be the one the hub's `cookie_name` directive configures;
                // see wiki_realtime_cookie_name() for why it is not 1.0's `__Secure-` default.
                if (!$ai_auth_user) {
                    setcookie(wiki_realtime_cookie_name(), $rt_token, [
                        'expires'  => time() + wiki_realtime_ticket_ttl(),
                        'path'     => wiki_realtime_public_url(),
                        'secure'   => !empty($_SERVER['HTTPS']),
                        'httponly' => true,
                        'samesite' => 'Strict',
                    ]);
                }
                echo json_encode([
                    'success'  => true,
                    'enabled'  => true,
                    'url'      => wiki_realtime_public_url(),
                    'uid'      => $rt_uid,
                    'ttl'      => wiki_realtime_ticket_ttl(),
                    // Only a token client needs the value; a browser already has the cookie
                    // and handing the same credential to JavaScript would put it in reach
                    // of any XSS on the page.
                    'token'    => $ai_auth_user ? $rt_token : null,
                ]);
                break;
            }

            case 'get_mention_count':
                // The sidebar badge. Runs on every page load, so it takes the cheap
                // path: index.json timestamps rule out untouched files before any of
                // them is opened.
                $mc_name    = trim($_GET['name'] ?? '');
                $mc_uid     = (int)($_GET['uid'] ?? 0);
                $mc_since   = wiki_mentions_since($mc_uid);
                $mc_allowed = AUTHENTICATION_ENABLED
                    ? actor_spaces_filter(get_current_role(), $ai_auth_user) : null;
                // Without a marker every mention would read as new, which on an
                // established wiki is a badge nobody can clear.
                $mc_rows = $mc_since > 0
                    ? wiki_scan_mentions($mc_name, $mc_uid, $mc_allowed, $mc_since, true) : [];
                // The newest one rides along so a client polling this can say where the
                // mention is, not just that the number went up. Rows are sorted newest
                // first, and the scan has already read it — no extra work.
                $mc_latest = null;
                if ($mc_rows) {
                    $mc_top = $mc_rows[0];
                    $mc_latest = [
                        'id'     => $mc_top['id'],
                        'space'  => $mc_top['space'],
                        'path'   => $mc_top['path'],
                        // The row keeps the raw heading line for the results list; a
                        // toast wants the title, not "# Q3 Report".
                        'header' => ltrim($mc_top['header'], "# \t"),
                    ];
                }
                echo json_encode([
                    'success' => true,
                    'count'   => count($mc_rows),
                    'since'   => $mc_since,
                    'latest'  => $mc_latest,
                ]);
                break;

            case 'mark_mentions_seen':
                // Not an $edit_action: this is the reader's own state, not content, and
                // a reader has mentions too.
                $ms_uid = (int)($_POST['uid'] ?? 0);
                $ms_me  = (int)(get_current_actor()['uid'] ?? 0);
                if ($ms_uid <= 0 || ($ms_me > 0 && $ms_uid !== $ms_me)) {
                    throw new Exception('Can only mark your own mentions as seen.');
                }
                // One second back, deliberately. Index stamps come from filemtime, which
                // has 1-second resolution, so a mention written in the same second as
                // this click would compare equal to the marker and be skipped for good.
                // Erring one second early can only re-show something already read — and
                // that clears the next time the panel is opened; erring late loses a
                // mention silently and forever.
                wiki_user_set_stamp($ms_uid, 'mentionsSeenAt', time() - 1);
                echo json_encode(['success' => true, 'count' => 0]);
                break;

            case 'get_my_comments':
                // Pages where the current user authored a {user_comment} tag
                $comment_uid = (int)($_GET['uid'] ?? 0);
                if ($comment_uid === 0) {
                    echo json_encode(['success' => true, 'data' => []]);
                    break;
                }
                $needle    = '{user_comment:' . $comment_uid . ':';
                $all_pages = $indexer->getAllPages();
                $results   = [];
                foreach ($all_pages as $id => $data) {
                    if (!isset($data['path']) || pathinfo($data['path'], PATHINFO_EXTENSION) !== 'md') continue;
                    $full_path = sanitize_path($data['path']);
                    if (!file_exists($full_path)) continue;
                    $content = wiki_fm_body(file_get_contents($full_path));
                    if (strpos($content, $needle) === false) continue;
                    $lines = explode("\n", $content);
                    $header = '';
                    foreach ($lines as $line) {
                        if (substr(trim($line), 0, 1) === '#' && substr(trim($line), 0, 2) !== '#{') { $header = trim($line); break; }
                    }
                    // Decode the first comment by this user to use as preview
                    $preview = '';
                    if (preg_match('/\{user_comment:' . $comment_uid . ':([A-Za-z0-9+\/=]*)/', $content, $m)) {
                        $decoded = base64_decode($m[1]);
                        if ($decoded !== false) $preview = htmlspecialchars(mb_substr($decoded, 0, 120));
                    }
                    $results[] = array_merge([
                        'id' => $id, 'path' => $data['path'], 'header' => $header, 'preview' => $preview,
                    ], page_meta($data));
                }
                echo json_encode(['success' => true, 'data' => $results]);
                break;

            case 'update_tags':
                $id = $_POST['id'];
                $tags = json_decode($_POST['tags'], true);
                if (!is_array($tags)) throw new Exception('Tags must be a list.');
                // The taxonomy may respell a tag or refuse one, so the stored list is
                // returned for the client to show. A refusal is an answer, not a fault.
                try {
                    $_ut_ok = $indexer->updateTags($id, $tags);
                } catch (WikiTaxonomyException $e) {
                    wiki_audit_finish($_audit, 'failure', $e->getMessage(), null, $_audit_space);
                    echo json_encode(['success' => false, 'refused' => true, 'message' => $e->getMessage(),
                                      'tags' => $indexer->getTags($id)]);
                    exit;
                }
                if ($_ut_ok) {
                    $_ut_out = ['success' => true, 'message' => 'Tags updated.', 'tags' => $indexer->getTags($id)];
                    // With front-matter sync on, the file changed too: hand back its size
                    // (mtime is kept) and block, or the open-page watcher reloads the page
                    // under the author and the Metadata panel describes the old block.
                    $_ut_path = (string)($indexer->getPath($id) ?? '');
                    if (strtolower(pathinfo($_ut_path, PATHINFO_EXTENSION)) === 'md') {
                        $_ut_abs = sanitize_path($_ut_path);
                        clearstatcache(true, $_ut_abs);
                        if (is_file($_ut_abs)) {
                            $_ut_raw = (string)file_get_contents($_ut_abs);
                            $_ut_out += ['size' => strlen($_ut_raw), 'lastUpdated' => filemtime($_ut_abs),
                                         'frontmatter' => wiki_fm_ordered(wiki_fm_split($_ut_raw)['meta']) ?: null,
                                         'frontmatter_nested' => wiki_fm_nested_keys($_ut_raw) ?: null,
                                         'frontmatter_managed' => wiki_fm_managed_keys($space_dir) ?: null];
                        }
                    }
                    echo json_encode($_ut_out);
                } else {
                    throw new Exception('Could not update tags.');
                }
                break;

            case 'save':
                $file_path  = sanitize_path($_GET['file']);
                $rel_save   = ltrim(str_replace('..', '', $_GET['file']), '/');
                $ext_save   = pathinfo($rel_save, PATHINFO_EXTENSION);
                $content    = file_get_contents('php://input');
                $fm_body_changed = true;
                // Refuse a write over a change the writer never saw. An editor sends the
                // `rev` its `get` returned as `base`; if the page has moved on since —
                // another person, an AI user, a workflow, an rsync — the save answers 409
                // with what is on disk now and writes nothing. No `base` keeps the old
                // last-write-wins behaviour, which is what every non-editor caller (AI
                // tools, MCP, saved searches) relies on; `force=1` is the dialog's
                // deliberate "overwrite anyway".
                //
                // The lock spans compare *and* write, or two saves from the same base
                // would both pass the check and the second would still win silently.
                // Every save takes it, not only checked ones, so a check never runs
                // while another save is half-written. Advisory, on the file itself:
                // nothing to clean up, and the inode survives file_put_contents.
                $save_base = (string)($_GET['base'] ?? '');
                $save_lock = is_file($file_path) ? @fopen($file_path, 'r') : false;
                if ($save_lock) flock($save_lock, LOCK_EX);
                if ($save_base !== '' && empty($_GET['force']) && $save_lock) {
                    $cur_raw = (string)file_get_contents($file_path);
                    $cur_rev = wiki_content_rev($ext_save, $cur_raw);
                    if (!hash_equals($cur_rev, $save_base)) {
                        clearstatcache(true, $file_path);
                        $cur_mtime = (int)filemtime($file_path);
                        // Who changed it, when the index can vouch for that. A write made
                        // outside the wiki (an editor, a git pull) leaves the index's
                        // `updated` older than the file, and naming the last wiki author
                        // for it would blame the wrong person.
                        $cur_entry = $indexer->getAllPages()[$indexer->getId($rel_save)] ?? null;
                        $cur_by    = ($cur_entry && (int)($cur_entry['updated'] ?? 0) >= $cur_mtime - 1)
                            ? ($cur_entry['updatedBy']['name'] ?? null) : null;
                        flock($save_lock, LOCK_UN);
                        fclose($save_lock);
                        wiki_audit_finish($_audit, 'failure', 'conflict', null, $_audit_space);
                        $_audit = null;
                        http_response_code(409);
                        echo json_encode([
                            'success'     => false,
                            'conflict'    => true,
                            'message'     => 'This page was changed by someone else since you opened it.',
                            // What the editor would have been handed by `get` — the body
                            // for Markdown — so the client can diff like against like.
                            'data'        => $ext_save === 'md' ? wiki_fm_body($cur_raw) : $cur_raw,
                            'rev'         => $cur_rev,
                            'lastUpdated' => $cur_mtime,
                            'size'        => strlen($cur_raw),
                            'modifiedBy'  => $cur_by,
                        ]);
                        break;
                    }
                }
                if ($ext_save === 'md') {
                    // The editor is handed the body without its front matter, so the save
                    // comes back without it too. Re-attach what the file already had, or
                    // editing a page would silently delete its metadata. Byte-for-byte,
                    // so the block never appears in the diff and costs no extra commit.
                    $fm_prev_raw = is_file($file_path) ? (string)file_get_contents($file_path) : '';
                    $content = wiki_fm_preserve($file_path, $content);
                    // Did the *body* change? Only this request can answer that, and
                    // automatic stamping needs the answer: without it, opening a page and
                    // saving it untouched produces a commit whose entire diff is a new
                    // `updated:` line. Compared body-to-body, since the block differing is
                    // exactly what stamping is about to do.
                    $fm_body_changed = $fm_prev_raw === ''
                        || wiki_fm_body($fm_prev_raw) !== wiki_fm_body($content);
                }
                // A skill's SKILL.md is checked before it is written: an invalid one silently
                // drops out of every AI's listing, so the author hears about it now, with
                // their draft still in the editor, rather than never.
                if ($ext_save === 'md' && ($sk_folder = wiki_skill_file_folder_abs($file_path)) !== null) {
                    $sk_errs = wiki_skill_validate($content, $sk_folder);
                    if ($sk_errs) throw new Exception('This skill was not saved: ' . implode(' ', array_column($sk_errs, 'message')));
                }
                if ($ext_save === 'json') {
                    // Data pages must stay well-formed; validate and normalise before writing
                    // (text-mode edits can produce invalid JSON — the grid/tree modes can't).
                    $decoded_save = json_decode($content, true);
                    if ($decoded_save === null && strtolower(trim($content)) !== 'null') {
                        throw new Exception('Invalid JSON: ' . json_last_error_msg());
                    }
                    $content = json_encode($decoded_save, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);
                }
                // A list's Comments are stamped here, not by the writer: a new comment's id,
                // author and time come from the server, and an existing one may not change or
                // be removed by anyone but its author or an administrator (lists.php). Against
                // the file on disk, read under the save's lock.
                $list_stamped = false;
                $list_bad = null;
                if ($ext_save === 'list') {
                    $ls_actor = get_current_actor();
                    $ls_admin = !AUTHENTICATION_ENABLED || get_current_role() === 'admin';
                    $ls = wiki_list_comments_stamp($content, is_file($file_path) ? (string)file_get_contents($file_path) : null,
                                                   ['uid' => (int)($ls_actor['uid'] ?? 0), 'name' => (string)($ls_actor['name'] ?? '')], $ls_admin);
                    if (isset($ls['error'])) {
                        $list_bad = $ls['error'];
                    } else {
                        $content = $ls['content'];
                        $list_stamped = $ls['stamped'];
                        // Track changes (a list's `track_changes`): who created and last changed
                        // each item, by the server against the disk, like the comments above.
                        $lt = wiki_list_track_stamp($content, is_file($file_path) ? (string)file_get_contents($file_path) : null,
                                                    ['uid' => (int)($ls_actor['uid'] ?? 0), 'name' => (string)($ls_actor['name'] ?? '')]);
                        $content = $lt['content'];
                        $list_stamped = $list_stamped || $lt['stamped'];
                    }
                }
                // A list's groups of fields have a shape everything that reads the list relies
                // on (lists.php). A save that breaks it is refused — never "fixed" — with the
                // item and field named, so the writer can see what to correct.
                // A value a Choice bound to a taxonomy folder gains must be an item of that
                // folder (lists.php, taxonomy_lists.php) — values it already held pass.
                if ($ext_save === 'list' && $list_bad === null) {
                    $list_bad = wiki_list_taxonomy_check($content, is_file($file_path) ? (string)file_get_contents($file_path) : null);
                }
                if ($ext_save === 'list' && ($list_bad !== null || ($list_bad = wiki_list_check($content)) !== null)) {
                    if ($save_lock) { flock($save_lock, LOCK_UN); fclose($save_lock); $save_lock = false; }
                    wiki_audit_finish($_audit, 'failure', 'invalid list: ' . $list_bad['code'], null, $_audit_space);
                    $_audit = null;
                    http_response_code(422);
                    echo json_encode(['success' => false, 'list_invalid' => $list_bad,
                                      'message' => wiki_list_check_message($list_bad)]);
                    break;
                }
                if (file_put_contents($file_path, $content) !== false) {
                    $actor = get_current_actor();
                    $indexer->updateModified($_GET['file'], $actor['uid'], $actor['name']);
                    // Only the names this save *added*: a page that has mentioned Alice
                    // since March must not notify her again on every later edit. Bodies,
                    // not raw files — an @name inside front matter is metadata, the same
                    // line wiki_scan_mentions() draws. Markdown only; a mention cannot
                    // live in the other things `save` writes.
                    if ($ext_save === 'md') {
                        wiki_mention_announce(wiki_fm_body($content), wiki_fm_body($fm_prev_raw),
                                              (int)($actor['uid'] ?? 0));
                    }
                    // Report the bytes just written, so the client that wrote them can
                    // re-baseline the open-page watcher. Without this the watcher still
                    // holds the stamp from page load, sees its own save as an external
                    // change on the next poll, and reloads the page under the author.
                    // clearstatcache() is required: PHP caches stat results per request,
                    // so filemtime() here can otherwise return the mtime from before
                    // this write. `size` counts $content after the .json re-encode above,
                    // which is what actually landed on disk.
                    // Stamping runs here: after the index has the page (so `created` and
                    // `createdBy` can be read from it), before the response is built (whose
                    // `size` the open-page watcher re-baselines from), and before the git
                    // commit below — so the stamp lands in the *same* commit as the edit
                    // rather than producing a second one.
                    $fm_size = strlen($content);
                    if ($ext_save === 'md' && wiki_space_dir_fm_autostamp($space_dir) === 'on') {
                        $fm_entry   = $indexer->getAllPages()[$indexer->getId($rel_save)] ?? null;
                        $fm_stamped = wiki_fm_autostamp_file($file_path, $fm_entry,
                                                             $actor['name'] ?? null, $fm_body_changed);
                        if ($fm_stamped !== null) $fm_size = $fm_stamped;
                    }
                    clearstatcache(true, $file_path);
                    // Written and stamped: the next save may compare now.
                    if ($save_lock) { flock($save_lock, LOCK_UN); fclose($save_lock); $save_lock = false; }
                    // The block as it stands *after* stamping, so the client's cached copy
                    // is replaced rather than left holding what it read before the save.
                    // Without this the four stamped fields are in the file but the Metadata
                    // panel keeps showing the pre-save state until the page is reopened.
                    $fm_meta_out = null;
                    $fm_nest_out = null;
                    if ($ext_save === 'md') {
                        $fm_after    = isset($fm_stamped) && $fm_stamped !== null
                            ? (string)file_get_contents($file_path) : $content;
                        $fm_meta_out = wiki_fm_ordered(wiki_fm_split($fm_after)['meta']) ?: null;
                        $fm_nest_out = wiki_fm_nested_keys($fm_after) ?: null;
                    }
                    // A list saved from a generated page asks for its generators to render
                    // before the reply, so the page on screen can be refreshed at once.
                    if ($ext_save === 'list' && !empty($_GET['render']) && function_exists('wiki_gen_render_pending_now')) {
                        try { wiki_gen_render_pending_now(); } catch (\Throwable $_e) {}
                    }
                    echo json_encode([
                        'success'     => true,
                        'message'     => 'File saved successfully.',
                        'lastUpdated' => filemtime($file_path),
                        'size'        => $fm_size,
                        // The base for this writer's next save. Stamping only rewrites the
                        // block, which a Markdown rev does not cover, so $content suffices.
                        'rev'         => wiki_content_rev($ext_save, $content),
                        'frontmatter' => $fm_meta_out,
                        'frontmatter_nested' => $fm_nest_out,
                        'frontmatter_managed' => $ext_save === 'md' ? (wiki_fm_managed_keys($space_dir) ?: null) : null,
                        // A list whose comments were stamped, as written: the writer's copy
                        // lacks the stamps and must be replaced, or its next save re-posts them.
                        'list'        => $list_stamped ? json_decode($content, true) : null,
                    ]);
                    if ($search_idx && in_array($ext_save, ['md', 'json'], true)) {
                        // Body only: front matter in the index would put YAML in every
                        // search preview and match on key names like "status".
                        $idx_body = $ext_save === 'md' ? wiki_fm_search_text($content) : $content;
                        try { $search_idx->upsertPage(_sidx_space(), $rel_save, $idx_body); } catch (\Throwable $_e) {}
                    }
                    if (in_array($ext_save, ['md', 'drawio', 'json'], true) && $indexer->getGitCommit($rel_save, true)) {
                        if (function_exists('fastcgi_finish_request')) fastcgi_finish_request();
                        $git_name  = $actor['name'] ?? 'Wiki';
                        $git_email = (AUTHENTICATION_ENABLED && !empty($_SESSION['user']['email'])) ? $_SESSION['user']['email'] : 'wiki@localhost';
                        git_auto_commit($file_path, $git_name, $git_email, 'Update ' . basename($_GET['file']));
                    }
                } else {
                    throw new Exception('Failed to save file.');
                }
                break;

            case 'generator_render':
                // Render a page generator now: one page per row of its source list. The
                // template is a page in this Space (by id); see page_generators.php.
                //
                // Whoever runs it becomes its owner, and every later render runs as them —
                // so they must pass the same check the render applies: a person, able to
                // edit this Space and read the source's. An AI user or API account cannot
                // own one; the data then crosses Spaces on nobody's authority.
                if ($ai_auth_user) {
                    echo json_encode(['success' => false, 'status' => 'error', 'error' => 'person_required',
                                      'message' => 'A page generator is run by a person.']);
                    break;
                }
                if (rtrim($space_dir, '/') === rtrim(PAGES_DIR, '/')) {
                    echo json_encode(['success' => false, 'status' => 'error', 'error' => 'space_required',
                                      'message' => 'A page generator lives in a Space.']);
                    break;
                }
                $gr_id = (int)($_REQUEST['id'] ?? 0);
                $gr_actor = get_current_actor();
                $gr_owner = AUTHENTICATION_ENABLED ? ['uid' => $gr_actor['uid'], 'name' => $gr_actor['name']] : null;
                $gr = wiki_gen_render(basename(rtrim($space_dir, '/')), $gr_id, $gr_owner, $indexer);
                echo json_encode(['success' => $gr['status'] === 'ok'] + $gr);
                break;

            case 'generator_preview':
                // One row of a template rendered, nothing written. Only for someone who may
                // read the source Space: the template can show more than its pages do.
                $gp = wiki_gen_preview(basename(rtrim($space_dir, '/')), (int)($_REQUEST['id'] ?? 0),
                                       isset($_REQUEST['row']) && $_REQUEST['row'] !== '' ? (int)$_REQUEST['row'] : null,
                                       actor_spaces_filter(get_current_role(), $ai_auth_user));
                echo json_encode(['success' => $gp['ok']] + $gp);
                break;

            case 'generator_sources':
                echo json_encode(['success' => true,
                                  'data' => wiki_gen_sources(actor_spaces_filter(get_current_role(), $ai_auth_user))]);
                break;

            case 'generator_create':
                // A new template in this Space, from New → Generated pages. Saving it through
                // the indexer registers it with the requester as owner and renders it once
                // the response has gone (page_generators.php, TRACKING).
                if (rtrim($space_dir, '/') === rtrim(PAGES_DIR, '/')) throw new Exception('A page generator lives in a Space.');
                $gc_src   = trim((string)($_POST['source'] ?? ''));
                $gc_rel   = ltrim(str_replace('..', '', trim((string)($_POST['path'] ?? ''))), '/');
                if ($gc_rel !== '' && !preg_match('/\.md$/i', $gc_rel)) $gc_rel .= '.md';
                if ($gc_rel === '' || basename($gc_rel) === '.md') throw new Exception('A name is required.');
                $gc_def   = wiki_gen_definition(['generator_source' => $gc_src, 'generator_folder' => (string)($_POST['folder'] ?? '')],
                                                basename(rtrim($space_dir, '/')), $gc_rel);
                if (!$gc_def['ok']) {
                    echo json_encode(['success' => false, 'error' => $gc_def['error'], 'message' => 'The generator is not valid: ' . $gc_def['error']]);
                    break;
                }
                // The list must be one the requester can read, and a list.
                $gc_acl = actor_spaces_filter(get_current_role(), $ai_auth_user);
                $gc_src_list = null;
                foreach (wiki_gen_sources($gc_acl) as $gc_l) {
                    if ($gc_l['space'] === $gc_def['source_space'] && $gc_l['id'] === $gc_def['source_id']) { $gc_src_list = $gc_l; break; }
                }
                if ($gc_src_list === null) {
                    echo json_encode(['success' => false, 'error' => 'source_missing', 'message' => 'That list was not found.']);
                    break;
                }
                $gc_key = (string)($_POST['filename_key'] ?? '');
                if ($gc_key !== '' && !in_array($gc_key, array_column($gc_src_list['fields'], 'key'), true)) $gc_key = '';
                $gc_abs = sanitize_path($gc_rel);
                if (file_exists($gc_abs)) {
                    echo json_encode(['success' => false, 'error' => 'exists', 'message' => 'A page with that name already exists.']);
                    break;
                }
                if (wiki_inside_files_library($gc_abs)) throw new Exception('Nothing can be created inside a files library.');
                if (!is_dir(dirname($gc_abs))) mkdir(dirname($gc_abs), 0755, true);
                // HTML unless the dialog asked for Markdown; an API caller that says nothing
                // gets Markdown, as it did before the choice existed.
                $gc_html = ($_POST['format'] ?? '') === 'html';
                $gc_content = wiki_gen_starter($gc_def['source_space'] . ':' . $gc_def['source_id'], $gc_def['folder'], $gc_key,
                                               $gc_src_list['fields'], $gc_html, !empty($gc_src_list['comments']),
                                               !empty($gc_src_list['tracking']));
                if (file_put_contents($gc_abs, $gc_content) === false) throw new Exception('Could not write the template.');
                $gc_actor = get_current_actor();
                $gc_id = $indexer->addPage($gc_rel, $gc_actor['uid'], $gc_actor['name']);
                if ($search_idx) { try { $search_idx->upsertPage(_sidx_space(), $gc_rel, wiki_fm_search_text($gc_content)); } catch (\Throwable $_e) {} }
                if (function_exists('git_auto_commit')) {
                    git_auto_commit($gc_abs, $gc_actor['name'] ?? 'Wiki',
                                    (AUTHENTICATION_ENABLED && !empty($_SESSION['user']['email'])) ? $_SESSION['user']['email'] : 'wiki@localhost',
                                    'Create template ' . basename($gc_rel));
                }
                echo json_encode(['success' => true, 'id' => $gc_id, 'path' => $gc_rel]);
                break;

            case 'admin_get_generators':
                // Admin → Content → Generators: every generator in the wiki, whatever Space.
                echo json_encode(['success' => true, 'data' => wiki_gen_admin_list()]);
                break;

            case 'generator_detach':
                // Make a generated page an ordinary one: it keeps its text, its generator
                // stops writing it and does not make a new one for its row.
                $gd_rel = ltrim(str_replace('..', '', (string)($_POST['path'] ?? '')), '/');
                $gd_abs = sanitize_path($gd_rel);
                $gd_err = wiki_gen_detach(rtrim($space_dir, '/'), $gd_rel, $indexer, get_current_actor());
                if ($gd_err !== null) {
                    echo json_encode(['success' => false, 'error' => $gd_err,
                                      'message' => $gd_err === 'not_generated' ? 'This page is not generated.' : 'Could not write the page.']);
                    break;
                }
                echo json_encode(['success' => true]);
                break;

            case 'generator_settings':
                // A template's folder and page names, from its banner's Settings dialog. Only
                // those two generator keys are written — the rest of the front matter and the
                // body as they are — so it does not depend on the Space allowing metadata
                // editing (set_frontmatter): changing a generator is editing the template,
                // which an editor may do anyway. Saving it is a template save, so the
                // generator renders after the response, moving its pages to the new folder or
                // names (they keep their ids), and the person saving becomes its owner.
                $gs_rel = ltrim(str_replace('..', '', (string)($_POST['path'] ?? '')), '/');
                $gs_abs = sanitize_path($gs_rel);
                $gs_raw = is_file($gs_abs) && strtolower(pathinfo($gs_abs, PATHINFO_EXTENSION)) === 'md'
                    ? (string)file_get_contents($gs_abs) : null;
                $gs_meta = $gs_raw !== null ? wiki_fm_split($gs_raw)['meta'] : [];
                if ($gs_raw === null || !isset($gs_meta['generator_source'])) {
                    echo json_encode(['success' => false, 'error' => 'not_template', 'message' => 'This page is not a page generator template.']);
                    break;
                }
                $gs_set = [];
                $gs_drop = [];
                if (array_key_exists('folder', $_POST)) {
                    $gs_folder = wiki_gen_clean_folder((string)$_POST['folder']);
                    if ($gs_folder === null) {
                        echo json_encode(['success' => false, 'error' => 'bad_folder', 'detail' => (string)$_POST['folder'],
                                          'message' => 'That folder cannot hold generated pages.']);
                        break;
                    }
                    $gs_set['generator_folder'] = $gs_folder;
                }
                if (array_key_exists('filename', $_POST)) {
                    $gs_name = trim((string)$_POST['filename']);
                    if ($gs_name === '' || $gs_name === '{{_title}}') {
                        $gs_drop[] = 'generator_filename';
                    } else {
                        try { wiki_tpl_parse($gs_name); }
                        catch (WikiTemplateError $e) {
                            echo json_encode(['success' => false, 'error' => 'filename_error', 'detail' => $e->error,
                                              'message' => 'The page name is not a valid template.']);
                            break;
                        }
                        $gs_set['generator_filename'] = $gs_name;
                    }
                }
                $gs_new = wiki_fm_set($gs_raw, $gs_set, $gs_drop);
                if ($gs_new === $gs_raw) { echo json_encode(['success' => true, 'unchanged' => true]); break; }
                if (file_put_contents($gs_abs, $gs_new) === false) throw new Exception('Could not save the template.');
                $gs_actor = get_current_actor();
                $indexer->updateModified($gs_rel, $gs_actor['uid'] ?? null, $gs_actor['name'] ?? null);
                clearstatcache(true, $gs_abs);
                echo json_encode(['success' => true, 'lastUpdated' => filemtime($gs_abs), 'size' => strlen($gs_new)]);
                if ($indexer->getGitCommit($gs_rel, true)) {
                    if (function_exists('fastcgi_finish_request')) fastcgi_finish_request();
                    git_auto_commit($gs_abs, $gs_actor['name'] ?? 'Wiki',
                        (AUTHENTICATION_ENABLED && !empty($_SESSION['user']['email'])) ? $_SESSION['user']['email'] : 'wiki@localhost',
                        'Change page generator settings of ' . basename($gs_rel));
                }
                break;

            case 'list_md_templates':
                $tpl_dir = rtrim($space_dir, '/') . '/templates';
                $tpl_names = [];
                if (is_dir($tpl_dir)) {
                    foreach (glob($tpl_dir . '/*.md') as $f) {
                        // A page generator's template lives here too (New → Generated Pages puts
                        // it in templates/), but it is not a starting point for a page: a page
                        // made from it would itself become a generator.
                        if (wiki_gen_is_template(wiki_fm_split((string)file_get_contents($f))['meta'])) continue;
                        $tpl_names[] = pathinfo($f, PATHINFO_FILENAME);
                    }
                    sort($tpl_names);
                    // Move 'default' to front if present
                    $di = array_search('default', $tpl_names);
                    if ($di !== false) {
                        array_splice($tpl_names, $di, 1);
                        array_unshift($tpl_names, 'default');
                    }
                }
                echo json_encode(['success' => true, 'templates' => $tpl_names]);
                break;

            case 'list_drawio_templates':
                $tpl_dir_dg = rtrim($space_dir, '/') . '/templates';
                $tpl_names_dg = [];
                if (is_dir($tpl_dir_dg)) {
                    foreach (glob($tpl_dir_dg . '/*.drawio') as $f) {
                        $tpl_names_dg[] = pathinfo($f, PATHINFO_FILENAME);
                    }
                    sort($tpl_names_dg);
                    $di_dg = array_search('default', $tpl_names_dg);
                    if ($di_dg !== false) {
                        array_splice($tpl_names_dg, $di_dg, 1);
                        array_unshift($tpl_names_dg, 'default');
                    }
                }
                echo json_encode(['success' => true, 'templates' => $tpl_names_dg]);
                break;

            case 'share_page':
                if (!is_mail_configured()) {
                    echo json_encode(['success' => false, 'message' => 'Email is not configured.']);
                    break;
                }
                if (AUTHENTICATION_ENABLED && !isset($_SESSION['user'])) {
                    echo json_encode(['success' => false, 'message' => 'Authentication required.']);
                    break;
                }
                $sh_subject     = trim($_POST['subject'] ?? '');
                $sh_to          = $_POST['to'] ?? 'everyone';
                $sh_include_self = !empty($_POST['include_self']) && $_POST['include_self'] === '1';
                $sh_message     = trim($_POST['message'] ?? '');
                $sh_page_id     = trim($_POST['page_id'] ?? '');
                $sh_sender_name = $_SESSION['user']['name'] ?? 'Someone';
                $sh_current_uid = (int)($_SESSION['user']['uid'] ?? 0);

                $sh_users_file = defined('WIKI_SYSTEM_DATA') ? WIKI_SYSTEM_DATA . 'users.json' : '';
                $sh_all_users  = ($sh_users_file && file_exists($sh_users_file))
                    ? (json_decode(file_get_contents($sh_users_file), true)['users'] ?? [])
                    : [];
                $sh_human = array_values(array_filter($sh_all_users, fn($u) =>
                    empty($u['is_ai']) && empty($u['is_system']) && !empty($u['email'])
                ));

                if ($sh_to === 'everyone') {
                    $sh_recipients = $sh_human;
                } else {
                    $sh_uids = json_decode($sh_to, true) ?? [];
                    $sh_recipients = array_values(array_filter($sh_human, fn($u) => in_array((int)($u['uid'] ?? 0), $sh_uids, true)));
                }


                $sh_scheme   = (isset($_SERVER['HTTPS']) && $_SERVER['HTTPS'] !== 'off') ? 'https' : 'http';
                $sh_base     = $sh_scheme . '://' . $_SERVER['HTTP_HOST'] . rtrim(dirname($_SERVER['SCRIPT_NAME']), '/');
                $sh_space    = $_POST['space'] ?? '';
                $sh_qs       = $sh_page_id ? 'pageid=' . urlencode($sh_page_id) : '';
                if ($sh_space) $sh_qs .= ($sh_qs ? '&' : '') . 'space=' . urlencode($sh_space);
                $sh_page_url = $sh_base . '/index.php' . ($sh_qs ? '?' . $sh_qs : '');

                $sh_sender_html  = htmlspecialchars($sh_sender_name);
                $sh_app_html     = htmlspecialchars(APP_TITLE);
                $sh_msg_html = '';
                if ($sh_message) {
                    // Split on URLs before escaping so & in query strings isn't mangled
                    $sh_parts  = preg_split('#(https?://\S+)#i', $sh_message, -1, PREG_SPLIT_DELIM_CAPTURE);
                    $sh_linked = '';
                    foreach ($sh_parts as $sh_i => $sh_part) {
                        if ($sh_i % 2 === 0) {
                            $sh_linked .= htmlspecialchars($sh_part, ENT_QUOTES, 'UTF-8');
                        } else {
                            $sh_href    = htmlspecialchars($sh_part, ENT_QUOTES, 'UTF-8');
                            $sh_linked .= '<a href="' . $sh_href . '">' . $sh_href . '</a>';
                        }
                    }
                    $sh_msg_html = '<p style="white-space:pre-wrap">' . $sh_linked . '</p>';
                }
                $sh_body         = "<p><strong>{$sh_sender_html}</strong> shared a page with you on <strong>{$sh_app_html}</strong>.</p>"
                                 . $sh_msg_html;

                $sh_sent = 0; $sh_failed = 0; $sh_errors = [];
                foreach ($sh_recipients as $sh_r) {
                    if (send_email(wiki_user_notify_email($sh_r), $sh_r['name'] ?? '', $sh_subject, $sh_body)) {
                        $sh_sent++;
                    } else {
                        $sh_failed++;
                        // Who, and the provider's own reason (also in the error log) — the
                        // sender is told why, not only how many. Names, not addresses.
                        $sh_errors[] = ['name' => (string)($sh_r['name'] ?? ''), 'error' => wiki_mail_last_error()];
                    }
                }
                echo json_encode(['success' => true, 'sent' => $sh_sent, 'failed' => $sh_failed, 'errors' => $sh_errors]);
                break;

            case 'create_file':
                $file_path_raw = $_POST['path'];
                $file_path_sanitized = sanitize_path($file_path_raw);
                if (!file_exists($file_path_sanitized)) {
                    $page_title = pathinfo($file_path_raw, PATHINFO_FILENAME);
                    $tpl_name   = isset($_POST['template']) ? basename($_POST['template']) : '';
                    $content    = "# {$page_title}\n\n";
                    // A data page starts as a one-field object rather than empty: an empty
                    // file is not JSON, so json_view would open it as an error, and `{}`
                    // opens as a blank editor that does not show what a field looks like.
                    // Encoded the way `save` re-encodes, so the first save is not a diff of
                    // whitespace. Templates are Markdown and do not apply.
                    $cf_is_json = strtolower(pathinfo($file_path_raw, PATHINFO_EXTENSION)) === 'json';
                    if ($cf_is_json) {
                        $content  = json_encode(['field' => 'value'], JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);
                        $tpl_name = '';
                    }
                    if ($tpl_name !== '') {
                        $tpl_file = rtrim($space_dir, '/') . '/templates/' . $tpl_name . '.md';
                        if (is_file($tpl_file)) {
                            $content = file_get_contents($tpl_file);
                        }
                    }
                    if (file_put_contents($file_path_sanitized, $content) !== false) {
                        $actor = get_current_actor();
                        $indexer->addPage($file_path_raw, $actor['uid'], $actor['name']);
                        // A new page is the one moment `created` is knowable and certainly
                        // correct, so it is stamped now rather than on the first edit.
                        if (strtolower(pathinfo($file_path_raw, PATHINFO_EXTENSION)) === 'md'
                            && wiki_space_dir_fm_autostamp($space_dir) === 'on') {
                            $cf_rel   = ltrim(str_replace('..', '', $file_path_raw), '/');
                            $cf_entry = $indexer->getAllPages()[$indexer->getId($cf_rel)] ?? null;
                            wiki_fm_autostamp_file($file_path_sanitized, $cf_entry, $actor['name'] ?? null);
                        }
                        echo json_encode(['success' => true, 'message' => 'File created.']);
                        if ($search_idx) { try { $search_idx->upsertPage(_sidx_space(), ltrim(str_replace('..','', $file_path_raw),'/'), $content); } catch(\Throwable $_e){} }
                        if (function_exists('fastcgi_finish_request')) fastcgi_finish_request();
                        $git_name  = $actor['name'] ?? 'Wiki';
                        $git_email = (AUTHENTICATION_ENABLED && !empty($_SESSION['user']['email'])) ? $_SESSION['user']['email'] : 'wiki@localhost';
                        git_auto_commit($file_path_sanitized, $git_name, $git_email, 'Create ' . basename($file_path_raw));
                    } else {
                        throw new Exception('Could not create file.');
                    }
                } else {
                    throw new Exception('File already exists.');
                }
                break;

            case 'save_message_page':
                // Save a chat message's text as a markdown page ('create') or
                // append it to a page ('append'). Target space is resolved the
                // usual way from the request's `space` param, so this works
                // cross-space. The folder/filename come in via `path`.
                $smp_path_raw = trim($_POST['path'] ?? '');
                $smp_text     = (string)($_POST['text'] ?? '');
                $smp_mode     = (($_POST['mode'] ?? 'create') === 'append') ? 'append' : 'create';
                if ($smp_path_raw === '') { echo json_encode(['success' => false, 'message' => 'A filename is required.']); break; }
                if (!preg_match('/\.md$/i', $smp_path_raw)) $smp_path_raw .= '.md';

                $smp_abs    = sanitize_path($smp_path_raw);
                $smp_exists = file_exists($smp_abs);

                if ($smp_mode === 'create' && $smp_exists) {
                    echo json_encode(['success' => false, 'message' => 'A page with that name already exists.']);
                    break;
                }

                if ($smp_mode === 'append' && $smp_exists) {
                    $smp_existing = (string)file_get_contents($smp_abs);
                    $smp_content  = rtrim($smp_existing, "\n") . "\n\n" . $smp_text . "\n";
                } else {
                    // New page, or "append" to a page that doesn't exist yet.
                    $smp_dir = dirname($smp_abs);
                    if (!is_dir($smp_dir)) { echo json_encode(['success' => false, 'message' => 'Destination folder does not exist.']); break; }
                    $smp_content = $smp_text . "\n";
                }

                if (file_put_contents($smp_abs, $smp_content) === false) {
                    throw new Exception('Failed to save page.');
                }

                $actor = get_current_actor();
                if ($smp_exists) $indexer->updateModified($smp_path_raw, $actor['uid'], $actor['name']);
                else             $indexer->addPage($smp_path_raw, $actor['uid'], $actor['name']);

                echo json_encode(['success' => true, 'message' => 'Saved.', 'path' => $smp_path_raw, 'created' => !$smp_exists]);

                $smp_rel = ltrim(str_replace('..', '', $smp_path_raw), '/');
                if ($search_idx) { try { $search_idx->upsertPage(_sidx_space(), $smp_rel, $smp_content); } catch (\Throwable $_e) {} }
                if (function_exists('fastcgi_finish_request')) fastcgi_finish_request();
                $git_name  = $actor['name'] ?? 'Wiki';
                $git_email = (AUTHENTICATION_ENABLED && !empty($_SESSION['user']['email'])) ? $_SESSION['user']['email'] : 'wiki@localhost';
                git_auto_commit($smp_abs, $git_name, $git_email, ($smp_exists ? 'Append to ' : 'Create ') . basename($smp_path_raw));
                break;

            case 'create_folder':
                $folder_path = sanitize_path($_POST['path']);
                if (!is_dir($folder_path)) {
                    if (mkdir($folder_path, 0777, true)) {
                        echo json_encode(['success' => true, 'message' => 'Folder created.']);
                    } else {
                        throw new Exception('Could not create folder.');
                    }
                } else {
                    throw new Exception('Folder already exists.');
                }
                break;
            
            case 'delete':
                $path_raw = $_POST['path'] ?? '';
                $path_sanitized = sanitize_path($path_raw);
                // A missing, empty or dot-only path resolves to the Space root, and this
                // action deletes recursively — so `?action=delete` with no parameter at all
                // used to wipe an entire Space and report success. Note that sanitize_path()
                // strips '..' to nothing, so `path=..` and `path=/` arrive here the same
                // way; comparing the *resolved* path against the root catches all of them
                // at once, where checking the raw string for emptiness would not.
                $_del_root = rtrim(realpath($space_dir) ?: $space_dir, '/');
                $_del_real = rtrim(realpath($path_sanitized) ?: $path_sanitized, '/');
                if (trim((string)$path_raw) === '' || $_del_real === $_del_root) {
                    echo json_encode(['success' => false, 'message' => 'No file specified.']);
                    break;
                }
                function delete_recursive($dir, $indexer, $base_dir, $sidx = null) {
                    if (!is_dir($dir)) {
                        $rel = str_replace($base_dir . '/', '', $dir);
                        $indexer->removePage($rel);
                        if ($sidx) {
                            try { $sidx->deletePage(basename(rtrim($base_dir, '/')), $rel); } catch (\Throwable $_e) {}
                        }
                        // Also delete associated uploads folder if it exists
                        $uploads_dir = $dir . '.uploads';
                        if (is_dir($uploads_dir)) {
                            delete_recursive($uploads_dir, $indexer, $base_dir, $sidx);
                        }
                        // Delete cached SVG export if this is a drawio file
                        $svg_cache = $dir . '.svg';
                        if (file_exists($svg_cache)) {
                            unlink($svg_cache);
                        }
                        // A page's chat goes with the page (page_chat.php): it is that page's
                        // thread, and the file tree no longer lists it as a row of its own, so
                        // left behind it would turn up as a stray thread next to nothing.
                        // Removed as a page — index entry and FTS row — plus the transient
                        // status files of a run in flight.
                        $chat_rel = wiki_page_chat_sidecar($dir);   // null unless a .md page
                        if ($chat_rel !== null && is_file($chat_rel)) {
                            foreach (glob($chat_rel . '.ai-status.*') ?: [] as $_st) @unlink($_st);
                            delete_recursive($chat_rel, $indexer, $base_dir, $sidx);
                        }
                        return unlink($dir);
                    }
                    foreach (scandir($dir) as $item) {
                        if ($item == '.' || $item == '..') continue;
                        $child = $dir . DIRECTORY_SEPARATOR . $item;
                        // Already gone: deleted together with its page earlier in this loop
                        // (`Plan.md` sorts before `Plan.md.uploads` and `Plan.chat` after
                        // it). Without this, unlink() on it failed and stopped the whole
                        // folder delete half way — a folder holding a page with attachments
                        // could not be deleted at all.
                        if (!file_exists($child) && !is_link($child)) continue;
                        if (!delete_recursive($child, $indexer, $base_dir, $sidx)) return false;
                    }
                    return rmdir($dir);
                }

                if (file_exists($path_sanitized)) {
                    if (delete_recursive($path_sanitized, $indexer, $space_dir, $search_idx)) {
                        echo json_encode(['success' => true, 'message' => 'Item deleted.']);
                        if (function_exists('fastcgi_finish_request')) fastcgi_finish_request();
                        // The page and what delete_recursive took with it, in one commit. A
                        // folder is one path: `add -A` on it stages every removal inside.
                        $actor_del = get_current_actor();
                        git_delete_commit(
                            array_values(array_filter([$path_sanitized, $path_sanitized . '.uploads', $path_sanitized . '.svg',
                                wiki_page_chat_sidecar($path_sanitized)])),
                            $actor_del['name'] ?? 'Wiki',
                            (AUTHENTICATION_ENABLED && !empty($_SESSION['user']['email'])) ? $_SESSION['user']['email'] : 'wiki@localhost',
                            'Delete ' . basename(rtrim($path_sanitized, '/')));
                    } else {
                        throw new Exception('Could not delete item.');
                    }
                } else {
                     throw new Exception('Item not found.');
                }
                break;
            
            case 'move':
                $old_path_raw = $_POST['old_path'];
                $new_path_raw = $_POST['new_path'];
                $target_space_name = trim($_POST['target_space'] ?? '');
                $old_path_sanitized = sanitize_path($old_path_raw);
                [$new_path_sanitized, $new_path_rel, $target_indexer] = resolve_target($new_path_raw, $target_space_name);
                $is_cross_space = $target_indexer !== null;
                $is_directory = is_dir($old_path_sanitized);

                if (!file_exists($old_path_sanitized)) {
                    throw new Exception('Source item does not exist.');
                }
                if (file_exists($new_path_sanitized)) {
                    throw new Exception('Destination already exists.');
                }
                // A page's chat thread moves with it, so its destination has to be free
                // too. Checked here rather than after the page has moved: the alternative
                // is a half-applied rename that leaves the conversation under the old
                // name, which is the orphan this whole thing exists to prevent.
                if (wiki_page_chat_blocks_move($old_path_sanitized, $new_path_sanitized)) {
                    throw new Exception('A chat thread already exists at '
                        . wiki_page_chat_sidecar(ltrim(str_replace('..', '', $new_path_raw), '/')) . '.');
                }
                // Ensure parent directory exists in target space
                $new_parent = dirname($new_path_sanitized);
                if (!is_dir($new_parent)) {
                    mkdir($new_parent, 0755, true);
                }
                $src_space_name = _sidx_space();
                $tgt_space_name = ($is_cross_space && $target_space_name !== '')
                    ? basename($target_space_name) : $src_space_name;

                if (rename($old_path_sanitized, $new_path_sanitized)) {
                    if ($is_directory) {
                        if ($is_cross_space) {
                            // Migrate all index entries from source space to target space indexer
                            $all_pages = $indexer->getAllPages();
                            $old_prefix = ltrim(str_replace('..', '', $old_path_raw), '/') . '/';
                            $new_base = ltrim($new_path_rel, '/');
                            foreach ($all_pages as $pid => $pdata) {
                                $ppath = $pdata['path'] ?? '';
                                if (strpos($ppath, $old_prefix) !== 0) continue;
                                $suffix = substr($ppath, strlen($old_prefix));
                                $new_entry_rel = $new_base . '/' . $suffix;
                                $cb_uid  = $pdata['createdBy']['uid']  ?? null;
                                $cb_name = $pdata['createdBy']['name'] ?? null;
                                $mv_id = $target_indexer->addPage($new_entry_rel, $cb_uid, $cb_name);
                                // The taxonomy is wiki-wide, so tags accepted here are valid
                                // there: carried without re-applying the mode, as copy_page does.
                                if ($mv_id && !empty($pdata['tags'])) $target_indexer->updateTags($mv_id, $pdata['tags'], false);
                                $indexer->removePage($ppath);
                                if ($search_idx) {
                                    try { $search_idx->movePageCrossSpace($src_space_name, $ppath, $tgt_space_name, $new_entry_rel); } catch (\Throwable $_e) {}
                                }
                            }
                        } else {
                            $indexer->updateFolderPath($old_path_raw, $new_path_raw);
                            if ($search_idx) {
                                $old_pfx = ltrim(str_replace('..', '', $old_path_raw), '/') . '/';
                                $new_pfx = ltrim(str_replace('..', '', $new_path_raw), '/') . '/';
                                try { $search_idx->moveFolderPaths($src_space_name, $old_pfx, $new_pfx); } catch (\Throwable $_e) {}
                            }
                        }
                    } else {
                        $old_rel = ltrim(str_replace('..', '', $old_path_raw), '/');
                        if ($is_cross_space) {
                            // A move, not a copy: the page keeps its creator and its tags. The
                            // id is per Space, so that part has to be new. This used to credit
                            // whoever moved it as the creator, and drop every tag.
                            $mv_src   = $indexer->getAllPages()[$indexer->getId($old_rel)] ?? [];
                            $actor    = get_current_actor();
                            $mv_id    = $target_indexer->addPage($new_path_rel,
                                $mv_src['createdBy']['uid']  ?? $actor['uid'],
                                $mv_src['createdBy']['name'] ?? $actor['name']);
                            if ($mv_id && !empty($mv_src['tags'])) $target_indexer->updateTags($mv_id, $mv_src['tags'], false);
                            $indexer->removePage($old_rel);
                            if ($search_idx) {
                                try { $search_idx->movePageCrossSpace($src_space_name, $old_rel, $tgt_space_name, $new_path_rel); } catch (\Throwable $_e) {}
                            }
                        } else {
                            $indexer->updatePath($old_path_raw, $new_path_raw);
                            if ($search_idx) {
                                $new_rel = ltrim(str_replace('..', '', $new_path_raw), '/');
                                try { $search_idx->movePage($src_space_name, $old_rel, $new_rel); } catch (\Throwable $_e) {}
                            }
                        }
                        // Move associated uploads folder if it exists
                        $old_uploads_dir = $old_path_sanitized . '.uploads';
                        $new_uploads_dir = $new_path_sanitized . '.uploads';
                        if (is_dir($old_uploads_dir)) {
                            rename($old_uploads_dir, $new_uploads_dir);
                        }
                        // Move cached SVG export if present
                        $old_svg_cache = $old_path_sanitized . '.svg';
                        $new_svg_cache = $new_path_sanitized . '.svg';
                        if (file_exists($old_svg_cache)) {
                            rename($old_svg_cache, $new_svg_cache);
                        }
                        // And the page's chat thread. Not a bare rename() like the two
                        // above: a .chat is an indexed page with an id of its own, an FTS
                        // row and possibly a queued job addressing it. See page_chat.php.
                        $new_rel_for_chat = $is_cross_space
                            ? ltrim($new_path_rel, '/')
                            : ltrim(str_replace('..', '', $new_path_raw), '/');
                        $chat_moved = wiki_page_chat_move(
                            $old_path_sanitized, $new_path_sanitized, $old_rel, $new_rel_for_chat,
                            $indexer, $src_space_name,
                            $is_cross_space ? $target_indexer : null,
                            $is_cross_space ? $tgt_space_name : '',
                            get_current_actor()
                        );
                    }
                    echo json_encode(['success' => true, 'message' => 'Item moved/renamed successfully.']);
                    if (function_exists('fastcgi_finish_request')) fastcgi_finish_request();
                    $actor_mv    = get_current_actor();
                    $git_name_mv  = $actor_mv['name'] ?? 'Wiki';
                    $git_email_mv = (AUTHENTICATION_ENABLED && !empty($_SESSION['user']['email'])) ? $_SESSION['user']['email'] : 'wiki@localhost';
                    // One commit for one rename: the thread is staged alongside the page.
                    $git_also_mv = (!empty($chat_moved))
                        ? [[wiki_page_chat_sidecar($old_path_sanitized), wiki_page_chat_sidecar($new_path_sanitized)]]
                        : [];
                    git_move_commit($old_path_sanitized, $new_path_sanitized, $git_name_mv, $git_email_mv,
                                    null, $git_also_mv);
                } else {
                    throw new Exception('Could not move/rename item.');
                }
                break;

            case 'copy_page':
                $source_path_raw = $_POST['source_path'];
                $new_path_raw = $_POST['new_path'];
                $target_space_name = trim($_POST['target_space'] ?? '');
                $source_path_sanitized = sanitize_path($source_path_raw);
                [$new_path_sanitized, $new_path_rel, $target_indexer] = resolve_target($new_path_raw, $target_space_name);
                $dest_indexer = $target_indexer ?? $indexer;

                if (!file_exists($source_path_sanitized)) {
                    throw new Exception('Source file does not exist.');
                }
                if (file_exists($new_path_sanitized)) {
                    throw new Exception('A file with that name already exists.');
                }
                // Ensure parent directory exists in target space
                $new_parent = dirname($new_path_sanitized);
                if (!is_dir($new_parent)) {
                    mkdir($new_parent, 0755, true);
                }
                if (copy($source_path_sanitized, $new_path_sanitized)) {
                    // A copy of a generated page is the copy's own: no generator writes it,
                    // so it must not carry the keys that would lock it (or let a render adopt it).
                    if (wiki_gen_page_generated($new_path_sanitized) !== null) {
                        $cp_raw_g = (string)file_get_contents($new_path_sanitized);
                        file_put_contents($new_path_sanitized, wiki_fm_set($cp_raw_g, [], ['generated_by', 'generated_row']));
                    }
                    $source_id = $indexer->getId(ltrim(str_replace('..', '', $source_path_raw), '/'));
                    $source_tags = [];
                    if ($source_id) {
                        $source_tags = $indexer->getTags($source_id);
                    }
                    $actor  = get_current_actor();
                    $new_id = $dest_indexer->addPage($new_path_rel, $actor['uid'], $actor['name']);
                    if ($new_id && !empty($source_tags)) {
                        $dest_indexer->updateTags($new_id, $source_tags, false);   // already accepted on the source
                    }
                    echo json_encode(['success' => true, 'message' => 'Page copied successfully.']);
                    if ($search_idx) {
                        $cp_space = ($target_space_name !== '') ? basename($target_space_name) : _sidx_space();
                        $cp_ext   = pathinfo($new_path_rel, PATHINFO_EXTENSION);
                        $cp_raw   = ($cp_ext === 'md') ? (file_get_contents($new_path_sanitized) ?: '') : '';
                        try { $search_idx->upsertPage($cp_space, $new_path_rel, $cp_raw); } catch (\Throwable $_e) {}
                    }
                } else {
                    throw new Exception('Could not copy page.');
                }
                break;

            case 'list_attachments':
                $page_path = $_GET['page_path'];
                $upload_dir = sanitize_path($page_path) . '.uploads';
                $attachments = [];
                if (is_dir($upload_dir)) {
                    $files = scandir($upload_dir);
                    foreach ($files as $file) {
                        if ($file !== '.' && $file !== '..') {
                            $attachments[] = $file;
                        }
                    }
                }
                echo json_encode(['success' => true, 'data' => $attachments]);
                break;

            case 'upload_attachment':
                $page_path = $_POST['page_path'];
                $upload_dir = sanitize_path($page_path) . '.uploads';
                if (!is_dir($upload_dir)) {
                    mkdir($upload_dir, 0777, true);
                }
                $file = $_FILES['file'];
                $att_name  = basename($file['name']);
                $att_final = $att_name;

                // Opt-in, for the clipboard paste path. Every screenshot arrives called
                // "image.png", so without this the second paste into a page silently
                // replaces the first — and any older revision still links to it. The
                // counter starts at 2 (image.png, image2.png, …) rather than the space
                // merge's "name (1)" convention, which is for names a person chose and
                // reads badly on a name the browser made up. Off by default so the attach
                // button and the image lightbox keep replacing a file on purpose.
                if (!empty($_POST['no_overwrite'])) {
                    $att_base = pathinfo($att_name, PATHINFO_FILENAME);
                    $att_ext  = pathinfo($att_name, PATHINFO_EXTENSION);
                    $att_ext  = $att_ext === '' ? '' : '.' . $att_ext;
                    $att_n    = 1;
                    while (file_exists($upload_dir . '/' . $att_final)) {
                        $att_final = $att_base . (++$att_n) . $att_ext;
                    }
                }

                $destination = $upload_dir . '/' . $att_final;
                if (move_uploaded_file($file['tmp_name'], $destination)) {
                    // The caller cannot know the final name — a collision changed it — and
                    // it is what the Markdown link has to point at.
                    echo json_encode([
                        'success'  => true,
                        'message'  => 'File uploaded.',
                        'filename' => $att_final,
                        'renamed'  => $att_final !== $att_name,
                    ]);
                } else {
                    throw new Exception('Failed to upload file.');
                }
                break;

            case 'delete_attachment':
                $page_path = $_POST['page_path'];
                $filename = $_POST['filename'];
                $file_to_delete = sanitize_path($page_path) . '.uploads/' . basename($filename);
                if (file_exists($file_to_delete)) {
                    if (unlink($file_to_delete)) {
                        echo json_encode(['success' => true, 'message' => 'File deleted.']);
                    } else {
                        throw new Exception('Failed to delete file.');
                    }
                } else {
                    throw new Exception('File not found.');
                }
                break;

            case 'get_diagram_svg':
                $file_path = sanitize_path($_GET['file']);
                if (!file_exists($file_path)) {
                    throw new Exception('Diagram file not found.');
                }
                $svg_path = $file_path . '.svg';
                if (!file_exists($svg_path)) {
                    // SVG is generated client-side when the diagram is saved in the editor.
                    echo json_encode(['success' => false, 'message' => 'SVG not yet generated. Open and save the diagram to create it.']);
                    break;
                }
                echo json_encode(['success' => true, 'svg' => base64_encode(file_get_contents($svg_path))]);
                break;

            case 'save_diagram_svg':
                $diag_path_raw = $_POST['path'];
                $diag_path     = sanitize_path($diag_path_raw);
                $svg_b64       = $_POST['svg'] ?? '';
                if (!$diag_path || !$svg_b64) throw new Exception('Missing path or svg.');
                $svg_bytes = base64_decode($svg_b64);
                if ($svg_bytes === false) throw new Exception('Invalid SVG data.');
                if (file_put_contents($diag_path . '.svg', $svg_bytes) === false) {
                    throw new Exception('Failed to write SVG file.');
                }
                $actor = get_current_actor();
                $indexer->updateModified($diag_path_raw, $actor['uid'], $actor['name']);
                echo json_encode(['success' => true]);
                break;

            case 'create_filesfolder':
                $folder_path = sanitize_path($_POST['path']);
                if (is_dir($folder_path)) throw new Exception('A folder with this name already exists.');
                if (!mkdir($folder_path, 0755, true)) throw new Exception('Failed to create folder.');
                file_put_contents($folder_path . '/.filesfolder', '');
                echo json_encode(['success' => true]);
                break;

            case 'list_folder_files':
                // A files library's contents, or a subfolder's (`sub`, library-relative).
                // Folders first, each group A→Z; `path` is PAGES_DIR-relative, which is what
                // getfile.php takes, and `rel` is library-relative, which is what the
                // folder and delete actions take.
                [, $ff_dir, $ff_sub] = ff_library_dir((string)($_GET['folder_path'] ?? ''), (string)($_GET['sub'] ?? ''));
                if (!is_dir($ff_dir)) throw new Exception('Folder not found.');
                $ff_dirs = []; $ff_files = [];
                foreach (scandir($ff_dir) as $entry) {
                    if ($entry === '.' || $entry === '..' || $entry[0] === '.') continue;
                    $full = $ff_dir . '/' . $entry;
                    $rel  = ($ff_sub === '' ? '' : $ff_sub . '/') . $entry;
                    if (is_dir($full)) {
                        $ff_dirs[] = ['type' => 'dir', 'name' => $entry, 'rel' => $rel, 'mtime' => filemtime($full)];
                    } elseif (is_file($full)) {
                        $ff_files[] = [
                            'type'  => 'file',
                            'name'  => $entry,
                            'rel'   => $rel,
                            'size'  => filesize($full),
                            'mtime' => filemtime($full),
                            'path'  => ltrim(str_replace(PAGES_DIR, '', $full), '/'),
                        ];
                    }
                }
                $ff_cmp = fn($a, $b) => strnatcasecmp($a['name'], $b['name']);
                usort($ff_dirs, $ff_cmp);
                usort($ff_files, $ff_cmp);
                echo json_encode(['success' => true, 'sub' => $ff_sub, 'data' => array_merge($ff_dirs, $ff_files)]);
                break;

            case 'create_library_folder':
                [, $ff_dir, $ff_sub] = ff_library_dir((string)($_POST['folder_path'] ?? ''), (string)($_POST['sub'] ?? ''));
                if (!is_dir($ff_dir)) throw new Exception('Folder not found.');
                $ff_name = ff_clean_name((string)($_POST['name'] ?? ''));
                // `exist_ok`: a folder dropped from the desktop merges into one of the same name.
                if (!empty($_POST['exist_ok']) && is_dir($ff_dir . '/' . $ff_name)) { echo json_encode(['success' => true, 'existed' => true]); break; }
                if (file_exists($ff_dir . '/' . $ff_name)) throw new Exception('A file or folder with this name already exists.');
                if (!mkdir($ff_dir . '/' . $ff_name, 0755)) throw new Exception('Failed to create folder.');
                wiki_audit_object($_audit, rtrim((string)$_POST['folder_path'], '/') . '/' . ($ff_sub === '' ? '' : $ff_sub . '/') . $ff_name);
                echo json_encode(['success' => true]);
                break;

            case 'upload_page':
                // Drag-and-drop upload of Markdown pages onto a folder in the file tree.
                // Deliberately narrow: .md only. That keeps anything executable out of
                // PAGES_DIR even if that directory is ever served directly, and means an
                // uploaded file is always something the wiki can actually render.
                if (($_FILES['file']['error'] ?? UPLOAD_ERR_NO_FILE) !== UPLOAD_ERR_OK) {
                    throw new Exception('Upload failed.');
                }
                if (!is_uploaded_file($_FILES['file']['tmp_name'] ?? '')) {
                    throw new Exception('Not an uploaded file.');
                }
                // The extension is checked on the FINAL name, after basename() and after
                // stripping separators and control characters — so "notes.md.php" is
                // rejected on its real extension rather than passing on a middle segment.
                $up_name = preg_replace('/[\x00-\x1F\x7F]/u', '', basename((string)$_FILES['file']['name']));
                $up_name = trim(str_replace(['/', '\\'], '', $up_name));
                if ($up_name === '' || $up_name[0] === '.') throw new Exception('Invalid file name.');
                if (strtolower(pathinfo($up_name, PATHINFO_EXTENSION)) !== 'md') {
                    throw new Exception('Only .md files can be uploaded as pages.');
                }

                $up_folder_rel = trim(str_replace('..', '', (string)($_POST['folder'] ?? '')), '/');
                $up_dir = $up_folder_rel === '' ? rtrim($space_dir, '/') : sanitize_path($up_folder_rel);
                if (!is_dir($up_dir)) throw new Exception('Target folder not found.');

                // Never overwrite. A drop that silently replaced a page would be
                // unrecoverable without git, and the gesture is too easy to make by
                // accident; the "name (1)" convention matches the space merge.
                $up_final = $up_name;
                $up_n     = 0;
                while (file_exists($up_dir . '/' . $up_final)) {
                    $up_final = pathinfo($up_name, PATHINFO_FILENAME) . ' (' . (++$up_n) . ').md';
                }

                $up_abs = $up_dir . '/' . $up_final;
                if (!move_uploaded_file($_FILES['file']['tmp_name'], $up_abs)) {
                    throw new Exception('Could not save the uploaded file.');
                }
                @chmod($up_abs, 0644);

                // Same four steps as create_file: without them the page has no id, is
                // missing from search, and never reaches git.
                $up_rel   = ($up_folder_rel === '' ? '' : $up_folder_rel . '/') . $up_final;
                $up_actor = get_current_actor();
                $indexer->addPage($up_rel, $up_actor['uid'], $up_actor['name']);
                // The audit hook could not know the name: it is chosen here, and a
                // collision changes it. Recorded after addPage() so the id resolves too.
                wiki_audit_object($_audit, $up_rel);
                echo json_encode([
                    'success' => true,
                    'path'    => $up_rel,
                    'name'    => $up_final,
                    'renamed' => $up_final !== $up_name,
                ]);
                if ($search_idx) {
                    try { $search_idx->upsertPage(_sidx_space(), $up_rel, (string)@file_get_contents($up_abs)); }
                    catch (\Throwable $_e) {}
                }
                if (function_exists('fastcgi_finish_request')) fastcgi_finish_request();
                $up_git_name  = $up_actor['name'] ?? 'Wiki';
                $up_git_email = (AUTHENTICATION_ENABLED && !empty($_SESSION['user']['email']))
                    ? $_SESSION['user']['email'] : 'wiki@localhost';
                git_auto_commit($up_abs, $up_git_name, $up_git_email, 'Upload ' . $up_final);
                break;

            case 'upload_to_folder':
                // Into the library or one of its subfolders (`sub`). A folder dropped from
                // the desktop arrives as files whose `sub` carries its inner path, so missing
                // subfolders are created here — after every segment has been cleaned.
                [, $ff_dir, $ff_sub] = ff_library_dir((string)($_POST['folder_path'] ?? ''), (string)($_POST['sub'] ?? ''));
                if (($_FILES['file']['error'] ?? UPLOAD_ERR_NO_FILE) !== UPLOAD_ERR_OK) throw new Exception('Upload failed.');
                if (!is_uploaded_file($_FILES['file']['tmp_name'] ?? '')) throw new Exception('Not an uploaded file.');
                if (!is_dir($ff_dir) && !mkdir($ff_dir, 0755, true)) throw new Exception('Failed to create folder.');
                // Dot-names are refused: they would be hidden from the listing, and would let
                // an upload replace the library's own marker or drop an .htaccess.
                $ff_name  = ff_clean_name(basename((string)$_FILES['file']['name']));
                // Never overwrite — the same "name (1).ext" convention as a page drop.
                $ff_final = wiki_lib_unique_name($ff_dir, $ff_name);
                if (!move_uploaded_file($_FILES['file']['tmp_name'], $ff_dir . '/' . $ff_final))
                    throw new Exception('Upload failed.');
                @chmod($ff_dir . '/' . $ff_final, 0644);
                wiki_audit_object($_audit, rtrim((string)$_POST['folder_path'], '/') . '/' . ($ff_sub === '' ? '' : $ff_sub . '/') . $ff_final);
                echo json_encode(['success' => true, 'name' => $ff_final, 'renamed' => $ff_final !== $ff_name]);
                break;

            case 'delete_folder_file':
                // A file or a subfolder (recursively) inside a files library: `folder_path` is
                // the library, `rel` the item within it. Resolved through sanitize_path(), so
                // the Space guard applies — this used to take a PAGES_DIR-relative path and
                // unlink it with no Space or library check at all.
                $ff_rel = (string)($_POST['rel'] ?? '');
                if (trim($ff_rel, '/') === '') throw new Exception('Nothing to delete.');
                [, $ff_target, $ff_sub] = ff_library_dir((string)($_POST['folder_path'] ?? ''), $ff_rel);
                wiki_audit_object($_audit, rtrim((string)$_POST['folder_path'], '/') . '/' . $ff_sub);
                if (!file_exists($ff_target) && !is_link($ff_target)) throw new Exception('File not found.');
                if (!ff_remove($ff_target)) throw new Exception('Delete failed.');
                echo json_encode(['success' => true]);
                break;

            case 'admin_get_users':
                $uf_data = file_exists(WIKI_SYSTEM_DATA . 'users.json') ? (json_decode(file_get_contents(WIKI_SYSTEM_DATA . 'users.json'), true) ?? []) : [];
                $human_users = array_values(array_filter($uf_data['users'] ?? [], 'wiki_user_is_person'));
                // The sign-in methods as the account model reads them, so a legacy record
                // (no otpEmail, `auth` absent or 'otp') arrives in the same shape as a new one.
                $human_users = array_map(function($u) {
                    $u['auth'] = wiki_user_auth($u);
                    $u['sso']  = wiki_user_sso_sub($u) !== '';
                    $otp = wiki_user_otp_email($u);
                    if ($otp !== '') $u['otpEmail'] = $otp; else unset($u['otpEmail']);
                    // Whether a password is set, never the hash (which is not in users.json).
                    $cred = wiki_credentials_get((int)($u['uid'] ?? 0));
                    $u['password'] = ['set' => $cred !== null, 'mustChange' => !empty($cred['mustChange'])];
                    // The one method this account uses under the current mode ('' = none).
                    $u['method'] = wiki_user_signin_method($u);
                    return $u;
                }, $human_users);
                echo json_encode(['success' => true, 'data' => $human_users, 'mode' => wiki_auth_mode(),
                                  'pwLinks' => wiki_pw_links_possible()]);
                break;

            case 'admin_save_users':
                $incoming_users = json_decode($_POST['users'] ?? '[]', true);
                if (!is_array($incoming_users)) throw new Exception('Invalid users data.');
                $existing_uf = file_exists(WIKI_SYSTEM_DATA . 'users.json') ? (json_decode(file_get_contents(WIKI_SYSTEM_DATA . 'users.json'), true) ?? ['users' => []]) : ['users' => []];
                $non_human_preserved = array_values(array_filter($existing_uf['users'] ?? [], fn($u) => !wiki_user_is_person($u)));
                $existing_by_sub = [];
                $existing_by_uid = [];
                $max_uid_sv = 0;
                foreach ($existing_uf['users'] ?? [] as $eu) {
                    if ((int)($eu['uid'] ?? 0) > $max_uid_sv) $max_uid_sv = (int)$eu['uid'];
                    if (!wiki_user_is_person($eu)) continue;
                    if (($eu['sub'] ?? '') !== '') $existing_by_sub[$eu['sub']] = $eu;
                    if ($eu['uid'] ?? '') $existing_by_uid[(int)$eu['uid']] = $eu;
                }
                $merged = [];
                foreach ($incoming_users as $u) {
                    if (!is_array($u)) continue;
                    $role = in_array($u['role'] ?? '', ['admin', 'editor', 'reader']) ? $u['role'] : 'editor';
                    $sv_spaces = array_key_exists('spaces', $u)
                        ? (is_array($u['spaces']) ? array_values(array_filter($u['spaces'], 'is_string')) : null)
                        : null;
                    // The email-code address. This page sends `otpEmail`; a page loaded
                    // before the field existed sends an OTP account's login as `email`.
                    $otp_in = array_key_exists('otpEmail', $u) ? trim((string)$u['otpEmail'])
                            : (($u['auth'] ?? '') === 'otp' ? trim((string)($u['email'] ?? '')) : null);
                    if ($otp_in !== null && $otp_in !== '' && !filter_var($otp_in, FILTER_VALIDATE_EMAIL)) {
                        throw new Exception('"' . $otp_in . '" is not a valid email address.');
                    }
                    $uid = (int)($u['uid'] ?? 0);
                    $sub_in = trim((string)($u['sub'] ?? ''));
                    $base = ($uid && isset($existing_by_uid[$uid])) ? $existing_by_uid[$uid]
                          : (($sub_in !== '' && isset($existing_by_sub[$sub_in])) ? $existing_by_sub[$sub_in] : null);

                    if ($base) {
                        // An SSO identity is kept or removed here, never set or changed:
                        // only the provider can vouch for one, at a sign-in.
                        $have_sub = wiki_user_sso_sub($base);
                        $sub = (array_key_exists('sso', $u) && !$u['sso']) ? '' : $have_sub;
                        $otp = $otp_in ?? wiki_user_otp_email($base);
                        if ($sub === '' && $otp === '') {
                            throw new Exception('"' . ($base['name'] ?? '') . '" needs at least one way to sign in.');
                        }
                        if ($sub === '') {
                            // Without SSO the name and address are the admin's to edit, and
                            // `email` shows the login address as on any OTP account.
                            $name = trim((string)($u['name'] ?? ''));
                            if ($name !== '') $base['name'] = $name;
                            $base['email'] = $otp;
                        }
                        $base['role'] = $role;
                        if (array_key_exists('spaces', $u)) $base['spaces'] = $sv_spaces;
                        $base = wiki_user_with_methods($base, $sub, $otp);
                    } else {
                        // A new account is always an email-code one; SSO accounts arrive
                        // through an access request.
                        $name = trim((string)($u['name'] ?? ''));
                        $otp  = (string)$otp_in;
                        if ($name === '' || $otp === '') continue;
                        $base = wiki_user_with_methods([
                            'uid' => ++$max_uid_sv, 'name' => $name, 'email' => $otp, 'role' => $role,
                        ], '', $otp);
                        if (array_key_exists('spaces', $u)) $base['spaces'] = $sv_spaces;
                    }
                    $merged[] = $base;
                }

                // No two accounts may claim the same email-code address. It is what
                // wiki_find_user_by_otp_email() matches on, so a duplicate makes the lookup
                // return whichever record comes first in the file — one person silently
                // landing in another's account, with that account's role and Spaces.
                //
                // Only the OTP address. An SSO account is matched on `sub`, so sharing its
                // provider address with an OTP login is harmless — and forbidding it would be
                // a false alarm on a real pattern: one person's provider address also being
                // another account's login.
                $seen_login = [];
                foreach ($merged as $mu) {
                    $key = wiki_email_key(wiki_user_otp_email($mu));
                    if ($key === '') continue;
                    if (isset($seen_login[$key])) {
                        throw new Exception('Two accounts share the login email "' . $key
                            . '". A login address identifies exactly one account — give one of them its own,'
                            . ' or use the notification email for a shared inbox.');
                    }
                    $seen_login[$key] = true;
                }

                $merged = array_merge($merged, $non_human_preserved);
                // Keep every top-level key (notably `schema`, the migration marker) rather
                // than rebuilding the document from just the user list.
                $existing_uf['users'] = $merged;
                if (file_put_contents(WIKI_SYSTEM_DATA . 'users.json', json_encode($existing_uf, JSON_PRETTY_PRINT)) === false) {
                    throw new Exception('Failed to write users file.');
                }
                // An account that was removed, lost its email-code sign-in or was given a
                // different login address loses its "keep me signed in" tokens. Restoring re-checks users.json
                // anyway, but uids are reused (max + 1), so a deleted account's token would
                // otherwise sign its successor in.
                $otp_login = fn(array $list) => array_column(array_map(
                    fn($x) => ['uid' => (int)($x['uid'] ?? 0), 'email' => wiki_email_key(wiki_user_otp_email($x))],
                    array_filter($list, fn($x) => wiki_user_is_person($x) && wiki_user_otp_email($x) !== '')
                ), 'email', 'uid');
                $otp_after = $otp_login($merged);
                // A removed account's password goes with it: uids are reused (max + 1).
                $kept_uids = array_map(fn($x) => (int)($x['uid'] ?? 0), $merged);
                foreach (array_keys($existing_by_uid) as $old_uid) {
                    if (!in_array((int)$old_uid, $kept_uids, true)) wiki_credentials_forget((int)$old_uid);
                }
                foreach ($otp_login($existing_by_uid) as $old_uid => $old_email) {
                    if (($otp_after[$old_uid] ?? null) !== $old_email) wiki_remember_forget_user($old_uid);
                }
                // A sign-in method an admin added or removed is logged as the self-service
                // ones are; it changes who can get into the account.
                foreach ($merged as $mu) {
                    if (!wiki_user_is_person($mu)) continue;
                    $before = $existing_by_uid[(int)($mu['uid'] ?? 0)] ?? null;
                    if (!$before) continue;
                    if (wiki_user_sso_sub($before) !== '' && wiki_user_sso_sub($mu) === '') wiki_account_log('ACCOUNT_UNLINKED', $mu, 'sso, by admin');
                    $ob = wiki_email_key(wiki_user_otp_email($before));
                    $oa = wiki_email_key(wiki_user_otp_email($mu));
                    if ($ob !== $oa) wiki_account_log($oa === '' ? 'ACCOUNT_UNLINKED' : 'ACCOUNT_LINKED', $mu, 'otp, by admin');
                }
                echo json_encode(['success' => true]);
                break;

            case 'admin_password_link':
            case 'admin_password_temp':
                // An admin never types someone else's password. Either the person gets a
                // one-time link to choose their own, or the server makes a temporary one,
                // shown once, that only opens the forced-change form.
                if (!wiki_auth_offers('password')) throw new Exception('This wiki does not use passwords.');
                if ($_SERVER['REQUEST_METHOD'] !== 'POST') throw new Exception('POST required.');
                $pa_users = wiki_users_list();
                $pa_i = wiki_find_user_index($pa_users, (int)($_POST['uid'] ?? 0));
                if ($pa_i === null) throw new Exception('User not found.');
                $pa_u = $pa_users[$pa_i];
                if (wiki_user_otp_email($pa_u) === '') throw new Exception('This account has no login email address.');
                require_once __DIR__ . '/audit.php';
                if ($requested_action === 'admin_password_link') {
                    if (!wiki_pw_links_possible()) throw new Exception('Links cannot be sent: set APP_BASE_URL and configure email, or use a temporary password.');
                    if (!wiki_pw_send_link($pa_u, 'invite')) throw new Exception('The email could not be sent.');
                    write_access_log('PW_LINK_SENT', wiki_user_otp_email($pa_u), $pa_u['name'] ?? '', 'by admin');
                    wiki_audit_log('password_link', 'success', ['object' => (string)($pa_u['name'] ?? ''), 'object_id' => (string)$pa_u['uid'], 'object_category' => 'account']);
                    echo json_encode(['success' => true]);
                } else {
                    $pa_pw = wiki_pw_generate();
                    wiki_password_set((int)$pa_u['uid'], $pa_pw, true);
                    write_access_log('PW_TEMP_SET', wiki_user_otp_email($pa_u), $pa_u['name'] ?? '', 'by admin');
                    wiki_audit_log('password_temporary', 'success', ['object' => (string)($pa_u['name'] ?? ''), 'object_id' => (string)$pa_u['uid'], 'object_category' => 'account']);
                    // The only response that ever carries it.
                    echo json_encode(['success' => true, 'password' => $pa_pw]);
                }
                break;

            case 'account_password_change':
                // A signed-in password account changing its own password. The current one
                // is required (a borrowed session must not be able to lock the owner out) and
                // throttled like a sign-in. Every other session ends; this one stays.
                if ($ai_auth_user || empty($_SESSION['user']['uid'])) throw new Exception('Not authenticated.');
                if ($_SERVER['REQUEST_METHOD'] !== 'POST') throw new Exception('POST required.');
                $pc_uid = (int)$_SESSION['user']['uid'];
                $pc_users = wiki_users_list();
                $pc_i = wiki_find_user_index($pc_users, $pc_uid);
                $pc_fail = fn(string $k) => print(json_encode(['success' => false, 'error' => $k, 'message' => $k]));
                if ($pc_i === null || wiki_user_signin_method($pc_users[$pc_i]) !== 'password') { $pc_fail('account.err.not-offered'); break; }
                $pc_login = wiki_user_otp_email($pc_users[$pc_i]);
                if (wiki_pw_throttle_wait($pc_login) > 0) { $pc_fail('login.err.throttled'); break; }
                if (!wiki_password_verify($pc_uid, (string)($_POST['current'] ?? ''))) {
                    wiki_pw_throttle_fail($pc_login);
                    $pc_fail('account.err.pw-current'); break;
                }
                $pc_new = (string)($_POST['password'] ?? '');
                if ($pc_new !== (string)($_POST['password2'] ?? '')) { $pc_fail('login.err.pw-mismatch'); break; }
                if ($pc_err = wiki_pw_policy_error($pc_new)) { $pc_fail($pc_err); break; }
                wiki_pw_throttle_clear($pc_login);
                wiki_password_set($pc_uid, $pc_new, false, true);
                write_access_log('PW_CHANGED', $pc_login, $pc_users[$pc_i]['name'] ?? '', 'self-service');
                echo json_encode(['success' => true]);
                break;

            case 'admin_get_provisioning':
            case 'admin_save_provisioning':
                // Automatic access for SSO sign-ins (provisioning.php). Read-only unless POST.
                require_once __DIR__ . '/provisioning.php';
                $pv_spaces = array_values(array_filter(array_map('basename', glob(rtrim(PAGES_DIR, '/') . '/*', GLOB_ONLYDIR) ?: []),
                    fn($d) => $d !== '' && $d[0] !== '.'));
                if ($requested_action === 'admin_save_provisioning') {
                    if ($_SERVER['REQUEST_METHOD'] !== 'POST') throw new Exception('POST required.');
                    $pv_in = json_decode((string)($_POST['config'] ?? ''), true);
                    if (!is_array($pv_in)) throw new Exception('Invalid configuration.');
                    $pv_before = wiki_prov_config();
                    $pv_clean  = wiki_prov_normalize($pv_in, $pv_spaces);
                    if (!wiki_setting_set('sso_provisioning', $pv_clean)) throw new Exception('Could not save — is WIKI_SYSTEM_DATA writable?');
                    require_once __DIR__ . '/audit.php';
                    wiki_audit_log('settings_changed', 'success', ['object' => 'sso_provisioning', 'object_category' => 'settings',
                        'detail' => count($pv_before['rules']) . ' → ' . count($pv_clean['rules']) . ' rules; unmatched: ' . $pv_clean['unmatched']]);
                }
                echo json_encode(['success' => true, 'config' => wiki_prov_config(), 'spaces' => $pv_spaces,
                                  'sso' => wiki_auth_offers('sso')]);
                break;

            case 'admin_get_user_requests':
                $rq_data = file_exists(WIKI_SYSTEM_DATA . 'user_requests.json') ? (json_decode(file_get_contents(WIKI_SYSTEM_DATA . 'user_requests.json'), true) ?? []) : [];
                // Existing accounts each request's address matches. A hint for the admin —
                // the address may have been typed by the requester — so the only thing it
                // offers is a link that the person still has to prove with a code.
                $rq_users = wiki_users_list();
                require_once __DIR__ . '/provisioning.php';
                $rq_prov = wiki_prov_config()['rules'];
                $rq_out = array_map(function ($r) use ($rq_users, $rq_prov) {
                    $r['matches'] = wiki_request_matches($rq_users, (string)($r['email'] ?? ''));
                    // Which automatic-access rule would admit this person at their next
                    // sign-in — a preview against real claims while the admin writes rules.
                    // None while the address matches an account: that stays a request.
                    $hit = (!empty($r['claims']) && !$r['matches'] && !in_array($r['status'] ?? '', ['denied', 'link'], true))
                        ? wiki_prov_match((array)$r['claims'], $rq_prov) : null;
                    $r['rule'] = $hit ? $hit['n'] : null;
                    if (($r['status'] ?? '') === 'link') {
                        $li = wiki_find_user_index($rq_users, (int)($r['link_uid'] ?? 0));
                        $r['link_name'] = $li === null ? '' : (string)($rq_users[$li]['name'] ?? '');
                    }
                    return $r;
                }, $rq_data['requests'] ?? []);
                echo json_encode(['success' => true, 'data' => $rq_out]);
                break;

            case 'admin_approve_request':
                $approve_sub  = trim($_POST['sub'] ?? '');
                $approve_role = in_array($_POST['role'] ?? '', ['admin', 'editor', 'reader']) ? $_POST['role'] : 'editor';
                if (!$approve_sub) throw new Exception('Missing sub.');
                // An identity that already signs in to an account must not get a second one.
                if (wiki_find_user_index_by_sub(wiki_users_list(), $approve_sub) !== null) {
                    throw new Exception('This sign-in already belongs to an account.');
                }
                $found_rq = wiki_requests_mutate(function (array &$requests) use ($approve_sub) {
                    foreach ($requests as $k => $r) {
                        if (($r['sub'] ?? '') !== $approve_sub) continue;
                        unset($requests[$k]);
                        return $r;
                    }
                    return null;
                });
                if (!$found_rq) throw new Exception('Request not found.');
                wiki_users_mutate(function (array &$doc) use ($approve_sub, $found_rq, $approve_role) {
                    $max_uid2 = 0;
                    foreach ($doc['users'] as $eu2) $max_uid2 = max($max_uid2, (int)($eu2['uid'] ?? 0));
                    $doc['users'][] = wiki_user_with_methods([
                        'uid'    => $max_uid2 + 1,
                        'name'   => $found_rq['name']  ?? '',
                        'email'  => $found_rq['email'] ?? '',
                        'role'   => $approve_role,
                        'spaces' => null, // null = all spaces; admin can restrict later
                    ], $approve_sub, '');
                });
                $notify_to = $found_rq['email'] ?? '';
                if ($notify_to && is_mail_configured()) {
                    $uname = htmlspecialchars($found_rq['name'] ?? 'User');
                    send_email($notify_to, $found_rq['name'] ?? 'User',
                        'Your access to ' . APP_TITLE . ' has been approved',
                        "<p>Hello {$uname},</p><p>Your access request for <strong>" . htmlspecialchars(APP_TITLE) . "</strong> has been approved. You can now log in.</p>"
                    );
                }
                write_access_log('USER_APPROVED', $approve_sub, $found_rq['name'] ?? '-', $approve_role);
                echo json_encode(['success' => true]);
                break;

            case 'admin_link_request':
                // Answer a request with "this is an existing account" instead of a new one.
                // Nothing is linked here: the next time this identity signs in, a code goes
                // to the existing account's own address, and only that code links them.
                $lr_sub = trim($_POST['sub'] ?? '');
                $lr_uid = (int)($_POST['uid'] ?? 0);
                $lr_users = wiki_users_list();
                $lr_i = wiki_find_user_index($lr_users, $lr_uid);
                if ($lr_i === null) throw new Exception('Account not found.');
                $lr_target = $lr_users[$lr_i];
                if (wiki_user_sso_sub($lr_target) !== '') throw new Exception('That account already has single sign-on.');
                if (wiki_user_otp_email($lr_target) === '') throw new Exception('That account has no email-code address to confirm the link with.');
                // The link is finished with a code by mail; without mail it could never finish.
                if (!is_mail_configured()) throw new Exception('Email is not configured, so the code that finishes a link cannot be sent.');
                if (wiki_find_user_index_by_sub($lr_users, $lr_sub) !== null) throw new Exception('This sign-in already belongs to an account.');
                $lr_req = wiki_requests_mutate(function (array &$requests) use ($lr_sub, $lr_uid) {
                    foreach ($requests as $k => $r) {
                        if (($r['sub'] ?? '') !== $lr_sub) continue;
                        $requests[$k]['status']   = 'link';
                        $requests[$k]['link_uid'] = $lr_uid;
                        return $requests[$k];
                    }
                    return null;
                });
                if (!$lr_req) throw new Exception('Request not found.');
                // Told to the account's owner, at the address the code will go to — if they
                // did not ask for this, they hear about it before anyone can use it.
                {
                    $lr_name = htmlspecialchars($lr_target['name'] ?? '');
                    send_email(wiki_user_otp_email($lr_target), $lr_target['name'] ?? '',
                        'Single sign-on for your account on ' . APP_TITLE,
                        "<p>Hello {$lr_name},</p><p>An administrator of <strong>" . htmlspecialchars(APP_TITLE) . "</strong> has allowed a "
                        . "single sign-on identity (" . htmlspecialchars($lr_req['name'] ?? '') . ") to be added to your account. "
                        . "Sign in with single sign-on to finish: a code will be sent to this address.</p>"
                        . "<p>If you did not ask for this, ignore the code when it arrives — nothing is linked without it.</p>");
                }
                write_access_log('LINK_APPROVED', $lr_sub, $lr_req['name'] ?? '-', 'uid ' . $lr_uid);
                echo json_encode(['success' => true]);
                break;

            case 'admin_deny_request':
                $deny_sub = trim($_POST['sub'] ?? '');
                if (!$deny_sub) throw new Exception('Missing sub.');
                $rq3 = file_exists(WIKI_SYSTEM_DATA . 'user_requests.json') ? (json_decode(file_get_contents(WIKI_SYSTEM_DATA . 'user_requests.json'), true) ?? ['requests' => []]) : ['requests' => []];
                $found_deny = null;
                foreach ($rq3['requests'] as &$r3) {
                    if ($r3['sub'] === $deny_sub) { $r3['status'] = 'denied'; unset($r3['link_uid']); $found_deny = $r3; break; }
                }
                unset($r3);
                if (!$found_deny) throw new Exception('Request not found.');
                file_put_contents(WIKI_SYSTEM_DATA . 'user_requests.json', json_encode(['requests' => $rq3['requests']], JSON_PRETTY_PRINT));
                $notify_to2 = $found_deny['email'] ?? '';
                if ($notify_to2 && is_mail_configured()) {
                    $uname2 = htmlspecialchars($found_deny['name'] ?? 'User');
                    send_email($notify_to2, $found_deny['name'] ?? 'User',
                        'Your access request for ' . APP_TITLE,
                        "<p>Hello {$uname2},</p><p>Your access request for <strong>" . htmlspecialchars(APP_TITLE) . "</strong> has been reviewed and was not approved at this time. Please contact the administrator if you believe this is an error.</p>"
                    );
                }
                write_access_log('USER_DENIED', $deny_sub, $found_deny['name'] ?? '-');
                echo json_encode(['success' => true]);
                break;

            case 'user_get_preferences':
                // By uid: an email-code session has no `sub`, so looking the account up by
                // one left OTP users unable to open My Preferences at all.
                $me_uid = (int)($_SESSION['user']['uid'] ?? 0);
                if ($me_uid <= 0) throw new Exception('Not authenticated.');
                $pref_data = file_exists(WIKI_SYSTEM_DATA . 'users.json') ? (json_decode(file_get_contents(WIKI_SYSTEM_DATA . 'users.json'), true) ?? ['users' => []]) : ['users' => []];
                foreach ($pref_data['users'] ?? [] as $pu) {
                    if (wiki_user_is_person($pu) && (int)($pu['uid'] ?? 0) === $me_uid) {
                        echo json_encode(['success' => true, 'data' => [
                            // How this account signs in, for the Sign-in methods section.
                            // Adding a method needs both kinds of sign-in to be on offer.
                            'signin'      => [
                                'sso'      => wiki_user_sso_sub($pu) !== '',
                                'ssoEmail' => wiki_user_sso_sub($pu) !== '' ? (string)($pu['email'] ?? '') : '',
                                'otpEmail' => wiki_user_otp_email($pu),
                                'via'      => (string)($_SESSION['user']['via'] ?? ''),
                                // In sso+email an email-code account may move up to SSO.
                                'linkable' => wiki_auth_mode() === 'sso+email',
                                'mode'     => wiki_auth_mode(),
                                'method'   => wiki_user_signin_method($pu),
                            ],
                            'name'        => $pu['name']       ?? '',
                            // The address they may change, not the one they log in with.
                            'email'       => wiki_user_notify_email($pu),
                            'loginEmail'  => $pu['email']      ?? '',
                            'fontFamily'  => wiki_display_prefs($pu)['font'],
                            'uiScale'     => wiki_display_prefs($pu)['ui'],
                            'textScale'   => wiki_display_prefs($pu)['text'],
                            'dailyDigest' => !empty($pu['dailyDigest']),
                            'notifyAgentJobs' => !empty($pu['notifyAgentJobs']),
                            'avatar'      => (string)($pu['avatar'] ?? ''),
                            // The picker's options, so it can never offer an id the save
                            // refuses — the same arrangement as the AI user form.
                            'avatars'     => wiki_ai_avatar_ids(),
                        ]]);
                        break 2;
                    }
                }
                throw new Exception('User not found.');

            case 'user_save_preferences':
                $me_uid2 = (int)($_SESSION['user']['uid'] ?? 0);
                if ($me_uid2 <= 0) throw new Exception('Not authenticated.');
                $new_email      = trim($_POST['email']      ?? '');
                $new_font       = trim($_POST['fontFamily'] ?? 'sans');
                // A size not sent, or not one of the steps, keeps what is stored.
                $new_ui_scale   = wiki_scale_valid($_POST['uiScale']   ?? null, WIKI_UI_SCALE);
                $new_text_scale = wiki_scale_valid($_POST['textScale'] ?? null, WIKI_TEXT_SCALE);
                $new_digest     = (($_POST['dailyDigest'] ?? '') === '1');
                $new_job_notify = (($_POST['notifyAgentJobs'] ?? '') === '1');
                // null = not sent (keep), '' = none (the initial), else one of the vendored set.
                $new_avatar     = array_key_exists('avatar', $_POST) ? trim((string)$_POST['avatar']) : null;
                if ($new_avatar !== null && $new_avatar !== '' && !in_array($new_avatar, wiki_ai_avatar_ids(), true)) {
                    throw new Exception('Unknown avatar.');
                }
                if (!in_array($new_font, WIKI_FONTS, true)) $new_font = 'sans';
                if ($new_email && !filter_var($new_email, FILTER_VALIDATE_EMAIL)) {
                    throw new Exception('Please enter a valid email address.');
                }
                $pref_data2 = file_exists(WIKI_SYSTEM_DATA . 'users.json') ? (json_decode(file_get_contents(WIKI_SYSTEM_DATA . 'users.json'), true) ?? ['users' => []]) : ['users' => []];
                $found_pref = false;
                foreach ($pref_data2['users'] as &$pu2) {
                    if (wiki_user_is_person($pu2) && (int)($pu2['uid'] ?? 0) === $me_uid2) {
                        // notifyEmail, never email or otpEmail: those are identities the
                        // login matches on, so a preference must not be able to write them.
                        // Clearing the box falls back to the identity.
                        if ($new_email) $pu2['notifyEmail'] = $new_email;
                        else            unset($pu2['notifyEmail']);
                        $pu2['fontFamily']  = $new_font;
                        // Points, from before the two sizes: read until the account saves.
                        $prev_display = wiki_display_prefs($pu2);
                        $pu2['uiScale']     = $new_ui_scale   ?? $prev_display['ui'];
                        $pu2['textScale']   = $new_text_scale ?? $prev_display['text'];
                        unset($pu2['fontSize']);
                        $saved_display = wiki_display_prefs($pu2);
                        $pu2['dailyDigest'] = $new_digest;
                        $pu2['notifyAgentJobs'] = $new_job_notify;
                        if ($new_avatar === '')       unset($pu2['avatar']);
                        elseif ($new_avatar !== null) $pu2['avatar'] = $new_avatar;
                        $found_pref = true;
                        break;
                    }
                }
                unset($pu2);
                if (!$found_pref) throw new Exception('User not found.');
                file_put_contents(WIKI_SYSTEM_DATA . 'users.json', json_encode($pref_data2, JSON_PRETTY_PRINT));
                $_SESSION['user']['fontFamily'] = $new_font;
                $_SESSION['user']['uiScale']    = $saved_display['ui'];
                $_SESSION['user']['textScale']  = $saved_display['text'];
                unset($_SESSION['user']['fontSize']);
                echo json_encode(['success' => true]);
                break;

            // ── Sign-in methods (My Preferences) ────────────────────────────────────
            // A person managing their own account, so open to every role — but only to a
            // browser session: a service token is not a person and has no sign-in to manage.
            // Each needs the person to be signed in with one method while completing the
            // other, which is the whole of what makes linking safe.
            case 'account_sso_link_start':
            case 'account_otp_add_send':
            case 'account_otp_add_verify':
            case 'account_unlink':
                $ac_uid = (int)($_SESSION['user']['uid'] ?? 0);
                if ($ai_auth_user || $ac_uid <= 0) throw new Exception('Not authenticated.');
                if ($_SERVER['REQUEST_METHOD'] !== 'POST') throw new Exception('POST required.');
                $ac_users = wiki_users_list();
                $ac_i = wiki_find_user_index($ac_users, $ac_uid);
                if ($ac_i === null) throw new Exception('User not found.');
                $ac_me = $ac_users[$ac_i];
                $ac_fail = function (string $key) {
                    echo json_encode(['success' => false, 'error' => $key, 'message' => wiki_account_error_text($key)]);
                };
                // Self-service only in sso+email, and only upward: an email-code account may
                // move to SSO (or change its own address); an SSO account may not take an
                // email code nor drop its SSO — either would make it an email account, and
                // that is an administrator's decision. One method per account (auth_modes.php).
                if (wiki_auth_mode() !== 'sso+email') { $ac_fail('account.err.not-offered'); break; }
                $ac_has_sso = wiki_user_sso_sub($ac_me) !== '';
                if ($ac_has_sso && in_array($requested_action, ['account_otp_add_send', 'account_otp_add_verify'], true)) {
                    $ac_fail('account.err.downgrade'); break;
                }
                if ($requested_action === 'account_unlink' && ($_POST['method'] ?? '') === 'sso') {
                    $ac_fail('account.err.downgrade'); break;
                }

                if ($requested_action === 'account_sso_link_start') {
                    if (wiki_user_sso_sub($ac_me) !== '') { $ac_fail('account.err.has-sso'); break; }
                    // The nonce goes to this page only; auth.php refuses a link without it.
                    $ac_nonce = bin2hex(random_bytes(16));
                    $_SESSION['link_sso'] = ['uid' => $ac_uid, 'nonce' => $ac_nonce, 'expires' => time() + WIKI_LINK_SSO_TTL];
                    echo json_encode(['success' => true, 'url' => 'auth.php?action=link_sso&n=' . $ac_nonce]);
                    break;
                }
                if ($requested_action === 'account_otp_add_send') {
                    $ac_email = trim((string)($_POST['email'] ?? ''));
                    if (!filter_var($ac_email, FILTER_VALIDATE_EMAIL)) { $ac_fail('login.err.invalid-email'); break; }
                    $ac_owner = wiki_find_user_by_otp_email($ac_users, $ac_email);
                    if ($ac_owner && (int)($ac_owner['uid'] ?? 0) !== $ac_uid) { $ac_fail('account.err.otp-taken'); break; }
                    // Codes go to an address the person names, so a session may not use
                    // this to mail strangers in a loop.
                    $ac_prev = $_SESSION['otp_pending'] ?? null;
                    if ($ac_prev && ($ac_prev['purpose'] ?? '') === 'add_otp' && time() - (int)($ac_prev['issued'] ?? 0) < WIKI_OTP_RESEND_GAP) {
                        $ac_fail('account.err.wait'); break;
                    }
                    if (!is_mail_configured()) { $ac_fail('account.err.no-mail'); break; }
                    wiki_otp_issue('add_otp', $ac_email, (string)($ac_me['name'] ?? ''), ['uid' => $ac_uid]);
                    write_access_log('OTP_SENT', $ac_email, $ac_me['name'] ?? '', 'add sign-in address');
                    echo json_encode(['success' => true]);
                    break;
                }
                if ($requested_action === 'account_otp_add_verify') {
                    $ac_p = wiki_otp_check((string)($_POST['code'] ?? ''), ['add_otp']);
                    if (is_string($ac_p)) { $ac_fail($ac_p); break; }
                    if ((int)($ac_p['ctx']['uid'] ?? 0) !== $ac_uid) { $ac_fail('login.err.session-expired'); break; }
                    $ac_err = wiki_account_add_otp($ac_uid, (string)$ac_p['email']);
                    if ($ac_err !== null) { $ac_fail($ac_err); break; }
                    wiki_session_refresh();
                    echo json_encode(['success' => true]);
                    break;
                }
                // account_unlink
                $ac_err = wiki_account_unlink($ac_uid, (string)($_POST['method'] ?? ''));
                if ($ac_err !== null) { $ac_fail($ac_err); break; }
                wiki_session_refresh();
                echo json_encode(['success' => true]);
                break;

            case 'admin_audit_config':
                echo json_encode([
                    'success' => true,
                    'enabled' => wiki_audit_enabled(),
                    'dates'   => wiki_audit_dates(),
                    'dir'     => defined('LOG_DIR') && LOG_DIR ? rtrim(LOG_DIR, '/\\') . '/audit' : null,
                ]);
                break;

            case 'admin_set_audit_enabled':
                $ae_on = in_array($_POST['enabled'] ?? '', ['1', 'true'], true);
                if (!$ae_on) wiki_audit_log('audit_disabled', 'success', ['object_category' => 'settings']);
                if (!wiki_setting_set('audit_log', $ae_on)) {
                    throw new Exception('Could not save the setting — is WIKI_SYSTEM_DATA writable?');
                }
                // Recorded in the log itself, so switching it off is visible in the trail
                // rather than looking like a quiet day. Written after the flag flips on,
                // and before it flips off, so both land in the file.
                if ($ae_on) wiki_audit_log('audit_enabled', 'success', ['object_category' => 'settings']);
                echo json_encode(['success' => true, 'enabled' => $ae_on]);
                break;

            case 'admin_get_audit_entries':
                $al_date = trim($_GET['date'] ?? date('Y-m-d'));
                $al_user = trim($_GET['user'] ?? '');
                echo json_encode([
                    'success' => true,
                    'date'    => $al_date,
                    'users'   => wiki_audit_users($al_date),
                    'data'    => wiki_audit_read($al_date, $al_user),
                ]);
                break;

            case 'admin_get_logs':
                if (!defined('LOG_DIR') || !LOG_DIR || !is_dir(LOG_DIR)) {
                    echo json_encode(['success' => true, 'data' => []]);
                    break;
                }
                $log_files = [];
                foreach (scandir(LOG_DIR, SCANDIR_SORT_DESCENDING) as $lf) {
                    if (!preg_match('/^\d{4}-\d{2}-\d{2}_access\.log$/', $lf)) continue;
                    $log_files[] = [
                        'file' => $lf,
                        'date' => substr($lf, 0, 10),
                        'size' => filesize(rtrim(LOG_DIR, '/\\') . '/' . $lf),
                    ];
                }
                echo json_encode(['success' => true, 'data' => $log_files]);
                break;

            case 'admin_get_log_content':
                $lf_name = $_GET['file'] ?? '';
                if (!preg_match('/^\d{4}-\d{2}-\d{2}_access\.log$/', $lf_name)) {
                    throw new Exception('Invalid log file name.');
                }
                if (!defined('LOG_DIR') || !LOG_DIR) throw new Exception('Log directory not configured.');
                $lf_path = rtrim(LOG_DIR, '/\\') . '/' . $lf_name;
                if (!file_exists($lf_path)) {
                    echo json_encode(['success' => true, 'data' => []]);
                    break;
                }
                $lines   = file($lf_path, FILE_IGNORE_NEW_LINES | FILE_SKIP_EMPTY_LINES);
                $entries = [];
                foreach (array_reverse($lines) as $ln) {
                    $p = explode(' | ', $ln, 6);
                    if (count($p) >= 6) {
                        // New 6-field format: time | event | sub | name | ip | detail
                        $entries[] = [
                            'time'   => $p[0],
                            'event'  => $p[1],
                            'sub'    => $p[2],
                            'name'   => $p[3],
                            'ip'     => $p[4],
                            'detail' => $p[5],
                        ];
                    } else {
                        // Legacy 5-field format: time | event | email | ip | detail
                        $entries[] = [
                            'time'   => $p[0] ?? '',
                            'event'  => $p[1] ?? '',
                            'sub'    => $p[2] ?? '',
                            'name'   => '',
                            'ip'     => $p[3] ?? '',
                            'detail' => $p[4] ?? '',
                        ];
                    }
                }
                echo json_encode(['success' => true, 'data' => $entries]);
                break;

            case 'log_client_error':
                $err_msg  = substr(trim($_POST['message'] ?? ''), 0, 500);
                $err_page = substr(trim($_POST['page'] ?? ''), 0, 300);
                if ($err_msg !== '') {
                    $actor = $_SESSION['user']['name'] ?? ($ai_auth_user['name'] ?? 'unknown');
                    write_wiki_error($err_msg, $err_page, $actor, $_SERVER['REMOTE_ADDR'] ?? '');
                }
                echo json_encode(['success' => true]);
                break;

            case 'admin_get_error_logs':
                $err_log_dir = wiki_error_log_dir();
                if (!$err_log_dir || !is_dir($err_log_dir)) {
                    echo json_encode(['success' => true, 'data' => []]);
                    break;
                }
                $err_log_files = [];
                foreach (scandir($err_log_dir, SCANDIR_SORT_DESCENDING) as $elf) {
                    if (!preg_match('/^wiki_errors_\d{4}-\d{2}-\d{2}\.log$/', $elf)) continue;
                    $err_log_files[] = [
                        'file' => $elf,
                        'date' => substr($elf, 12, 10),
                        'size' => filesize($err_log_dir . $elf),
                    ];
                }
                echo json_encode(['success' => true, 'data' => $err_log_files]);
                break;

            case 'admin_get_error_log_content':
                $elf_name = $_GET['file'] ?? '';
                if (!preg_match('/^wiki_errors_\d{4}-\d{2}-\d{2}\.log$/', $elf_name)) {
                    throw new Exception('Invalid error log file name.');
                }
                $elf_dir = wiki_error_log_dir();
                if (!$elf_dir) throw new Exception('Log directory not configured.');
                $elf_path = $elf_dir . $elf_name;
                if (!file_exists($elf_path)) {
                    echo json_encode(['success' => true, 'data' => []]);
                    break;
                }
                $elf_lines   = file($elf_path, FILE_IGNORE_NEW_LINES | FILE_SKIP_EMPTY_LINES);
                $elf_entries = [];
                foreach (array_reverse($elf_lines) as $eln) {
                    $ep = explode(' | ', $eln, 5);
                    $elf_entries[] = [
                        'time'    => $ep[0] ?? '',
                        'page'    => $ep[1] ?? '',
                        'actor'   => $ep[2] ?? '',
                        'ip'      => $ep[3] ?? '',
                        'message' => $ep[4] ?? '',
                    ];
                }
                echo json_encode(['success' => true, 'data' => $elf_entries]);
                break;

            case 'admin_send_test_email':
                if (!is_mail_configured()) {
                    throw new Exception('Email is not configured. Set it up from the setup checklist, or in config.php.');
                }
                $test_to   = $_SESSION['user']['email'] ?? '';
                $test_name = $_SESSION['user']['name']  ?? 'Admin';
                if (!$test_to) throw new Exception('No email address found for your account.');
                $test_res = wiki_mail_send(wiki_mail_config(), $test_to, $test_name, APP_TITLE . ' — test email', wiki_mail_test_body());
                if (!$test_res['ok']) throw new Exception('Email was not accepted by ' . mail_provider_name() . ': ' . $test_res['error']);
                echo json_encode(['success' => true, 'message' => "Test email sent to {$test_to} via " . mail_provider_name()]);
                break;

            case 'admin_get_diag_log':
                $diag_type = $_GET['type'] ?? '';
                $diag_path = null;
                $diag_hint = null;

                if ($diag_type === 'php') {
                    $diag_path = ini_get('error_log');
                    if (!$diag_path) {
                        $diag_hint = "PHP error log path is not set. Add <code>error_log = /path/to/php_error.log</code> to your php.ini.";
                    }
                } elseif ($diag_type === 'nginx_error') {
                    if (!defined('NGINX_ERROR_LOG') || !NGINX_ERROR_LOG) {
                        $diag_hint = "Add <code>define('NGINX_ERROR_LOG', '/var/log/nginx/error.log');</code> to config.php.";
                    } else {
                        $diag_path = NGINX_ERROR_LOG;
                    }
                } elseif ($diag_type === 'nginx_access') {
                    if (!defined('NGINX_ACCESS_LOG') || !NGINX_ACCESS_LOG) {
                        $diag_hint = "Add <code>define('NGINX_ACCESS_LOG', '/var/log/nginx/access.log');</code> to config.php.";
                    } else {
                        $diag_path = NGINX_ACCESS_LOG;
                    }
                } else {
                    throw new Exception('Unknown log type.');
                }

                if ($diag_hint) {
                    echo json_encode(['success' => true, 'configured' => false, 'hint' => $diag_hint]);
                    break;
                }

                if (!$diag_path || !file_exists($diag_path)) {
                    echo json_encode(['success' => true, 'configured' => true, 'lines' => [],
                        'message' => 'Log file not found: ' . htmlspecialchars($diag_path)]);
                    break;
                }

                if (!is_readable($diag_path)) {
                    echo json_encode(['success' => true, 'configured' => true, 'lines' => [],
                        'message' => 'Log file is not readable by the web server: ' . htmlspecialchars($diag_path)]);
                    break;
                }

                $diag_handle = popen('tail -n 100 ' . escapeshellarg($diag_path) . ' 2>&1', 'r');
                if (!$diag_handle) throw new Exception('Failed to read log file.');
                $diag_content = stream_get_contents($diag_handle);
                pclose($diag_handle);
                $diag_lines = array_values(array_filter(explode("\n", $diag_content), fn($l) => $l !== ''));
                echo json_encode(['success' => true, 'configured' => true, 'path' => $diag_path, 'lines' => $diag_lines]);
                break;

            case 'git_status':
                echo json_encode(['success' => true, 'data' => ['has_git' => find_git_root() !== null]]);
                break;

            case 'git_file_log':
                $git_log_root = find_git_root();
                if (!$git_log_root) { echo json_encode(['success' => true, 'data' => []]); break; }
                $git_log_relpath = $git_log_root['prefix'] . ltrim(str_replace('..', '', $_GET['file'] ?? ''), '/');
                if (!$git_log_relpath) throw new Exception('Missing file path.');
                // %x1F = ASCII unit separator — safe delimiter within commit fields
                $git_log_result = git_run(
                    ['log', '--follow', '--format=%H%x1F%an%x1F%at%x1F%s', '--', $git_log_relpath],
                    $git_log_root['root']
                );
                $commits = [];
                foreach (array_filter(explode("\n", $git_log_result['output'])) as $line) {
                    $p = explode("\x1F", $line, 4);
                    if (count($p) < 3) continue;
                    $commits[] = [
                        'hash'       => trim($p[0]),
                        'short_hash' => substr(trim($p[0]), 0, 8),
                        'author'     => trim($p[1]),
                        'timestamp'  => (int)trim($p[2]),
                        'message'    => trim($p[3] ?? ''),
                    ];
                }
                echo json_encode(['success' => true, 'data' => $commits]);
                break;

            case 'git_file_diff':
                $git_diff_root = find_git_root();
                if (!$git_diff_root) throw new Exception('No git repository found.');
                $git_diff_hash = preg_replace('/[^a-f0-9]/i', '', $_GET['hash'] ?? '');
                if (strlen($git_diff_hash) < 7) throw new Exception('Invalid commit hash.');
                $git_diff_rel  = $git_diff_root['prefix'] . ltrim(str_replace('..', '', $_GET['file'] ?? ''), '/');
                if (!$git_diff_rel) throw new Exception('Missing file path.');
                // Try diff against parent; fall back to show for initial (parentless) commits
                $git_diff_res = git_run(
                    ['diff', '--no-color', $git_diff_hash . '^', $git_diff_hash, '--', $git_diff_rel],
                    $git_diff_root['root']
                );
                if ($git_diff_res['code'] !== 0 || trim($git_diff_res['output']) === '') {
                    $git_diff_res = git_run(
                        ['show', '--no-color', '--format=', '-p', $git_diff_hash, '--', $git_diff_rel],
                        $git_diff_root['root']
                    );
                }
                echo json_encode(['success' => true, 'diff' => $git_diff_res['output']]);
                break;

            case 'git_deleted_files':
                $gdf_root = find_git_root();
                if (!$gdf_root) { echo json_encode(['success' => true, 'data' => []]); break; }
                $gdf_result = git_run(
                    ['log', '--diff-filter=D', '--name-only', '--format=COMMIT:%H' . "\x1F" . '%at' . "\x1F" . '%an' . "\x1F" . '%s'],
                    $gdf_root['root']
                );
                $deleted_files = [];
                $gdf_cur       = null;
                $gdf_prefix    = $gdf_root['prefix'];
                // $rel below has the Space prefix stripped, so it is relative to the Space —
                // and so is the existence check. It used to test PAGES_DIR/<rel>, which for
                // a page inside a Space looked in the wrong directory: a deleted page could
                // be hidden, and one that still existed listed as deleted.
                $gdf_pages     = rtrim($space_dir, '/');
                foreach (explode("\n", $gdf_result['output']) as $raw) {
                    $line = trim($raw);
                    if (!$line) continue;
                    if (str_starts_with($line, 'COMMIT:')) {
                        $parts = explode("\x1F", substr($line, 7), 4);
                        $gdf_cur = count($parts) >= 3 ? [
                            'hash'       => trim($parts[0]),
                            'short_hash' => substr(trim($parts[0]), 0, 8),
                            'timestamp'  => (int)trim($parts[1]),
                            'author'     => trim($parts[2]),
                            'message'    => trim($parts[3] ?? ''),
                        ] : null;
                    } elseif ($gdf_cur) {
                        if ($gdf_prefix !== '' && !str_starts_with($line, $gdf_prefix)) continue;
                        $rel = $gdf_prefix ? substr($line, strlen($gdf_prefix)) : $line;
                        if (!preg_match('/\.(md|drawio|list|chat|json)$/', $rel)) continue;
                        if (file_exists($gdf_pages . '/' . $rel)) continue;
                        if (array_search($rel, array_column($deleted_files, 'path')) === false) {
                            $deleted_files[] = array_merge(['path' => $rel], $gdf_cur);
                        }
                    }
                }
                echo json_encode(['success' => true, 'data' => $deleted_files]);
                break;

            case 'git_restore_deleted':
                $grd_hash = preg_replace('/[^a-f0-9]/i', '', $_POST['hash'] ?? '');
                $grd_rel  = ltrim(str_replace('..', '', $_POST['file'] ?? ''), '/');
                if (strlen($grd_hash) < 7 || !$grd_rel) throw new Exception('Invalid parameters.');
                $grd_root = find_git_root();
                if (!$grd_root) throw new Exception('No git repository found.');
                $grd_gitpath = $grd_root['prefix'] . $grd_rel;
                // Restore from the commit just before the deletion
                $grd_show = git_run(['show', $grd_hash . '^:' . $grd_gitpath], $grd_root['root']);
                if ($grd_show['code'] !== 0) throw new Exception('Could not retrieve file from git history.');
                $grd_dest = sanitize_path($grd_rel);
                if (!$grd_dest) throw new Exception('Invalid file path.');
                $grd_dir = dirname($grd_dest);
                if (!is_dir($grd_dir)) mkdir($grd_dir, 0777, true);
                if (file_put_contents($grd_dest, $grd_show['output']) === false) throw new Exception('Could not write file.');
                $grd_actor = get_current_actor();
                // The index is keyed by the path *relative to the space*. This used to pass
                // the absolute path, which left a junk entry in index.json and the restored
                // page with no id — until the next listing adopted it under a second one.
                if ($indexer->getId($grd_rel) === null) {
                    $indexer->addPage($grd_rel, $grd_actor['uid'] ?? null, $grd_actor['name'] ?? null);
                } else {
                    $indexer->updateModified($grd_rel, $grd_actor['uid'] ?? null, $grd_actor['name'] ?? null);
                }
                // Searchable again straight away, like any other page that appears.
                if ($search_idx) {
                    $grd_body = strtolower(pathinfo($grd_rel, PATHINFO_EXTENSION)) === 'md'
                        ? wiki_fm_body($grd_show['output']) : $grd_show['output'];
                    try { $search_idx->upsertPage(_sidx_space(), $grd_rel, $grd_body); } catch (\Throwable $_e) {}
                }
                $grd_name  = $grd_actor['name'] ?? 'Wiki';
                $grd_email = (AUTHENTICATION_ENABLED && !empty($_SESSION['user']['email'])) ? $_SESSION['user']['email'] : 'wiki@localhost';
                echo json_encode(['success' => true]);
                if (function_exists('fastcgi_finish_request')) fastcgi_finish_request();
                git_auto_commit($grd_dest, $grd_name, $grd_email, 'Restore deleted ' . basename($grd_rel));
                break;

            case 'tree_mtime':
                $idx_file = $space_dir . '/index.json';
                // Size as well as mtime: filemtime has 1-second resolution, so a second index
                // write in the same second as the client's last poll — two tag edits in
                // quick succession — is invisible to mtime alone. Same pairing as file_mtime.
                $idx_exists = file_exists($idx_file);
                echo json_encode(['success' => true,
                                  'mtime' => $idx_exists ? filemtime($idx_file) : 0,
                                  'size'  => $idx_exists ? filesize($idx_file) : 0]);
                break;

            case 'indexfiles':
                $count = $indexer->rebuildIndex($space_dir);
                (new WikiGraph($space_dir, $indexer))->invalidateCache();
                $sqlite_msg = '';
                if ($search_idx) {
                    try {
                        $sp_name = _sidx_space();
                        // If called without a specific space, rebuild everything.
                        if ($sp_name === basename(rtrim(PAGES_DIR, '/'))) {
                            $sqlite_count = $search_idx->rebuildAll();
                        } else {
                            $sqlite_count = $search_idx->rebuildSpace($sp_name);
                        }
                        $sqlite_msg = " SQLite FTS index rebuilt ({$sqlite_count} pages).";
                    } catch (\Throwable $_e) {
                        $sqlite_msg = " SQLite FTS rebuild failed: " . $_e->getMessage();
                    }
                }
                header("Content-Type: text/plain");
                echo "Indexing complete. Found and indexed {$count} pages.{$sqlite_msg}";
                exit;

            case 'admin_reindex':
                if (rtrim($space_dir, '/') === rtrim(PAGES_DIR, '/')) {
                    throw new Exception('A space name is required for reindex.');
                }
                $ri_count = $indexer->rebuildIndex($space_dir);
                (new WikiGraph($space_dir, $indexer))->invalidateCache();
                $ri_sqlite_msg = '';
                $ri_sqlite_count = null;
                $ri_users_cleaned = 0;
                $sp_name = _sidx_space();
                if ($search_idx) {
                    try {
                        $ri_sqlite_count = $search_idx->rebuildSpace($sp_name);
                    } catch (\Throwable $_e) {
                        $ri_sqlite_msg = $_e->getMessage();
                    }
                }
                // Remove stale space references from users.json on every reindex.
                if (defined('WIKI_SYSTEM_DATA') && file_exists(WIKI_SYSTEM_DATA . 'users.json')) {
                    $ri_actual = [];
                    foreach (scandir(PAGES_DIR) as $_rd) {
                        if ($_rd === '.' || $_rd === '..' || $_rd[0] === '.') continue;
                        if (is_dir(rtrim(PAGES_DIR, '/') . '/' . $_rd)) $ri_actual[] = $_rd;
                    }
                    $ri_uf = json_decode(file_get_contents(WIKI_SYSTEM_DATA . 'users.json'), true) ?? ['users' => []];
                    $ri_changed = false;
                    foreach ($ri_uf['users'] as &$ri_user) {
                        if (!isset($ri_user['spaces']) || !is_array($ri_user['spaces'])) continue;
                        $ri_before = $ri_user['spaces'];
                        $ri_user['spaces'] = array_values(array_intersect($ri_user['spaces'], $ri_actual));
                        if ($ri_user['spaces'] !== $ri_before) {
                            $ri_users_cleaned += count($ri_before) - count($ri_user['spaces']);
                            $ri_changed = true;
                        }
                    }
                    unset($ri_user);
                    if ($ri_changed) {
                        file_put_contents(WIKI_SYSTEM_DATA . 'users.json', json_encode($ri_uf, JSON_PRETTY_PRINT));
                    }
                }
                echo json_encode([
                    'success'       => true,
                    'count'         => $ri_count,
                    'sqlite_count'  => $ri_sqlite_count,
                    'sqlite_error'  => $ri_sqlite_msg ?: null,
                    'users_cleaned' => $ri_users_cleaned,
                ]);
                break;

            case 'list_spaces':
                // Runs before anything else the client does on load — in particular
                // before get_start_page — so a fresh install lands in a real Space and
                // its start page is created there rather than at the unreachable root.
                wiki_ensure_default_space();
                $spaces_list = [];
                foreach (scandir(PAGES_DIR) as $_sf) {
                    if ($_sf === '.' || $_sf === '..' || $_sf[0] === '.') continue;
                    if (is_dir(PAGES_DIR . '/' . $_sf)) $spaces_list[] = $_sf;
                }
                sort($spaces_list);
                // Filter by user's allowed spaces (admins see all).
                if (AUTHENTICATION_ENABLED) {
                    $_ls_allowed = actor_spaces_filter(get_current_role(), $ai_auth_user);
                    if ($_ls_allowed !== null) {
                        $spaces_list = array_values(array_filter($spaces_list, fn($s) => in_array($s, $_ls_allowed, true)));
                    }
                }
                // `readonly` rides along as a separate array so `data` stays a plain
                // list of names for its nine existing callers. Every client needs the
                // flag, not just admins: it drives the frozen-space UI.
                $_ls_readonly = array_values(array_filter($spaces_list, 'wiki_space_is_readonly'));
                $_ls_fm_edit  = array_values(array_filter($spaces_list,
                    fn($s) => wiki_space_fm_edit($s) === 'manual'));
                $_ls_fm_stamp = array_values(array_filter($spaces_list,
                    fn($s) => wiki_space_fm_autostamp($s) === 'on'));
                $_ls_fm_tags = array_values(array_filter($spaces_list,
                    fn($s) => wiki_space_fm_tags_sync($s) === 'on'));
                $_ls_out = ['success' => true, 'data' => $spaces_list,
                            'readonly' => $_ls_readonly, 'fm_edit' => $_ls_fm_edit,
                            'fm_autostamp' => $_ls_fm_stamp, 'fm_tags_sync' => $_ls_fm_tags];
                // What the New Space dialog starts from, for the roles that see it.
                if (in_array(get_current_role(), ['admin', 'editor'], true)) {
                    $_ls_out['space_defaults'] = wiki_space_defaults();
                }
                echo json_encode($_ls_out);
                break;

            case 'get_all_tags':
                // Scan index.json across all accessible spaces and return the union of all tags.
                $_gt_spaces = [];
                foreach (scandir(PAGES_DIR) as $_gt_sf) {
                    if ($_gt_sf === '.' || $_gt_sf === '..' || $_gt_sf[0] === '.') continue;
                    if (is_dir(rtrim(PAGES_DIR, '/') . '/' . $_gt_sf)) $_gt_spaces[] = $_gt_sf;
                }
                if (AUTHENTICATION_ENABLED) {
                    $_gt_allowed = actor_spaces_filter(get_current_role(), $ai_auth_user);
                    if ($_gt_allowed !== null) {
                        $_gt_spaces = array_filter($_gt_spaces, fn($s) => in_array($s, $_gt_allowed, true));
                    }
                }
                $_gt_tags = [];
                foreach ($_gt_spaces as $_gt_sp) {
                    $_gt_idx = rtrim(PAGES_DIR, '/') . '/' . $_gt_sp . '/index.json';
                    if (!file_exists($_gt_idx)) continue;
                    $_gt_data = json_decode(file_get_contents($_gt_idx), true) ?? [];
                    foreach ($_gt_data as $_gt_entry) {
                        if (!empty($_gt_entry['tags']) && is_array($_gt_entry['tags'])) {
                            foreach ($_gt_entry['tags'] as $_gt_tag) {
                                $_gt_tags[$_gt_tag] = true;
                            }
                        }
                    }
                }
                $_gt_list = array_keys($_gt_tags);
                sort($_gt_list, SORT_STRING | SORT_FLAG_CASE);
                echo json_encode(['success' => true, 'data' => $_gt_list]);
                break;

            case 'get_tag_cloud':
                // Like get_all_tags but returns [{tag, count}] sorted by tag name.
                $_tc_spaces = [];
                foreach (scandir(PAGES_DIR) as $_tc_sf) {
                    if ($_tc_sf === '.' || $_tc_sf === '..' || $_tc_sf[0] === '.') continue;
                    if (is_dir(rtrim(PAGES_DIR, '/') . '/' . $_tc_sf)) $_tc_spaces[] = $_tc_sf;
                }
                if (AUTHENTICATION_ENABLED) {
                    $_tc_allowed = actor_spaces_filter(get_current_role(), $ai_auth_user);
                    if ($_tc_allowed !== null) {
                        $_tc_spaces = array_values(array_filter($_tc_spaces, fn($s) => in_array($s, $_tc_allowed, true)));
                    }
                }
                // `branches` adds, for every term that has nested tags below it
                // (`Finance` for `Finance/Budget`), how many distinct pages carry it or
                // anything under it — the cloud's grouped view. Summing the children's
                // counts would count a page tagged with two of them twice.
                $_tc_counts = [];
                $_tc_under  = [];   // lc term => ['tag' => spelling, 'pages' => n]
                foreach ($_tc_spaces as $_tc_sp) {
                    $_tc_idx = rtrim(PAGES_DIR, '/') . '/' . $_tc_sp . '/index.json';
                    if (!file_exists($_tc_idx)) continue;
                    $_tc_data = json_decode(file_get_contents($_tc_idx), true) ?? [];
                    foreach ($_tc_data as $_tc_entry) {
                        if (!empty($_tc_entry['tags']) && is_array($_tc_entry['tags'])) {
                            $_tc_seen = [];
                            foreach ($_tc_entry['tags'] as $_tc_tag) {
                                $_tc_counts[$_tc_tag] = ($_tc_counts[$_tc_tag] ?? 0) + 1;
                                $_tc_acc = '';
                                foreach (explode('/', (string)$_tc_tag) as $_tc_seg) {
                                    $_tc_acc = $_tc_acc === '' ? $_tc_seg : $_tc_acc . '/' . $_tc_seg;
                                    $_tc_seen[wiki_tax_lc($_tc_acc)] = $_tc_acc;
                                }
                            }
                            foreach ($_tc_seen as $_tc_lc => $_tc_sp_tag) {
                                if (!isset($_tc_under[$_tc_lc])) $_tc_under[$_tc_lc] = ['tag' => $_tc_sp_tag, 'pages' => 0];
                                $_tc_under[$_tc_lc]['pages']++;
                            }
                        }
                    }
                }
                ksort($_tc_counts, SORT_STRING | SORT_FLAG_CASE);
                $_tc_result = [];
                $_tc_parents = [];
                foreach ($_tc_counts as $_tc_tag => $_tc_n) {
                    $_tc_result[] = ['tag' => $_tc_tag, 'count' => $_tc_n];
                    $_tc_segs = explode('/', (string)$_tc_tag);
                    while (count($_tc_segs) > 1) {
                        array_pop($_tc_segs);
                        $_tc_parents[wiki_tax_lc(implode('/', $_tc_segs))] = true;
                    }
                }
                // `folders` names the branches that are taxonomy folders. A folder groups and
                // is never a tag itself, so the cloud opens it rather than showing only its name.
                $_tc_branches = [];
                $_tc_folders  = [];
                $_tc_tree     = wiki_tax_index();
                foreach (array_keys($_tc_parents) as $_tc_lc) {
                    if (isset($_tc_under[$_tc_lc])) $_tc_branches[] = $_tc_under[$_tc_lc];
                    if (!empty($_tc_tree[$_tc_lc]['heading'])) $_tc_folders[] = $_tc_lc;
                }
                echo json_encode(['success' => true, 'data' => $_tc_result, 'branches' => $_tc_branches, 'folders' => $_tc_folders]);
                break;

            case 'get_taxonomy':
                // The tree, the mode and how often each term is used — counted only in the
                // Spaces this actor may see. The tree itself is wiki-wide by design.
                $_tx_allowed = AUTHENTICATION_ENABLED ? actor_spaces_filter(get_current_role(), $ai_auth_user) : null;
                $_tx_counts = [];
                foreach (wiki_tax_usage($_tx_allowed) as $_tx_lc => $_tx_u) $_tx_counts[$_tx_lc] = $_tx_u['count'];
                echo json_encode(['success' => true, 'mode' => wiki_tax_mode(), 'nodes' => wiki_tax_nodes(),
                                  'counts' => (object)$_tx_counts]);
                break;

            case 'admin_taxonomy':
                $_tx_counts = [];
                foreach (wiki_tax_usage() as $_tx_lc => $_tx_u) $_tx_counts[$_tx_lc] = $_tx_u['count'];
                echo json_encode(['success' => true, 'mode' => wiki_tax_mode(), 'nodes' => wiki_tax_nodes(),
                                  'counts' => (object)$_tx_counts, 'unclassified' => wiki_tax_unclassified(),
                                  // Pages using each value of each bound field, from the blocks.
                                  'field_counts' => (object)wiki_tax_field_usage(),
                                  // List values naming each item (lc path), and the list fields
                                  // taking their values from each folder (taxonomy_lists.php).
                                  'list_counts'  => (object)wiki_tax_list_usage(),
                                  'list_refs'    => (object)wiki_tax_list_refs(),
                                  // Folders inside an item, from before that was refused.
                                  'misplaced' => wiki_tax_misplaced_folders()]);
                break;

            case 'admin_taxonomy_mode':
                $_tx_mode = (string)($_POST['mode'] ?? '');
                if (!in_array($_tx_mode, WIKI_TAX_MODES, true)) throw new Exception('Unknown mode.');
                if (!wiki_setting_set('taxonomy_mode', $_tx_mode)) {
                    throw new Exception('Could not save the setting — is WIKI_SYSTEM_DATA writable?');
                }
                echo json_encode(['success' => true, 'mode' => $_tx_mode]);
                break;

            case 'admin_taxonomy_node':
                @set_time_limit(300);   // a rename rewrites the tags of every Space
                try {
                    $_tx_res = wiki_tax_op((string)($_POST['op'] ?? ''), $_POST);
                } catch (WikiTaxonomyException $e) {
                    echo json_encode(['success' => false, 'message' => $e->getMessage()]);
                    break;
                }
                echo json_encode(['success' => true, 'rewritten' => $_tx_res['rewritten'], 'nodes' => wiki_tax_nodes()]);
                break;

            case 'admin_taxonomy_adopt':
                try { $_tx_n = wiki_tax_adopt(); }
                catch (WikiTaxonomyException $e) { echo json_encode(['success' => false, 'message' => $e->getMessage()]); break; }
                echo json_encode(['success' => true, 'added' => $_tx_n]);
                break;

            case 'admin_taxonomy_import':
                // Two passes, like a space merge: dry_run validates and reports what the
                // import would do, and only a second request replaces the tree.
                $_tx_chk = wiki_tax_import_check((string)($_POST['data'] ?? ''));
                $_tx_out = ['terms' => $_tx_chk['terms'], 'errors' => $_tx_chk['errors'],
                            'unclassified' => $_tx_chk['unclassified'], 'current' => count(wiki_tax_index())];
                if ($_tx_chk['errors']) {
                    echo json_encode(['success' => false, 'message' => 'The file is not a valid taxonomy.'] + $_tx_out);
                    break;
                }
                if (!empty($_POST['dry_run'])) {
                    echo json_encode(['success' => true, 'dry_run' => true] + $_tx_out);
                    break;
                }
                try { wiki_tax_import($_tx_chk['nodes']); }
                catch (WikiTaxonomyException $e) { echo json_encode(['success' => false, 'message' => $e->getMessage()]); break; }
                echo json_encode(['success' => true] + $_tx_out);
                break;

            case 'rename_space':
                $rs_old = trim($_POST['old_name'] ?? '');
                $rs_new = trim($_POST['new_name'] ?? '');
                if ($rs_old === '' || $rs_new === '') throw new Exception('Space name cannot be empty.');
                $rs_safe_old = basename($rs_old);
                $rs_safe_new = basename($rs_new);
                if ($rs_safe_old !== $rs_old || $rs_safe_new !== $rs_new) throw new Exception('Invalid characters in space name.');
                if ($rs_safe_new[0] === '.') throw new Exception('Space name cannot start with a dot.');
                if ($rs_safe_new === WIKI_TAX_FILE) throw new Exception('That name is reserved for the taxonomy.');
                if ($rs_safe_old === $rs_safe_new) { echo json_encode(['success' => true]); break; }
                $rs_old_dir = PAGES_DIR . '/' . $rs_safe_old;
                $rs_new_dir = PAGES_DIR . '/' . $rs_safe_new;
                if (!is_dir($rs_old_dir)) throw new Exception('Space not found.');
                if (is_dir($rs_new_dir)) throw new Exception('A space with that name already exists.');
                if (!rename($rs_old_dir, $rs_new_dir)) throw new Exception('Could not rename space directory.');
                // Update spaces arrays in users.json so access rights are preserved
                if (defined('WIKI_SYSTEM_DATA') && file_exists(WIKI_SYSTEM_DATA . 'users.json')) {
                    $rs_uf = json_decode(file_get_contents(WIKI_SYSTEM_DATA . 'users.json'), true) ?? ['users' => []];
                    $rs_changed = false;
                    foreach ($rs_uf['users'] as &$rs_user) {
                        if (!isset($rs_user['spaces']) || !is_array($rs_user['spaces'])) continue;
                        $rs_idx = array_search($rs_safe_old, $rs_user['spaces'], true);
                        if ($rs_idx !== false) {
                            $rs_user['spaces'][$rs_idx] = $rs_safe_new;
                            $rs_changed = true;
                        }
                    }
                    unset($rs_user);
                    if ($rs_changed) {
                        file_put_contents(WIKI_SYSTEM_DATA . 'users.json', json_encode($rs_uf, JSON_PRETTY_PRINT));
                    }
                }
                if ($search_idx) {
                    try { $search_idx->renameSpace($rs_safe_old, $rs_safe_new); } catch (\Throwable $_e) {}
                }
                // Per-space settings are keyed by name, so they have to follow it.
                wiki_space_settings_rename($rs_safe_old, $rs_safe_new);
                wiki_workflows_space_renamed($rs_safe_old, $rs_safe_new);
                // Page generators name Spaces too — in their state and in a template's generator_source.
                wiki_gen_space_renamed($rs_safe_old, $rs_safe_new);
                // So is the external-change stamp: without this the renamed space
                // starts with no stamp (one needless full scan) and the old one is
                // left behind forever, one more with every rename.
                $rs_stamp_old = index_sync_stamp_path($rs_old_dir);
                $rs_stamp_new = index_sync_stamp_path($rs_new_dir);
                if ($rs_stamp_old && $rs_stamp_new && is_file($rs_stamp_old)) {
                    @rename($rs_stamp_old, $rs_stamp_new);
                }
                if ($rs_stamp_old) @unlink($rs_stamp_old . '.lock');
                echo json_encode(['success' => true]);
                break;

            case 'create_space':
                $new_space_name = trim($_POST['name'] ?? '');
                if ($new_space_name === '') throw new Exception('Space name cannot be empty.');
                $safe_space_name = basename($new_space_name);
                if ($safe_space_name !== $new_space_name) throw new Exception('Invalid characters in space name.');
                if ($safe_space_name[0] === '.') throw new Exception('Space name cannot start with a dot.');
                if ($safe_space_name === WIKI_TAX_FILE) throw new Exception('That name is reserved for the taxonomy.');
                $new_space_dir = PAGES_DIR . '/' . $safe_space_name;
                if (is_dir($new_space_dir)) throw new Exception('A space with that name already exists.');
                // Chosen in the same dialog as the name, which starts from the wiki's
                // defaults for new Spaces (wiki_space_defaults). A setting the request
                // does not name gets the default too, so a caller that predates a setting
                // — or a script — still produces a Space the admin configured for.
                // Validated before anything is created, so a bad value cannot leave a
                // half-made Space behind.
                //
                // Skills is the admin's alone: switching it on exposes the wiki-wide
                // skills in that Space, and every other route to it is an admin action.
                // An editor's Space gets the default, whatever the request says.
                $cs_policy = wiki_space_defaults();
                foreach (['fm_edit', 'fm_autostamp', 'fm_tags_sync', 'memory', 'skills'] as $cs_k) {
                    if ($cs_k === 'skills' && get_current_role() !== 'admin') continue;
                    if (isset($_POST[$cs_k])) $cs_policy[$cs_k] = trim((string)$_POST[$cs_k]);
                }
                try {
                    $cs_policy = wiki_space_policy_normalize($cs_policy);
                } catch (InvalidArgumentException $e) {
                    throw new Exception($e->getMessage());
                }
                if (!mkdir($new_space_dir, 0755)) throw new Exception('Could not create space directory.');
                // Saved before the scaffold, which reads them: with stamping on, the start
                // page is stamped as it is written. All-off writes nothing, so a Space
                // created that way has no record in spaces.json at all. Memory and skills
                // are only the settings: their folders appear on first use.
                wiki_space_policy_set($safe_space_name, $cs_policy);
                // Start page + a copy of the app templates (see wiki_scaffold_space).
                $actor = get_current_actor();
                wiki_scaffold_space($new_space_dir, $actor['uid'] ?? null, $actor['name'] ?? null);
                echo json_encode(['success' => true,
                                  'fm_edit' => wiki_space_fm_edit($safe_space_name),
                                  'fm_autostamp' => wiki_space_fm_autostamp($safe_space_name),
                                  'fm_tags_sync' => wiki_space_fm_tags_sync($safe_space_name),
                                  'memory' => wiki_space_memory($safe_space_name),
                                  'skills' => wiki_space_skills($safe_space_name)]);
                break;

            case 'admin_ai_builtin_instructions':
                // What an AI user is actually told, before its own system prompt. Built
                // by the same functions the live requests use, so this cannot drift from
                // what is really sent — which is the only reason it is worth showing.
                $bi_space = trim($_GET['sample_space'] ?? '');
                if ($bi_space === '') {
                    foreach (scandir(PAGES_DIR) as $bi_f) {
                        if ($bi_f === '.' || $bi_f === '..' || $bi_f[0] === '.') continue;
                        if (is_dir(rtrim(PAGES_DIR, '/') . '/' . $bi_f)) { $bi_space = $bi_f; break; }
                    }
                }
                if ($bi_space === '') $bi_space = 'Main';
                $bi_actor = get_current_actor()['name'] ?? 'Alice';
                // The memory block is part of what this AI is told, so the preview has to
                // carry it — and it depends on the AI being edited, which the form knows
                // and the server does not. Passed in rather than guessed: a preview that
                // shows a memory listing to an AI that does not learn is a different lie
                // from the one showing nothing to an AI that does.
                $bi_dir = rtrim(PAGES_DIR, '/') . '/' . $bi_space;
                $bi_ix  = is_dir($bi_dir) ? new PageIndexer($bi_dir) : null;
                $bi_cfg = ['memory' => in_array($_GET['memory'] ?? '', ['on', 'off'], true)
                                       ? (string)$_GET['memory'] : '',
                           'skills' => in_array($_GET['skills'] ?? '', ['on', 'off'], true)
                                       ? (string)$_GET['skills'] : ''];
                $bi_mem = wiki_ai_memory_enabled($bi_cfg) && wiki_space_dir_memory($bi_dir);
                echo json_encode([
                    'success' => true,
                    'space'   => $bi_space,
                    'chat'    => wiki_chat_context_prompt($bi_space, 'Standup', 'Team', $bi_dir, $bi_ix, $bi_cfg),
                    'job'     => wiki_job_context_prompt($bi_space, 'Team', $bi_actor, $bi_dir, $bi_ix, $bi_cfg),
                    'tools'   => array_map(
                        fn($t) => ['name' => $t['name'], 'description' => $t['description']],
                        wiki_tool_definitions($bi_mem, wiki_skills_active($bi_dir, $bi_cfg))),
                ]);
                break;

            case 'admin_set_space_fm_tags_sync':
                $sts_name = basename(trim($_POST['space_name'] ?? ''));
                $sts_mode = trim($_POST['mode'] ?? 'off');
                if ($sts_name === '' || !is_dir(PAGES_DIR . '/' . $sts_name)) throw new Exception('No such space.');
                if (!in_array($sts_mode, ['off', 'on'], true)) throw new Exception('Unknown mode.');
                if (!wiki_space_set_fm_tags_sync($sts_name, $sts_mode)) {
                    throw new Exception('Could not save the setting — is WIKI_SYSTEM_DATA writable?');
                }
                wiki_audit_log('update', 'success', ['object' => 'spaces.json',
                    'object_type' => 'setting', 'change_type' => 'frontmatter_tags_sync',
                    'object_category' => 'settings', 'value' => $sts_name . '=' . $sts_mode]);
                echo json_encode(['success' => true, 'space' => $sts_name, 'mode' => $sts_mode]);
                break;

            case 'sync_fm_tags':
                // The notice's "write to front matter": put the page's tags that its block
                // lacks into the block. Additive only — the block's own extra tags are the
                // other half of the notice, and only the person can decide about those.
                $sft_rel = ltrim(str_replace('..', '', (string)($_POST['file'] ?? '')), '/');
                $sft_abs = sanitize_path($sft_rel);
                if (strtolower(pathinfo($sft_rel, PATHINFO_EXTENSION)) !== 'md' || !is_file($sft_abs)) {
                    throw new Exception('Not a Markdown page.');
                }
                if (wiki_space_dir_fm_tags_sync($space_dir) !== 'on') {
                    throw new Exception('This Space does not keep tags in front matter.');
                }
                $sft_id = $indexer->getId($sft_rel);
                if ($sft_id === null) throw new Exception('Page not found in the index.');
                wiki_fm_tags_apply($sft_abs, $indexer->getTags($sft_id), []);
                clearstatcache(true, $sft_abs);
                $sft_raw = (string)file_get_contents($sft_abs);
                if ($indexer->getGitCommit($sft_rel, true)) {
                    $sft_actor = get_current_actor();
                    git_auto_commit($sft_abs, $sft_actor['name'] ?? 'Wiki',
                        (AUTHENTICATION_ENABLED && !empty($_SESSION['user']['email'])) ? $_SESSION['user']['email'] : 'wiki@localhost',
                        'Tags: ' . $sft_rel);
                }
                echo json_encode(['success' => true, 'size' => strlen($sft_raw), 'lastUpdated' => filemtime($sft_abs),
                                  'frontmatter' => wiki_fm_ordered(wiki_fm_split($sft_raw)['meta']) ?: null,
                                  'frontmatter_nested' => wiki_fm_nested_keys($sft_raw) ?: null,
                                  'frontmatter_managed' => wiki_fm_managed_keys($space_dir) ?: null]);
                break;

            case 'admin_set_space_fm_autostamp':
                $sas_name = basename(trim($_POST['space_name'] ?? ''));
                $sas_mode = trim($_POST['mode'] ?? 'off');
                if ($sas_name === '' || !is_dir(PAGES_DIR . '/' . $sas_name)) throw new Exception('No such space.');
                if (!in_array($sas_mode, WIKI_FM_AUTOSTAMP_MODES, true)) throw new Exception('Unknown stamping mode.');
                if (!wiki_space_set_fm_autostamp($sas_name, $sas_mode)) {
                    throw new Exception('Could not save the setting — is WIKI_SYSTEM_DATA writable?');
                }
                wiki_audit_log('update', 'success', ['object' => 'spaces.json',
                    'object_type' => 'setting', 'change_type' => 'frontmatter_autostamp',
                    'object_category' => 'settings', 'value' => $sas_name . '=' . $sas_mode]);
                echo json_encode(['success' => true, 'space' => $sas_name, 'mode' => $sas_mode]);
                break;

            case 'admin_set_space_fm_edit':
                $sfm_name = basename(trim($_POST['space_name'] ?? ''));
                $sfm_mode = trim($_POST['mode'] ?? 'off');
                if ($sfm_name === '' || !is_dir(PAGES_DIR . '/' . $sfm_name)) throw new Exception('No such space.');
                if (!in_array($sfm_mode, WIKI_FM_EDIT_MODES, true)) throw new Exception('Unknown metadata mode.');
                if (!wiki_space_set_fm_edit($sfm_name, $sfm_mode)) {
                    throw new Exception('Could not save the setting — is WIKI_SYSTEM_DATA writable?');
                }
                wiki_audit_log('update', 'success', ['object' => 'spaces.json',
                    'object_type' => 'setting', 'change_type' => 'frontmatter_edit',
                    'object_category' => 'settings', 'value' => $sfm_name . '=' . $sfm_mode]);
                echo json_encode(['success' => true, 'space' => $sfm_name, 'mode' => $sfm_mode]);
                break;

            // ── Skills (skills.php) ────────────────────────────────────────────────
            //
            // Both stores are managed here: '' is wiki-wide (WIKI_SYSTEM_DATA/skills), any
            // other `scope` is a Space's skills/ folder. Admin-only, like every action in
            // this group; the path guard in sanitize_path() is what keeps everyone else out
            // of a Space's folder by the ordinary page actions.
            case 'admin_set_space_skills':
                $sss_name = basename(trim($_POST['space_name'] ?? ''));
                $sss_on   = ($_POST['skills'] ?? '0') === '1';
                if ($sss_name === '' || !is_dir(PAGES_DIR . '/' . $sss_name)) throw new Exception('No such space.');
                if (!wiki_space_set_skills($sss_name, $sss_on)) {
                    throw new Exception('Could not save the setting — is WIKI_SYSTEM_DATA writable?');
                }
                wiki_audit_log('update', 'success', ['object' => 'spaces.json',
                    'object_type' => 'setting', 'change_type' => 'ai_skills',
                    'object_category' => 'settings', 'value' => $sss_name . '=' . ($sss_on ? '1' : '0')]);
                echo json_encode(['success' => true, 'space' => $sss_name, 'skills' => $sss_on]);
                break;

            case 'admin_ai_skills_settings':
                // The house default for "does this AI User use skills". On unless set —
                // see wiki_ai_skills_enabled() for why that differs from memory.
                if (isset($_POST['enabled'])) {
                    $ais_on = in_array($_POST['enabled'], ['1', 'true'], true);
                    if (!wiki_setting_set('ai_skills_default', $ais_on)) {
                        throw new Exception('Could not save the setting — is WIKI_SYSTEM_DATA writable?');
                    }
                    wiki_audit_log('update', 'success', ['object' => 'settings.json',
                        'object_type' => 'setting', 'change_type' => 'ai_skills_default',
                        'value' => $ais_on ? '1' : '0']);
                }
                echo json_encode(['success' => true, 'enabled' => (bool)wiki_setting('ai_skills_default', true)]);
                break;

            case 'admin_skills_list':
                // One store's skills, invalid ones included (with their reasons), and for
                // each the shadowing that applies: a wiki-wide skill lists the Spaces whose
                // own skill of that name replaces it; a Space skill says it replaces one.
                $skl_scope = trim((string)($_GET['scope'] ?? ''));
                [$skl_base, $skl_err] = wiki_skill_scope_base($skl_scope);
                if ($skl_base === null) throw new Exception('No such space.');
                $skl_spaces = [];
                foreach (scandir(PAGES_DIR) ?: [] as $skl_f) {
                    if ($skl_f === '.' || $skl_f === '..' || $skl_f[0] === '.') continue;
                    if (!is_dir(rtrim(PAGES_DIR, '/') . '/' . $skl_f)) continue;
                    $skl_spaces[] = ['name' => $skl_f, 'skills' => wiki_space_skills($skl_f)];
                }
                $skl_global_names = array_column(array_filter(wiki_skills_scan(wiki_skills_global_dir(), 'wiki'),
                                                              fn($s) => $s['valid']), 'name');
                $skl_out = [];
                foreach (wiki_skills_scan($skl_base, $skl_scope === '' ? 'wiki' : 'space') as $s) {
                    $row = ['name' => $s['name'], 'folder' => $s['folder'], 'description' => $s['description'],
                            'valid' => $s['valid'], 'errors' => $s['errors'], 'updated' => $s['updated'],
                            'files' => count(wiki_skill_files($s['dir']))];
                    if ($skl_scope === '') {
                        $row['shadowed_in'] = [];
                        foreach ($skl_spaces as $sp) {
                            $own = rtrim(PAGES_DIR, '/') . '/' . $sp['name'] . '/' . WIKI_SKILLS_DIR . '/' . $s['name'] . '/' . WIKI_SKILL_FILE;
                            if ($s['valid'] && is_file($own) && !wiki_skill_validate((string)file_get_contents($own), $s['name'])) {
                                $row['shadowed_in'][] = $sp['name'];
                            }
                        }
                    } else {
                        $row['overrides'] = $s['valid'] && in_array($s['name'], $skl_global_names, true);
                    }
                    $skl_out[] = $row;
                }
                // Loose files at the top of a Space's skills/ are not skills — most likely
                // content from before the folder name was reserved, which editors can no
                // longer change. Named here so an administrator can move them out.
                $skl_stray = [];
                if ($skl_scope !== '' && is_dir($skl_base)) {
                    foreach (scandir($skl_base) ?: [] as $skl_sf) {
                        if ($skl_sf[0] !== '.' && is_file($skl_base . '/' . $skl_sf)) $skl_stray[] = $skl_sf;
                    }
                }
                echo json_encode([
                    'success'  => true,
                    'scope'    => $skl_scope,
                    'stray'    => $skl_stray,
                    'skills'   => $skl_out,
                    'spaces'   => $skl_spaces,
                    'default'  => (bool)wiki_setting('ai_skills_default', true),
                    'template' => wiki_skill_template('new-skill'),
                    'can_zip'  => class_exists('ZipArchive'),
                    'can_git'  => function_exists('proc_open'),
                ]);
                break;

            case 'admin_skill_get':
                $skg_scope = trim((string)($_GET['scope'] ?? ''));
                $skg_name  = basename(trim((string)($_GET['name'] ?? '')));
                [$skg_base] = wiki_skill_scope_base($skg_scope);
                if ($skg_base === null) throw new Exception('No such space.');
                if ($skg_name === '' || $skg_name[0] === '.') throw new Exception('No such skill.');
                $skg_dir = $skg_base . '/' . $skg_name;
                if (!is_dir($skg_dir)) throw new Exception('No such skill.');
                $skg_file = $skg_dir . '/' . WIKI_SKILL_FILE;
                echo json_encode([
                    'success' => true,
                    'name'    => $skg_name,
                    'content' => is_file($skg_file) ? (string)file_get_contents($skg_file) : '',
                    'files'   => wiki_skill_files($skg_dir),
                    'path'    => $skg_scope === '' ? null : WIKI_SKILLS_DIR . '/' . $skg_name . '/' . WIKI_SKILL_FILE,
                ]);
                break;

            case 'admin_skill_save':
                // Create, edit or rename one skill. The folder follows the `name` in the
                // front matter — the spec requires the two to agree, and letting them
                // drift apart is how a skill becomes unreachable by the name it shows.
                $sks_scope   = trim((string)($_POST['scope'] ?? ''));
                $sks_orig    = basename(trim((string)($_POST['original'] ?? '')));
                $sks_content = str_replace("\r\n", "\n", (string)($_POST['content'] ?? ''));
                [$sks_base] = wiki_skill_scope_base($sks_scope);
                if ($sks_base === null) throw new Exception('No such space.');
                if ($sks_scope !== '' && wiki_space_is_readonly(basename($sks_scope))) {
                    throw new Exception('The space "' . basename($sks_scope) . '" is read-only.');
                }
                $sks_errs = wiki_skill_validate($sks_content, null);
                if ($sks_errs) {
                    echo json_encode(['success' => false, 'errors' => $sks_errs,
                                      'message' => implode(' ', array_column($sks_errs, 'message'))]);
                    break;
                }
                $sks_name = wiki_skill_parse($sks_content)['name'];
                $sks_dir  = $sks_base . '/' . $sks_name;
                if ($sks_orig !== '' && ($sks_orig[0] === '.' || !is_dir($sks_base . '/' . $sks_orig))) {
                    throw new Exception('No such skill.');
                }
                if ($sks_name !== $sks_orig && is_dir($sks_dir)) {
                    throw new Exception('A skill called "' . $sks_name . '" already exists here.');
                }
                if (!is_dir($sks_base) && !@mkdir($sks_base, 0755, true)) throw new Exception('Could not create the skills folder.');
                $sks_created = $sks_orig === '';
                if (!$sks_created && $sks_orig !== $sks_name) {
                    if (!@rename($sks_base . '/' . $sks_orig, $sks_dir)) throw new Exception('Could not rename the skill.');
                } elseif ($sks_created && !@mkdir($sks_dir, 0755, true)) {
                    throw new Exception('Could not create the skill.');
                }
                if (@file_put_contents($sks_dir . '/' . WIKI_SKILL_FILE, $sks_content) === false) {
                    throw new Exception('Could not write the skill.');
                }
                if ($sks_scope !== '') {
                    $sks_space = rtrim(PAGES_DIR, '/') . '/' . basename($sks_scope);
                    $sks_ix    = new PageIndexer($sks_space);
                    $sks_actor = get_current_actor();
                    if (!$sks_created && $sks_orig !== $sks_name) {
                        $sks_ix->updateFolderPath(WIKI_SKILLS_DIR . '/' . $sks_orig, WIKI_SKILLS_DIR . '/' . $sks_name);
                    }
                    wiki_skill_reindex($sks_ix, $sks_space, WIKI_SKILLS_DIR . '/' . $sks_name, $sks_actor);
                }
                wiki_audit_log($sks_created ? 'create' : 'update', 'success', [
                    'object' => ($sks_scope === '' ? 'wiki:' : $sks_scope . ':') . WIKI_SKILLS_DIR . '/' . $sks_name,
                    'object_type' => 'skill', 'object_category' => 'skills', 'api_action' => 'admin_skill_save']
                    + ($sks_orig !== '' && $sks_orig !== $sks_name ? ['old_object' => $sks_orig] : []));
                echo json_encode(['success' => true, 'name' => $sks_name, 'created' => $sks_created]);
                if ($sks_scope !== '') {
                    if (function_exists('fastcgi_finish_request')) fastcgi_finish_request();
                    git_auto_commit($sks_space . '/' . WIKI_SKILLS_DIR, $sks_actor['name'] ?? 'Wiki',
                        (AUTHENTICATION_ENABLED && !empty($_SESSION['user']['email'])) ? $_SESSION['user']['email'] : 'wiki@localhost',
                        ($sks_created ? 'Create skill ' : 'Update skill ') . $sks_name, $sks_space);
                }
                break;

            case 'admin_skill_delete':
                $skd_scope = trim((string)($_POST['scope'] ?? ''));
                $skd_name  = basename(trim((string)($_POST['name'] ?? '')));
                [$skd_base] = wiki_skill_scope_base($skd_scope);
                if ($skd_base === null) throw new Exception('No such space.');
                if ($skd_name === '' || $skd_name[0] === '.' || !is_dir($skd_base . '/' . $skd_name)) throw new Exception('No such skill.');
                if ($skd_scope !== '' && wiki_space_is_readonly(basename($skd_scope))) {
                    throw new Exception('The space "' . basename($skd_scope) . '" is read-only.');
                }
                _wiki_skill_rmtree($skd_base . '/' . $skd_name);
                if (is_dir($skd_base . '/' . $skd_name)) throw new Exception('Could not delete the skill.');
                if ($skd_scope !== '') {
                    $skd_space = rtrim(PAGES_DIR, '/') . '/' . basename($skd_scope);
                    wiki_skill_reindex(new PageIndexer($skd_space), $skd_space, WIKI_SKILLS_DIR . '/' . $skd_name);
                }
                wiki_audit_log('delete', 'success', [
                    'object' => ($skd_scope === '' ? 'wiki:' : $skd_scope . ':') . WIKI_SKILLS_DIR . '/' . $skd_name,
                    'object_type' => 'skill', 'object_category' => 'skills', 'api_action' => 'admin_skill_delete']);
                echo json_encode(['success' => true]);
                if ($skd_scope !== '') {
                    if (function_exists('fastcgi_finish_request')) fastcgi_finish_request();
                    $skd_actor = get_current_actor();
                    git_auto_commit($skd_space . '/' . WIKI_SKILLS_DIR, $skd_actor['name'] ?? 'Wiki',
                        (AUTHENTICATION_ENABLED && !empty($_SESSION['user']['email'])) ? $_SESSION['user']['email'] : 'wiki@localhost',
                        'Delete skill ' . $skd_name, $skd_space);
                }
                break;

            case 'admin_skill_import_stage':
                // Step one of an import: fetch or unpack into a staging folder (through the
                // one filter both sources share) and report what is in it. Nothing reaches
                // a store until admin_skill_import_commit names what to keep.
                $ski_source = (string)($_POST['source'] ?? '');
                [$ski_id, $ski_stage] = wiki_skill_import_new();
                try {
                    if ($ski_source === 'zip') {
                        $ski_up = $_FILES['file'] ?? null;
                        if (!$ski_up || ($ski_up['error'] ?? UPLOAD_ERR_NO_FILE) !== UPLOAD_ERR_OK || !is_uploaded_file($ski_up['tmp_name'])) {
                            throw new Exception('No zip file was received.');
                        }
                        $ski_res = wiki_skill_import_unzip($ski_up['tmp_name'], $ski_stage);
                        $ski_from = basename((string)$ski_up['name']);
                    } elseif ($ski_source === 'repo') {
                        $ski_repo = wiki_skill_parse_repo((string)($_POST['url'] ?? ''), (string)($_POST['branch'] ?? ''),
                                                          (string)($_POST['path'] ?? ''));
                        $ski_res  = wiki_skill_import_git($ski_repo['url'], $ski_repo['branch'], $ski_repo['path'], $ski_stage);
                        $ski_from = $ski_repo['url'] . ($ski_repo['path'] !== '' ? ' — ' . $ski_repo['path'] : '');
                    } else {
                        throw new Exception('Unknown import source.');
                    }
                    $ski_found = wiki_skill_import_scan($ski_stage, $ski_res['dropped']);
                    if (!$ski_found) throw new Exception('No SKILL.md was found in that ' . ($ski_source === 'zip' ? 'archive.' : 'repository.'));
                    file_put_contents($ski_stage . '/meta.json', json_encode(['from' => $ski_from, 'dropped' => $ski_res['dropped']]));
                } catch (\Throwable $ski_e) {
                    _wiki_skill_rmtree($ski_stage);
                    throw $ski_e;
                }
                echo json_encode(['success' => true, 'import_id' => $ski_id, 'from' => $ski_from, 'skills' => $ski_found]);
                break;

            case 'admin_skill_import_commit':
                $skc_stage = wiki_skill_import_dir((string)($_POST['import_id'] ?? ''));
                if ($skc_stage === null) throw new Exception('That import has expired. Start it again.');
                $skc_scope = trim((string)($_POST['scope'] ?? ''));
                [$skc_base] = wiki_skill_scope_base($skc_scope);
                if ($skc_base === null) throw new Exception('No such space.');
                if ($skc_scope !== '' && wiki_space_is_readonly(basename($skc_scope))) {
                    throw new Exception('The space "' . basename($skc_scope) . '" is read-only.');
                }
                $skc_choices = json_decode((string)($_POST['choices'] ?? '{}'), true);
                if (!is_array($skc_choices)) throw new Exception('Malformed request.');
                $skc_meta = json_decode((string)@file_get_contents($skc_stage . '/meta.json'), true) ?: [];
                $skc_res  = wiki_skill_import_commit($skc_stage, $skc_choices, $skc_base);
                _wiki_skill_rmtree($skc_stage);
                if ($skc_scope !== '' && $skc_res['imported']) {
                    $skc_space = rtrim(PAGES_DIR, '/') . '/' . basename($skc_scope);
                    $skc_ix    = new PageIndexer($skc_space);
                    $skc_actor = get_current_actor();
                    foreach ($skc_res['imported'] as $skc_n) {
                        wiki_skill_reindex($skc_ix, $skc_space, WIKI_SKILLS_DIR . '/' . $skc_n, $skc_actor);
                    }
                }
                foreach ($skc_res['imported'] as $skc_n) {
                    wiki_audit_log('create', 'success', [
                        'object' => ($skc_scope === '' ? 'wiki:' : $skc_scope . ':') . WIKI_SKILLS_DIR . '/' . $skc_n,
                        'object_type' => 'skill', 'object_category' => 'skills', 'api_action' => 'admin_skill_import_commit',
                        'change_type' => 'import', 'value' => (string)($skc_meta['from'] ?? '')]);
                }
                echo json_encode(['success' => true, 'imported' => $skc_res['imported'],
                                  'skipped' => $skc_res['skipped'], 'errors' => $skc_res['errors']]);
                if ($skc_scope !== '' && $skc_res['imported']) {
                    if (function_exists('fastcgi_finish_request')) fastcgi_finish_request();
                    git_auto_commit($skc_space . '/' . WIKI_SKILLS_DIR, $skc_actor['name'] ?? 'Wiki',
                        (AUTHENTICATION_ENABLED && !empty($_SESSION['user']['email'])) ? $_SESSION['user']['email'] : 'wiki@localhost',
                        'Import skills: ' . implode(', ', $skc_res['imported']), $skc_space);
                }
                break;

            case 'admin_set_space_memory':
                // Whether this space keeps an AI memory store. The folder itself is not
                // created here — the first remembered fact creates it, so switching the
                // setting on and off again leaves nothing behind.
                $ssm_name = basename(trim($_POST['space_name'] ?? ''));
                $ssm_on   = ($_POST['memory'] ?? '0') === '1';
                if ($ssm_name === '' || !is_dir(PAGES_DIR . '/' . $ssm_name)) throw new Exception('No such space.');
                if (!wiki_space_set_memory($ssm_name, $ssm_on)) {
                    throw new Exception('Could not save the setting — is WIKI_SYSTEM_DATA writable?');
                }
                wiki_audit_log('update', 'success', ['object' => 'spaces.json',
                    'object_type' => 'setting', 'change_type' => 'ai_memory',
                    'object_category' => 'settings', 'value' => $ssm_name . '=' . ($ssm_on ? 'on' : 'off')]);
                echo json_encode(['success' => true, 'space' => $ssm_name, 'memory' => $ssm_on]);
                break;

            case 'admin_space_copy_settings':
                // Space settings → Advanced → Copy to other Spaces. `dry_run=1` returns the
                // plan the dialog previews; without it the same plan is applied, in one
                // write of spaces.json and one audit entry naming every Space it changed.
                // Read-only is never part of it — see WIKI_SPACE_POLICY_GROUPS.
                $scp_src = basename(trim($_POST['source'] ?? ''));
                if ($scp_src === '' || $scp_src[0] === '.' || !is_dir(PAGES_DIR . '/' . $scp_src)) throw new Exception('No such space.');
                $scp_groups = array_values(array_filter(array_map('trim', explode(',', (string)($_POST['groups'] ?? '')))));
                if (!$scp_groups) throw new Exception('Choose what to copy.');
                foreach ($scp_groups as $scp_g) {
                    if (!isset(WIKI_SPACE_POLICY_GROUPS[$scp_g])) throw new Exception('Unknown settings group.');
                }
                $scp_targets = [];
                foreach (array_filter(array_map('trim', explode(',', (string)($_POST['targets'] ?? '')))) as $scp_t) {
                    $scp_t = basename($scp_t);
                    if ($scp_t === '' || $scp_t[0] === '.' || !is_dir(PAGES_DIR . '/' . $scp_t)) throw new Exception('No such space: ' . $scp_t);
                    if ($scp_t !== $scp_src) $scp_targets[] = $scp_t;
                }
                if (!$scp_targets) throw new Exception('Choose at least one other Space.');
                $scp_apply = ($_POST['dry_run'] ?? '0') !== '1';
                $scp_plan  = wiki_space_policy_copy($scp_src, $scp_targets, $scp_groups, $scp_apply);
                $scp_changed = array_values(array_map(fn($r) => $r['space'],
                    array_filter($scp_plan, fn($r) => $r['changes'])));
                if ($scp_apply && $scp_changed) {
                    wiki_audit_log('update', 'success', ['object' => 'spaces.json',
                        'object_type' => 'setting', 'change_type' => 'space_settings_copy',
                        'object_category' => 'settings',
                        'value' => $scp_src . ' [' . implode(',', $scp_groups) . '] -> ' . implode(', ', $scp_changed)]);
                }
                echo json_encode(['success' => true, 'applied' => $scp_apply,
                                  'plan' => $scp_plan, 'changed' => $scp_changed]);
                break;

            case 'admin_space_defaults':
                // The settings new Spaces start with. GET reads them; POST with
                // `from_space` makes that Space's Content and AI settings the defaults —
                // the dialog's one way to set them, so what is saved is always a
                // combination the admin has seen working somewhere.
                if ($_SERVER['REQUEST_METHOD'] === 'POST') {
                    $sdf_src = basename(trim($_POST['from_space'] ?? ''));
                    if ($sdf_src === '' || $sdf_src[0] === '.' || !is_dir(PAGES_DIR . '/' . $sdf_src)) throw new Exception('No such space.');
                    if (!wiki_space_defaults_set(wiki_space_policy($sdf_src))) {
                        throw new Exception('Could not save the setting — is WIKI_SYSTEM_DATA writable?');
                    }
                    wiki_audit_log('update', 'success', ['object' => 'settings.json',
                        'object_type' => 'setting', 'change_type' => 'space_defaults',
                        'object_category' => 'settings', 'value' => json_encode(wiki_space_defaults())]);
                }
                echo json_encode(['success' => true, 'defaults' => wiki_space_defaults()]);
                break;

            case 'admin_space_settings':
                // Everything the Space settings dialog needs, for every space, in one
                // call: the read-only flag, a page count, and whether the space is its
                // own git repository — which is what blocks it from being merged away.
                $ss_out = [];
                foreach (scandir(PAGES_DIR) as $ss_f) {
                    if ($ss_f === '.' || $ss_f === '..' || $ss_f[0] === '.') continue;
                    $ss_dir = rtrim(PAGES_DIR, '/') . '/' . $ss_f;
                    if (!is_dir($ss_dir)) continue;
                    $ss_index = $ss_dir . '/index.json';
                    $ss_out[] = [
                        'name'     => $ss_f,
                        'readonly' => wiki_space_is_readonly($ss_f),
                        'fm_edit'  => wiki_space_fm_edit($ss_f),
                        'fm_autostamp' => wiki_space_fm_autostamp($ss_f),
                        'fm_tags_sync' => wiki_space_fm_tags_sync($ss_f),
                        'memory'   => wiki_space_memory($ss_f),
                        'skills'   => wiki_space_skills($ss_f),
                        'skill_count' => count(array_filter(wiki_skills_scan($ss_dir . '/' . WIKI_SKILLS_DIR, 'space'), fn($s) => $s['valid'])),
                        // So the dialog can say how much is in there without a second call.
                        'memories' => is_dir($ss_dir . '/' . WIKI_MEMORY_DIR)
                            ? count(glob($ss_dir . '/' . WIKI_MEMORY_DIR . '/*.md') ?: []) : 0,
                        'own_git'  => is_dir($ss_dir . '/.git'),
                        'pages'    => is_file($ss_index)
                            ? count(json_decode((string)file_get_contents($ss_index), true) ?: [])
                            : 0,
                    ];
                }
                echo json_encode([
                    'success'  => true,
                    'data'     => $ss_out,
                    'root_git' => is_dir(rtrim(PAGES_DIR, '/') . '/.git'),
                    // So Advanced can say whether this Space matches what new ones get.
                    'space_defaults' => wiki_space_defaults(),
                ]);
                break;

            case 'admin_set_space_readonly':
                $sro_name = basename(trim($_POST['space_name'] ?? ''));
                $sro_on   = in_array($_POST['readonly'] ?? '', ['1', 'true'], true);
                if ($sro_name === '' || !is_dir(rtrim(PAGES_DIR, '/') . '/' . $sro_name)) {
                    throw new Exception('Space not found.');
                }
                if (!wiki_space_set_readonly($sro_name, $sro_on)) {
                    throw new Exception('Could not save space settings — is WIKI_SYSTEM_DATA writable?');
                }
                echo json_encode(['success' => true, 'readonly' => $sro_on]);
                break;

            case 'admin_merge_space_preflight':
                // Dry run: works out where every file would land and reports the
                // collisions, so the confirmation dialog can show the real numbers.
                require_once __DIR__ . '/space_merge.php';
                $mp_src   = trim($_REQUEST['source'] ?? '');
                $mp_tgt   = trim($_REQUEST['target'] ?? '');
                $mp_block = space_merge_blocker($mp_src, $mp_tgt);
                if ($mp_block !== null) {
                    echo json_encode(['success' => true, 'blocked' => $mp_block]);
                    break;
                }
                $mp_plan    = space_merge_plan($mp_src, $mp_tgt);
                $mp_renames = [];
                foreach ($mp_plan['moves'] as $mp_m) {
                    if (!$mp_m['renamed'] || count($mp_renames) >= 50) continue;
                    $mp_renames[] = ['from' => $mp_m['from'], 'to' => $mp_m['to']];
                }
                echo json_encode([
                    'success' => true,
                    'blocked' => null,
                    'pages'   => $mp_plan['pages'],
                    'files'   => count($mp_plan['moves']),
                    'renamed' => $mp_plan['renamed'],
                    'skipped' => count($mp_plan['skips']),
                    'renames' => $mp_renames,
                    'git'     => space_merge_git_root(basename($mp_tgt)) !== null,
                ]);
                break;

            case 'admin_merge_space':
                require_once __DIR__ . '/space_merge.php';
                // A large space is hundreds of renames plus a search-index rebuild.
                @set_time_limit(600);
                $ms_src   = trim($_POST['source'] ?? '');
                $ms_tgt   = trim($_POST['target'] ?? '');
                $ms_block = space_merge_blocker($ms_src, $ms_tgt);
                if ($ms_block !== null) {
                    echo json_encode(['success' => false, 'blocked' => $ms_block]);
                    break;
                }
                $ms_actor = get_current_actor();
                $ms_actor['email'] = (AUTHENTICATION_ENABLED && !empty($_SESSION['user']['email']))
                    ? $_SESSION['user']['email'] : 'wiki@localhost';
                $ms_plan = space_merge_plan($ms_src, $ms_tgt);
                echo json_encode(space_merge_execute($ms_src, $ms_tgt, $ms_plan, $search_idx, $ms_actor));
                break;

            case 'admin_delete_space':
                // Soft delete: the folder moves to WIKI_SYSTEM_DATA/deleted_spaces/.
                // The dialog makes the admin type the name; the server checks it too,
                // so a request that did not come from that dialog has to as well.
                require_once __DIR__ . '/space_delete.php';
                @set_time_limit(600);
                $ds_name    = trim($_POST['name'] ?? '');
                $ds_confirm = trim($_POST['confirm'] ?? '');
                if ($ds_name === '' || $ds_confirm !== $ds_name) {
                    echo json_encode(['success' => false, 'blocked' => 'confirm-mismatch']);
                    break;
                }
                $ds_actor = get_current_actor();
                $ds_actor['email'] = (AUTHENTICATION_ENABLED && !empty($_SESSION['user']['email']))
                    ? $_SESSION['user']['email'] : 'wiki@localhost';
                echo json_encode(space_delete_execute($ds_name, $search_idx, $ds_actor));
                break;

            // Switch an AI user on or off from its row in the list, without opening the form.
            case 'admin_toggle_ai_user':
                $tg_uid = (int)($_POST['uid'] ?? 0);
                $tg_off = ($_POST['enabled'] ?? '1') !== '1';
                $tg_name = null;
                wiki_users_mutate(function (array &$doc) use ($tg_uid, $tg_off, &$tg_name) {
                    foreach ($doc['users'] as &$u) {
                        if (empty($u['is_ai']) || (int)($u['uid'] ?? PHP_INT_MIN) !== $tg_uid) continue;
                        if ($tg_off) $u['disabled'] = true; else unset($u['disabled']);
                        $tg_name = (string)($u['name'] ?? '');
                        break;
                    }
                    unset($u);
                });
                if ($tg_name === null) throw new Exception('AI user not found.');
                wiki_audit_log('update', 'success', ['object' => $tg_name, 'object_type' => 'ai_user',
                    'object_id' => (string)$tg_uid, 'change_type' => $tg_off ? 'ai_user_disabled' : 'ai_user_enabled']);
                echo json_encode(['success' => true, 'uid' => $tg_uid, 'disabled' => $tg_off]);
                break;

            case 'admin_get_ai_users':
                $uf_ai = file_exists(WIKI_SYSTEM_DATA . 'users.json') ? (json_decode(file_get_contents(WIKI_SYSTEM_DATA . 'users.json'), true) ?? []) : [];
                $ai_users_out = [];
                foreach ($uf_ai['users'] ?? [] as $u) {
                    if (empty($u['is_ai'])) continue;
                    // The connection's own fields are shown read-only for the list (which
                    // provider, which endpoint); the key never leaves the server.
                    $cfg = wiki_ai_effective_config($u);
                    $has_key = !empty($cfg['api_key']);
                    unset($cfg['api_key'], $cfg['extra_headers']);
                    $ai_users_out[] = [
                        'uid'           => $u['uid']           ?? null,
                        'name'          => $u['name']          ?? '',
                        'role'          => $u['role']          ?? 'editor',
                        // Never the token: only its hint. It is shown once, when made.
                        'token_hint'    => $u['service_token_hint'] ?? '',
                        'spaces'        => array_key_exists('spaces', $u) ? $u['spaces'] : null,
                        'disabled'      => wiki_ai_disabled($u),
                        'usage_today'   => wiki_ai_usage_used_today((int)($u['uid'] ?? 0)),
                        'ai_config'     => array_merge($cfg, ['api_key_set' => $has_key]),
                    ];
                }
                // The picker's options travel with the list, so the form needs no second
                // request and can never offer an id the save would then refuse.
                // Likewise the wiki's tools for the Tools tab (US-0025): name and whether it
                // writes, in definition order — the form groups them and words them.
                echo json_encode(['success' => true, 'data' => $ai_users_out, 'avatars' => wiki_ai_avatar_ids(),
                    'wiki_tools' => array_map(fn($n) => ['name' => $n, 'write' => in_array($n, WIKI_AI_WRITE_TOOLS, true)],
                                              wiki_ai_tool_names())]);
                break;

            case 'admin_save_ai_user':
                $ai_name      = trim($_POST['name'] ?? '');
                $ai_role      = in_array($_POST['role'] ?? '', ['editor', 'reader']) ? $_POST['role'] : 'editor';
                $ai_uid       = isset($_POST['uid']) && $_POST['uid'] !== '' ? (int)$_POST['uid'] : null;
                $ai_cfg_in    = json_decode($_POST['ai_config'] ?? '{}', true) ?? [];
                $ai_spaces_raw = json_decode($_POST['spaces'] ?? 'null', true);
                $ai_spaces_in  = is_array($ai_spaces_raw) ? array_values(array_filter(array_map('strval', $ai_spaces_raw))) : null;
                // null = not sent (keep what is stored), so a client that predates the switch
                // cannot switch an AI back on by saving its form.
                $ai_disabled_in = isset($_POST['disabled']) ? ($_POST['disabled'] === '1') : null;
                if (!$ai_name) throw new Exception('AI user name is required.');
                // Every AI user reaches its model through a connection. Refused rather
                // than stored dangling: a record naming nothing fails on its first call.
                $ai_conn_id = trim((string)($ai_cfg_in['connection_id'] ?? ''));
                if ($ai_conn_id === '' || wiki_llm_connection($ai_conn_id) === null) {
                    throw new Exception('Choose an LLM provider for this AI user.');
                }
                // null = not sent (keep what is stored), '' = the default glyph.
                $ai_avatar = array_key_exists('avatar', $ai_cfg_in) ? (string)$ai_cfg_in['avatar'] : null;
                if ($ai_avatar !== null && $ai_avatar !== '' && !in_array($ai_avatar, wiki_ai_avatar_ids(), true)) {
                    throw new Exception('Unknown avatar.');
                }
                $uf_sai = file_exists(WIKI_SYSTEM_DATA . 'users.json') ? (json_decode(file_get_contents(WIKI_SYSTEM_DATA . 'users.json'), true) ?? ['users' => []]) : ['users' => []];
                // Unique among AI users, ignoring case — on create and on rename alike. A mention
                // is matched case-insensitively (wiki_match_ai_mention), so "Atlas" and "atlas"
                // would answer to the same #Atlas and only one of them would ever be reached.
                foreach ($uf_sai['users'] as $eu) {
                    if (empty($eu['is_ai']) || ($ai_uid !== null && (int)($eu['uid'] ?? -1) === $ai_uid)) continue;
                    if (mb_strtolower(trim((string)($eu['name'] ?? ''))) === mb_strtolower($ai_name)) {
                        throw new Exception('Another AI user is already called "' . trim((string)$eu['name']) . '".');
                    }
                }
                if ($ai_uid !== null) {
                    $found_ai = false;
                    foreach ($uf_sai['users'] as &$u) {
                        if (empty($u['is_ai']) || (int)($u['uid'] ?? -1) !== $ai_uid) continue;
                        $u['name']   = $ai_name;
                        $u['role']   = $ai_role;
                        $u['spaces'] = $ai_spaces_in;
                        if ($ai_disabled_in !== null && $ai_disabled_in !== wiki_ai_disabled($u)) {
                            if ($ai_disabled_in) $u['disabled'] = true; else unset($u['disabled']);
                            wiki_audit_log('update', 'success', ['object' => $ai_name, 'object_type' => 'ai_user',
                                'object_id' => (string)$ai_uid, 'change_type' => $ai_disabled_in ? 'ai_user_disabled' : 'ai_user_enabled']);
                        }
                        $ec = $u['ai_config'] ?? [];
                        // Built fresh rather than merged into $ec, so the inline provider /
                        // URL / key / headers of a pre-connection record are dropped on the
                        // first save — they live on the connection now.
                        $nc = [
                            'connection_id'    => $ai_conn_id,
                            'model'            => trim($ai_cfg_in['model']              ?? $ec['model']            ?? ''),
                            'system_prompt'    =>        $ai_cfg_in['system_prompt']    ?? $ec['system_prompt']    ?? '',
                            'system_prompt_space' => trim($ai_cfg_in['system_prompt_space'] ?? $ec['system_prompt_space'] ?? ''),
                            'system_prompt_page'  => trim($ai_cfg_in['system_prompt_page']  ?? $ec['system_prompt_page']  ?? ''),
                            'context_messages' => (int)( $ai_cfg_in['context_messages'] ?? $ec['context_messages'] ?? 10),
                            'max_tokens'       => (int)( $ai_cfg_in['max_tokens']       ?? $ec['max_tokens']       ?? 4096),
                            // Tokens per day this AI may start runs within; 0 = no limit of its own.
                            'daily_token_limit' => max(0, (int)($ai_cfg_in['daily_token_limit'] ?? $ec['daily_token_limit'] ?? 0)),
                            'temperature'      => (float)($ai_cfg_in['temperature']      ?? $ec['temperature']      ?? 0.7),
                            // Every chat mention of this AI is queued as a one-off job
                            // instead of answered inline — see post_chat_message. It says
                            // *when* the answer arrives; reasoning_effort says how hard
                            // the model works, and the two are independent.
                            'always_background' => !empty($ai_cfg_in['always_background'] ?? $ec['always_background'] ?? false),
                            'reasoning_effort'  => in_array($ai_cfg_in['reasoning_effort'] ?? $ec['reasoning_effort'] ?? '', WIKI_AI_EFFORTS, true)
                                ? (string)($ai_cfg_in['reasoning_effort'] ?? $ec['reasoning_effort'] ?? '') : '',
                            // '' = follow the wiki default, 'on'/'off' = this AI's own
                            // answer. The empty case is not the same as 'off': an AI
                            // deliberately exempted must stay exempt when the house
                            // default is switched on. Same tri-state as chat retention.
                            'memory'            => in_array($ai_cfg_in['memory'] ?? $ec['memory'] ?? '', ['', 'on', 'off'], true)
                                ? (string)($ai_cfg_in['memory'] ?? $ec['memory'] ?? '') : '',
                            // Same tri-state for skills; see wiki_ai_skills_enabled().
                            'skills'            => in_array($ai_cfg_in['skills'] ?? $ec['skills'] ?? '', ['', 'on', 'off'], true)
                                ? (string)($ai_cfg_in['skills'] ?? $ec['skills'] ?? '') : '',
                            'mcp_server_ids'    => array_values(array_filter(array_map('strval', $ai_cfg_in['mcp_server_ids'] ?? $ec['mcp_server_ids'] ?? []))),
                            'mcp_instructions'  => (array)($ai_cfg_in['mcp_instructions'] ?? $ec['mcp_instructions'] ?? []),
                            'avatar'            => $ai_avatar ?? (string)($ec['avatar'] ?? ''),
                        ];
                        // REST API access for this AI user's token (wiki_ai_rest_allowed): off
                        // unless ticked. Not sent = keep what is stored.
                        if (!empty($ai_cfg_in['rest_api'] ?? $ec['rest_api'] ?? false)) $nc['rest_api'] = true;
                        // Its instructions sent to MCP clients using its token (wiki_ai_mcp_shared_prompt):
                        // off unless ticked; not sent = keep what is stored.
                        if (!empty($ai_cfg_in['mcp_share_prompt'] ?? $ec['mcp_share_prompt'] ?? false)) $nc['mcp_share_prompt'] = true;
                        if (!empty($nc['mcp_share_prompt']) !== !empty($ec['mcp_share_prompt'])) {
                            wiki_audit_log('update', 'success', ['object' => $ai_name, 'object_type' => 'ai_user',
                                'object_id' => (string)$ai_uid, 'change_type' => !empty($nc['mcp_share_prompt']) ? 'ai_prompt_shared_mcp' : 'ai_prompt_unshared_mcp']);
                        }
                        // Who opened (or closed) the wider door for an AI user's token is worth a line.
                        if (!empty($nc['rest_api']) !== !empty($ec['rest_api'])) {
                            wiki_audit_log('update', 'success', ['object' => $ai_name, 'object_type' => 'ai_user',
                                'object_id' => (string)$ai_uid, 'change_type' => !empty($nc['rest_api']) ? 'ai_rest_allowed' : 'ai_rest_refused']);
                        }
                        // The wiki tools it may use (US-0025). Not sent = keep what is stored,
                        // re-judged against the role it has now; every tool = no key at all.
                        $ai_tools = wiki_ai_tools_normalize(array_key_exists('tools', $ai_cfg_in)
                            ? $ai_cfg_in['tools'] : ($ec['tools'] ?? null), $ai_role);
                        if ($ai_tools !== null) $nc['tools'] = $ai_tools;
                        $u['ai_config'] = $nc;
                        $found_ai = true;
                        break;
                    }
                    unset($u);
                    if (!$found_ai) throw new Exception('AI user not found.');
                } else {
                    $max_uid_ai = 0;
                    foreach ($uf_sai['users'] as $eu) { if (isset($eu['uid']) && $eu['uid'] > $max_uid_ai) $max_uid_ai = $eu['uid']; }
                    $new_ai_token = generate_ai_service_token();
                    $new_ai_uid   = $max_uid_ai + 1;
                    $uf_sai['users'][] = ($ai_disabled_in ? ['disabled' => true] : []) + wiki_service_token_set([
                        'uid'           => $new_ai_uid,
                        'name'          => $ai_name,
                        'role'          => $ai_role,
                        'is_ai'         => true,
                        'spaces'        => $ai_spaces_in,
                        'ai_config'     => [
                            'connection_id'    => $ai_conn_id,
                            'model'            => trim($ai_cfg_in['model']              ?? ''),
                            'system_prompt'    =>        $ai_cfg_in['system_prompt']    ?? '',
                            'system_prompt_space' => trim($ai_cfg_in['system_prompt_space'] ?? ''),
                            'system_prompt_page'  => trim($ai_cfg_in['system_prompt_page']  ?? ''),
                            'context_messages' => (int)( $ai_cfg_in['context_messages'] ?? 10),
                            'max_tokens'       => (int)( $ai_cfg_in['max_tokens']       ?? 4096),
                            'daily_token_limit' => max(0, (int)($ai_cfg_in['daily_token_limit'] ?? 0)),
                            'temperature'      => (float)($ai_cfg_in['temperature']      ?? 0.7),
                            'always_background' => !empty($ai_cfg_in['always_background'] ?? false),
                            'reasoning_effort'  => in_array($ai_cfg_in['reasoning_effort'] ?? '', WIKI_AI_EFFORTS, true)
                                ? (string)($ai_cfg_in['reasoning_effort'] ?? '') : '',
                            'memory'            => in_array($ai_cfg_in['memory'] ?? '', ['', 'on', 'off'], true)
                                ? (string)($ai_cfg_in['memory'] ?? '') : '',
                            'skills'            => in_array($ai_cfg_in['skills'] ?? '', ['', 'on', 'off'], true)
                                ? (string)($ai_cfg_in['skills'] ?? '') : '',
                            'mcp_server_ids'   => array_values(array_filter(array_map('strval', $ai_cfg_in['mcp_server_ids'] ?? []))),
                            'mcp_instructions' => (array)($ai_cfg_in['mcp_instructions'] ?? []),
                            'avatar'           => $ai_avatar ?? '',
                        ] + (($ai_tools_new = wiki_ai_tools_normalize($ai_cfg_in['tools'] ?? null, $ai_role)) !== null
                            ? ['tools' => $ai_tools_new] : [])
                          + (!empty($ai_cfg_in['rest_api']) ? ['rest_api' => true] : [])
                          + (!empty($ai_cfg_in['mcp_share_prompt']) ? ['mcp_share_prompt' => true] : []),
                    ], $new_ai_token);
                }
                file_put_contents(WIKI_SYSTEM_DATA . 'users.json', json_encode($uf_sai, JSON_PRETTY_PRINT));
                // A new AI user's token is in this response and nowhere else, ever.
                echo json_encode(isset($new_ai_token)
                    ? ['success' => true, 'uid' => $new_ai_uid, 'token' => $new_ai_token]
                    : ['success' => true]);
                break;

            case 'admin_delete_ai_user':
                $del_ai_uid = (int)($_POST['uid'] ?? 0);
                if (!$del_ai_uid) throw new Exception('Missing uid.');
                $uf_del = file_exists(WIKI_SYSTEM_DATA . 'users.json') ? (json_decode(file_get_contents(WIKI_SYSTEM_DATA . 'users.json'), true) ?? ['users' => []]) : ['users' => []];
                $uf_del['users'] = array_values(array_filter($uf_del['users'], fn($u) => !(!empty($u['is_ai']) && (int)($u['uid'] ?? -1) === $del_ai_uid)));
                file_put_contents(WIKI_SYSTEM_DATA . 'users.json', json_encode($uf_del, JSON_PRETTY_PRINT));
                echo json_encode(['success' => true]);
                break;

            case 'admin_regenerate_ai_token':
                $regen_uid = (int)($_POST['uid'] ?? 0);
                if (!$regen_uid) throw new Exception('Missing uid.');
                $uf_regen = file_exists(WIKI_SYSTEM_DATA . 'users.json') ? (json_decode(file_get_contents(WIKI_SYSTEM_DATA . 'users.json'), true) ?? ['users' => []]) : ['users' => []];
                $new_token = generate_ai_service_token();
                $found_regen = false;
                foreach ($uf_regen['users'] as &$u) {
                    if (!empty($u['is_ai']) && (int)($u['uid'] ?? -1) === $regen_uid) {
                        $u = wiki_service_token_set($u, $new_token);
                        $found_regen = true;
                        break;
                    }
                }
                unset($u);
                if (!$found_regen) throw new Exception('AI user not found.');
                file_put_contents(WIKI_SYSTEM_DATA . 'users.json', json_encode($uf_regen, JSON_PRETTY_PRINT));
                echo json_encode(['success' => true, 'token' => $new_token, 'hint' => wiki_service_token_hint($new_token)]);
                break;

            case 'admin_get_api_accounts':
                $uf_sys = file_exists(WIKI_SYSTEM_DATA . 'users.json') ? (json_decode(file_get_contents(WIKI_SYSTEM_DATA . 'users.json'), true) ?? []) : [];
                $sys_out = [];
                foreach ($uf_sys['users'] ?? [] as $u) {
                    if (empty($u['is_system'])) continue;
                    $sys_out[] = [
                        'uid'           => $u['uid']           ?? null,
                        'name'          => $u['name']          ?? '',
                        'role'          => $u['role']          ?? 'editor',
                        'token_hint'    => $u['service_token_hint'] ?? '',
                        'spaces'        => array_key_exists('spaces', $u) ? $u['spaces'] : null,
                    ];
                }
                echo json_encode(['success' => true, 'data' => $sys_out]);
                break;

            case 'admin_save_api_account':
                $sys_name = trim($_POST['name'] ?? '');
                $sys_role = in_array($_POST['role'] ?? '', ['editor', 'reader']) ? $_POST['role'] : 'editor';
                $sys_uid  = isset($_POST['uid']) && $_POST['uid'] !== '' ? (int)$_POST['uid'] : null;
                $sys_spaces_raw = json_decode($_POST['spaces'] ?? 'null', true);
                $sys_spaces_in  = is_array($sys_spaces_raw) ? array_values(array_filter(array_map('strval', $sys_spaces_raw))) : null;
                if (!$sys_name) throw new Exception('System user name is required.');
                $uf_ssys = file_exists(WIKI_SYSTEM_DATA . 'users.json') ? (json_decode(file_get_contents(WIKI_SYSTEM_DATA . 'users.json'), true) ?? ['users' => []]) : ['users' => []];
                if ($sys_uid !== null) {
                    $found_ssys = false;
                    foreach ($uf_ssys['users'] as &$u) {
                        if (empty($u['is_system']) || (int)($u['uid'] ?? -1) !== $sys_uid) continue;
                        $u['name']   = $sys_name;
                        $u['role']   = $sys_role;
                        $u['spaces'] = $sys_spaces_in;
                        $found_ssys = true;
                        break;
                    }
                    unset($u);
                    if (!$found_ssys) throw new Exception('System user not found.');
                } else {
                    $max_uid_sys = 0;
                    foreach ($uf_ssys['users'] as $eu) { if (isset($eu['uid']) && $eu['uid'] > $max_uid_sys) $max_uid_sys = $eu['uid']; }
                    $new_sys_token_c = generate_api_service_token();
                    $new_sys_uid     = $max_uid_sys + 1;
                    $uf_ssys['users'][] = wiki_service_token_set(
                        ['uid' => $new_sys_uid, 'name' => $sys_name, 'role' => $sys_role, 'is_system' => true, 'spaces' => $sys_spaces_in],
                        $new_sys_token_c);
                }
                file_put_contents(WIKI_SYSTEM_DATA . 'users.json', json_encode($uf_ssys, JSON_PRETTY_PRINT));
                echo json_encode(isset($new_sys_token_c)
                    ? ['success' => true, 'uid' => $new_sys_uid, 'token' => $new_sys_token_c]
                    : ['success' => true]);
                break;

            case 'admin_delete_api_account':
                $del_sys_uid = (int)($_POST['uid'] ?? 0);
                if (!$del_sys_uid) throw new Exception('Missing uid.');
                $uf_del_sys = file_exists(WIKI_SYSTEM_DATA . 'users.json') ? (json_decode(file_get_contents(WIKI_SYSTEM_DATA . 'users.json'), true) ?? ['users' => []]) : ['users' => []];
                $uf_del_sys['users'] = array_values(array_filter($uf_del_sys['users'], fn($u) => !(!empty($u['is_system']) && (int)($u['uid'] ?? -1) === $del_sys_uid)));
                file_put_contents(WIKI_SYSTEM_DATA . 'users.json', json_encode($uf_del_sys, JSON_PRETTY_PRINT));
                echo json_encode(['success' => true]);
                break;

            case 'admin_regenerate_api_token':
                $regen_sys_uid = (int)($_POST['uid'] ?? 0);
                if (!$regen_sys_uid) throw new Exception('Missing uid.');
                $uf_regen_sys = file_exists(WIKI_SYSTEM_DATA . 'users.json') ? (json_decode(file_get_contents(WIKI_SYSTEM_DATA . 'users.json'), true) ?? ['users' => []]) : ['users' => []];
                $new_sys_token = generate_api_service_token();
                $found_sys_regen = false;
                foreach ($uf_regen_sys['users'] as &$u) {
                    if (!empty($u['is_system']) && (int)($u['uid'] ?? -1) === $regen_sys_uid) {
                        $u = wiki_service_token_set($u, $new_sys_token);
                        $found_sys_regen = true;
                        break;
                    }
                }
                unset($u);
                if (!$found_sys_regen) throw new Exception('System user not found.');
                file_put_contents(WIKI_SYSTEM_DATA . 'users.json', json_encode($uf_regen_sys, JSON_PRETTY_PRINT));
                echo json_encode(['success' => true, 'token' => $new_sys_token, 'hint' => wiki_service_token_hint($new_sys_token)]);
                break;

            case 'list_my_jobs':
                // The caller's own one-off jobs — what /jobs shows. Not an admin action:
                // a job you queued is yours to check on, and a reader can queue nothing,
                // so there is nothing here they could see that they did not cause.
                $mj_uid  = (int)(get_current_actor()['uid'] ?? 0);
                $mj_rows = [];
                // One indexer per space, reused across rows: the notification toast links
                // to the thread a job was started from, and navigation here is by page id,
                // not by path. A job's space is not necessarily the request's.
                $mj_indexers = [];
                $mj_chat_id = function ($space, $chat) use (&$mj_indexers) {
                    if ($chat === '') return null;
                    if (!array_key_exists($space, $mj_indexers)) {
                        $dir = $space === '' ? rtrim(PAGES_DIR, '/') : rtrim(PAGES_DIR, '/') . '/' . $space;
                        $mj_indexers[$space] = is_dir($dir) ? new PageIndexer($dir) : null;
                    }
                    return $mj_indexers[$space] ? ($mj_indexers[$space]->getId($chat) ?: null) : null;
                };
                foreach (agent_job_queue_read() as $mj) {
                    // uid 0 is "authentication disabled", where everyone is the same
                    // local user — matching on it is correct rather than a leak.
                    if ((int)($mj['requested_by']['uid'] ?? -1) !== $mj_uid) continue;
                    $mj_rows[] = [
                        'id'          => $mj['id'] ?? '',
                        'state'       => $mj['state'] ?? '',
                        'ai_user'     => $mj['ai_user_name'] ?? 'AI',
                        'space'       => $mj['space'] ?? '',
                        'chat'        => $mj['reply_to']['chat'] ?? '',
                        'chat_id'     => $mj_chat_id((string)($mj['space'] ?? ''), (string)($mj['reply_to']['chat'] ?? '')),
                        'created_at'  => $mj['created_at'] ?? null,
                        'finished_at' => $mj['finished_at'] ?? null,
                        'error'       => $mj['error'] ?? null,
                        // The prompt can be long — and for a background chat mention it
                        // carries the thread transcript — so only enough to recognise it.
                        'prompt'      => mb_substr(trim((string)($mj['prompt'] ?? '')), 0, 160),
                        'has_log'     => $mj['log_file'] !== null && $mj['log_file'] !== '',
                    ];
                }
                usort($mj_rows, fn($a, $b) => strcmp((string)$b['created_at'], (string)$a['created_at']));
                echo json_encode([
                    'success' => true,
                    'data'    => $mj_rows,
                    // So the list can say "queued, but nothing is running them".
                    'runner_ok' => agent_job_heartbeat() !== null,
                ]);
                break;

            case 'get_my_job_log':
                // The same file admin_get_oneoff_job_log reads, authorised by ownership
                // instead of by role. Safe to show the requester: it holds their own
                // prompt, the result or error, and a token/tool breakdown — no
                // credentials and no system-prompt text.
                if (!defined('LOG_DIR') || !LOG_DIR) throw new Exception('LOG_DIR is not configured.');
                $ml_id  = trim($_REQUEST['id'] ?? '');
                $ml_uid = (int)(get_current_actor()['uid'] ?? 0);
                $ml_job = null;
                foreach (agent_job_queue_read() as $mlj) {
                    if (($mlj['id'] ?? '') === $ml_id) { $ml_job = $mlj; break; }
                }
                // Ownership is checked against the queue entry, never against the id in
                // the request — the id alone must not be enough to read someone's log.
                if (!$ml_job || (int)($ml_job['requested_by']['uid'] ?? -1) !== $ml_uid) {
                    throw new Exception('No such job of yours.');
                }
                $ml_path = rtrim(LOG_DIR, '/') . '/agent-jobs/_oneoff/'
                         . preg_replace('/[^a-zA-Z0-9_-]/', '-', $ml_id) . '.log';
                if (!is_file($ml_path)) throw new Exception('No log for this job yet — it may still be waiting to run.');
                $ml_body = (string)file_get_contents($ml_path);
                if (strlen($ml_body) > 200000) $ml_body = "… (truncated to last 200 KB) …\n" . substr($ml_body, -200000);
                echo json_encode(['success' => true, 'content' => $ml_body]);
                break;

            case 'admin_get_agent_jobs':
                $aj_file = WIKI_SYSTEM_DATA . 'agent_jobs.json';
                $aj_data = file_exists($aj_file) ? (json_decode(file_get_contents($aj_file), true) ?? ['jobs' => []]) : ['jobs' => []];
                $uf_aj = file_exists(WIKI_SYSTEM_DATA . 'users.json') ? (json_decode(file_get_contents(WIKI_SYSTEM_DATA . 'users.json'), true) ?? []) : [];
                $ai_map = [];
                $ai_off = [];   // switched off: still choosable, so a job is not orphaned, but marked
                foreach ($uf_aj['users'] ?? [] as $u) {
                    if (!empty($u['is_ai'])) $ai_map[(int)$u['uid']] = $u['name'] ?? 'AI';
                    if (wiki_ai_disabled($u)) $ai_off[] = (int)$u['uid'];
                }
                $sp_list = [];
                foreach (scandir(PAGES_DIR) as $_sf) {
                    if ($_sf[0] !== '.' && is_dir(PAGES_DIR . '/' . $_sf)) $sp_list[] = $_sf;
                }
                // One-off /aiJob jobs share this panel: same runner, same logs, but a
                // separate queue (see agent_jobs.php). The heartbeat is included so an
                // admin can tell "nothing queued" from "the crontab entry is missing".
                $aj_oneoff = agent_job_queue_read();
                usort($aj_oneoff, fn($a, $b) => strcmp((string)($b['created_at'] ?? ''), (string)($a['created_at'] ?? '')));
                $aj_now = time();
                $aj_jobs = array_map(function ($j) use ($aj_now) {
                    $next = !empty($j['enabled']) ? schedule_job_next_run($j, $aj_now) : null;
                    $j['next_run'] = $next !== null ? date('c', $next) : null;
                    return $j;
                }, $aj_data['jobs'] ?? []);
                echo json_encode([
                    'success'          => true,
                    'jobs'             => $aj_jobs,
                    'ai_users'         => $ai_map,
                    'ai_users_off'     => $ai_off,
                    'spaces'           => $sp_list,
                    'server_time'      => date('Y-m-d H:i:s'),
                    'server_timezone'  => date_default_timezone_get(),
                    'oneoff'           => array_slice($aj_oneoff, 0, 30),
                    'oneoff_queued'    => count(array_filter($aj_oneoff, fn($j) => ($j['state'] ?? '') === 'queued')),
                    'runner_heartbeat' => agent_job_heartbeat(),
                    'runner_interval'  => agent_job_runner_interval(),
                ]);
                break;

            case 'admin_get_oneoff_job_log':
                // One-off logs are keyed by job id under a reserved folder, so they need
                // their own lookup — admin_get_agent_job_logs resolves names from
                // agent_jobs.json, which one-offs are deliberately not in.
                if (!defined('LOG_DIR') || !LOG_DIR) throw new Exception('LOG_DIR is not configured.');
                $ol_id = preg_replace('/[^a-zA-Z0-9_-]/', '-', trim($_REQUEST['id'] ?? ''));
                if ($ol_id === '') throw new Exception('Missing id.');
                $ol_path = rtrim(LOG_DIR, '/') . '/agent-jobs/_oneoff/' . $ol_id . '.log';
                if (!is_file($ol_path)) throw new Exception('No log for this job (it may not have run yet).');
                $ol_body = (string)file_get_contents($ol_path);
                if (strlen($ol_body) > 200000) $ol_body = "… (truncated to last 200 KB) …\n" . substr($ol_body, -200000);
                echo json_encode(['success' => true, 'file' => basename($ol_path), 'content' => $ol_body]);
                break;

            case 'admin_preview_schedule':
                // The form's "next runs" line: validates as the save does, so a cron typo
                // shows up while it is being typed rather than as a job that never runs.
                $pv_sched = schedule_normalize(json_decode((string)($_REQUEST['schedule'] ?? ''), true));
                echo json_encode(['success' => true, 'next' => array_map(fn($ts) => date('c', $ts),
                    schedule_next($pv_sched, time(), 5))]);
                break;

            case 'admin_save_agent_job':
                $job_id2  = trim($_POST['id'] ?? '');
                $sched_raw = trim($_POST['schedule'] ?? '{}');
                $sched_obj = schedule_normalize(json_decode($sched_raw, true));
                $job_in2  = [
                    'id'          => $job_id2 ?: 'job_' . time() . '_' . rand(100, 999),
                    'name'        => trim($_POST['name'] ?? ''),
                    'enabled'     => !empty($_POST['enabled']) && $_POST['enabled'] !== 'false',
                    'ai_user_uid' => (int)($_POST['ai_user_uid'] ?? 0),
                    'space'       => basename($_POST['space'] ?? basename(PAGES_DIR)),
                    'prompt'      => trim($_POST['prompt'] ?? ''),
                    'schedule'    => $sched_obj,
                ];
                if (!$job_in2['name'])   throw new Exception('Job name is required.');
                if (!$job_in2['prompt']) throw new Exception('Prompt is required.');
                // Under the scheduled-jobs lock, on the file as it is now: the runner records
                // "Last run" as each job finishes, and this must not write over it.
                $found2 = scheduled_jobs_mutate(function (array &$aj_data2) use (&$job_in2, $job_id2, $sched_obj) {
                if ($job_id2) {
                    $found2 = false;
                    foreach ($aj_data2['jobs'] as &$_j2) {
                        if ($_j2['id'] === $job_id2) {
                            $job_in2['last_run']      = $_j2['last_run']      ?? null;
                            $job_in2['last_status']   = $_j2['last_status']   ?? null;
                            $job_in2['last_log_page'] = $_j2['last_log_page'] ?? null;
                            $job_in2['last_log_file'] = $_j2['last_log_file'] ?? null;
                            // A new schedule, or switching the job back on, starts counting
                            // now: neither should fire for an occurrence already past.
                            $job_in2['since'] = ($_j2['schedule'] ?? null) != $sched_obj || ($job_in2['enabled'] && empty($_j2['enabled']))
                                ? date('c') : ($_j2['since'] ?? null);
                            $_j2 = $job_in2; $found2 = true; break;
                        }
                    }
                    unset($_j2);
                    return $found2;
                }
                $job_in2['last_run'] = null; $job_in2['last_status'] = null; $job_in2['last_log_page'] = null;
                $job_in2['since'] = date('c');
                $aj_data2['jobs'][] = $job_in2;
                return true;
                });
                if (!$found2) throw new Exception('Job not found.');
                echo json_encode(['success' => true, 'id' => $job_in2['id']]);
                break;

            case 'admin_toggle_agent_job':
                // On/off from the Scheduled Jobs list, as AI users are switched. Only the
                // `enabled` flag changes — and, switching on, `since`, exactly as saving the
                // form does: a job switched back on starts counting now, so it never fires
                // for an occurrence that passed while it was off (schedule_due_at's floor).
                $tj_id   = trim($_POST['id'] ?? '');
                $tj_on   = ($_POST['enabled'] ?? '1') === '1';
                if ($tj_id === '') throw new Exception('Missing id.');
                $tj_job = scheduled_jobs_mutate(function (array &$tj_data) use ($tj_id, $tj_on) {
                    foreach ($tj_data['jobs'] as &$_tj) {
                        if (($_tj['id'] ?? '') !== $tj_id) continue;
                        if ($tj_on && empty($_tj['enabled'])) $_tj['since'] = date('c');
                        $_tj['enabled'] = $tj_on;
                        return $_tj;
                    }
                    return null;
                });
                if ($tj_job === null) throw new Exception('Job not found.');
                wiki_audit_log('update', 'success', ['object' => (string)($tj_job['name'] ?? $tj_id), 'object_type' => 'agent_job',
                    'object_id' => $tj_id, 'change_type' => $tj_on ? 'agent_job_enabled' : 'agent_job_disabled']);
                $tj_next = $tj_on ? schedule_job_next_run($tj_job, time()) : null;
                echo json_encode(['success' => true, 'id' => $tj_id, 'enabled' => $tj_on,
                                  'next_run' => $tj_next !== null ? date('c', $tj_next) : null]);
                break;

            case 'admin_delete_agent_job':
                $del_job_id = trim($_POST['id'] ?? '');
                if (!$del_job_id) throw new Exception('Missing id.');
                scheduled_jobs_mutate(function (array &$aj_data3) use ($del_job_id) {
                    $aj_data3['jobs'] = array_values(array_filter($aj_data3['jobs'], fn($j) => ($j['id'] ?? '') !== $del_job_id));
                });
                echo json_encode(['success' => true]);
                break;

            case 'admin_run_agent_job':
                $aj_file4 = WIKI_SYSTEM_DATA . 'agent_jobs.json';
                $run_job_id = trim($_POST['id'] ?? '');
                if (!$run_job_id) throw new Exception('Missing id.');
                $aj_data4 = file_exists($aj_file4) ? (json_decode(file_get_contents($aj_file4), true) ?? ['jobs' => []]) : ['jobs' => []];
                $run_job = null;
                $run_job_idx = -1;
                foreach ($aj_data4['jobs'] as $k4 => $j4) {
                    if ($j4['id'] === $run_job_id) { $run_job = $j4; $run_job_idx = $k4; break; }
                }
                if (!$run_job) throw new Exception('Job not found.');
                $uf_run = file_exists(WIKI_SYSTEM_DATA . 'users.json') ? (json_decode(file_get_contents(WIKI_SYSTEM_DATA . 'users.json'), true) ?? []) : [];
                $run_ai_user = null;
                foreach ($uf_run['users'] ?? [] as $_ru) {
                    if (!empty($_ru['is_ai']) && (int)($_ru['uid'] ?? -1) === (int)($run_job['ai_user_uid'] ?? 0)) { $run_ai_user = $_ru; break; }
                }
                if (!$run_ai_user) throw new Exception('AI user not found.');
                if (wiki_ai_disabled($run_ai_user)) throw new Exception('The AI user "' . ($run_ai_user['name'] ?? '') . '" is switched off. Switch it on in AI Users to run this job.');
                if ($run_limit = wiki_ai_limit_block($run_ai_user)) throw new Exception(wiki_ai_limit_text($run_ai_user, $run_limit));
                $run_safe_space = basename($run_job['space'] ?? basename(PAGES_DIR));
                $run_space_dir2 = rtrim(PAGES_DIR, '/') . '/' . $run_safe_space;
                if (!is_dir($run_space_dir2)) $run_space_dir2 = rtrim(PAGES_DIR, '/');
                $run_indexer2 = new PageIndexer($run_space_dir2);

                // Per-job status file the client polls (the job runs detached below).
                $run_status_dir  = WIKI_SYSTEM_DATA . 'agent_job_runs/';
                if (!is_dir($run_status_dir)) @mkdir($run_status_dir, 0755, true);
                $run_status_file = $run_status_dir . preg_replace('/[^a-zA-Z0-9_-]/', '', $run_job_id) . '.json';
                $run_started_at  = date('c');
                file_put_contents($run_status_file, json_encode(['state' => 'running', 'started_at' => $run_started_at]));

                // Answer the browser immediately, then detach and run server-side.
                // Closing the session first releases its lock so the user can keep
                // editing/chatting; ignore_user_abort + no time limit let the job
                // outlive the request and the admin lightbox being closed.
                echo json_encode(['success' => true, 'started' => true]);
                ignore_user_abort(true);
                set_time_limit(0);
                if (session_id()) session_write_close();
                if (function_exists('fastcgi_finish_request')) fastcgi_finish_request();

                try {
                    $run_result = run_agent_job($run_job, $run_ai_user, $run_indexer2, $run_space_dir2);
                } catch (\Throwable $e) {
                    // Detached run: make sure a crash still flips the status file off
                    // "running" so the client's poll resolves instead of hanging.
                    $run_result = ['reply' => null, 'error' => 'Job crashed: ' . $e->getMessage()];
                }
                $run_status = $run_result['error'] ? 'error' : 'ok';
                $run_ts     = date('c');
                $safe_jn2   = preg_replace('/[^a-zA-Z0-9_-]/', '-', $run_job['name'] ?? 'job');
                $log_dir2   = rtrim(LOG_DIR, '/') . '/agent-jobs/' . $safe_jn2 . '/';
                $log_file2  = $log_dir2 . date('Y-m-d-His') . '.log';
                if (!is_dir($log_dir2)) mkdir($log_dir2, 0755, true);
                $log_body2  = "[{$run_ts}] Job: {$run_job['name']}\n[{$run_ts}] Status: {$run_status}\n[{$run_ts}] AI User: " . ($run_ai_user['name'] ?? 'AI') . "\n\n";
                $log_body2 .= $run_result['error'] ? "ERROR:\n{$run_result['error']}\n" : "RESULT:\n{$run_result['reply']}\n";
                if (!empty($run_result['debug'])) $log_body2 .= "\n" . $run_result['debug'];
                file_put_contents($log_file2, $log_body2);
                if ($run_result['error'] && defined('ADMIN_EMAIL') && ADMIN_EMAIL && is_mail_configured()) {
                    $rj_subj = APP_TITLE . ' — Agent job failed: ' . $run_job['name'];
                    $rj_body = '<h2>Agent Job Failed</h2>'
                             . '<p><strong>Job:</strong> '      . htmlspecialchars($run_job['name'])              . '</p>'
                             . '<p><strong>Run time:</strong> '  . htmlspecialchars($run_ts)                       . '</p>'
                             . '<p><strong>AI User:</strong> '   . htmlspecialchars($run_ai_user['name'] ?? 'AI')  . '</p>'
                             . '<p><strong>Error:</strong></p>'
                             . '<pre style="background:#fff5f5;padding:0.8rem;border-radius:4px">'
                             . htmlspecialchars($run_result['error']) . '</pre>'
                             . '<p><strong>Log file:</strong> <code>' . htmlspecialchars($log_file2) . '</code></p>';
                    send_email(ADMIN_EMAIL, 'Admin', $rj_subj, $rj_body);
                }
                // Under the lock, on the file as it is now: we detached, so the runner or another
                // request may have written agent_jobs.json in the meantime.
                scheduled_job_update($run_job_id, ['last_run' => $run_ts, 'last_status' => $run_status,
                                                   'last_log_file' => $log_file2]);
                file_put_contents($run_status_file, json_encode([
                    'state'       => $run_status,
                    'started_at'  => $run_started_at,
                    'finished_at' => $run_ts,
                    'reply'       => $run_result['reply'] ?? '',
                    'error'       => $run_result['error'] ?? null,
                    'log_file'    => $log_file2,
                ]));
                break;

            case 'admin_agent_job_status':
                $st_id = trim($_REQUEST['id'] ?? '');
                if (!$st_id) throw new Exception('Missing id.');
                $st_file = WIKI_SYSTEM_DATA . 'agent_job_runs/' . preg_replace('/[^a-zA-Z0-9_-]/', '', $st_id) . '.json';
                if (!file_exists($st_file)) { echo json_encode(['success' => true, 'state' => 'idle']); break; }
                $st = json_decode(file_get_contents($st_file), true) ?: ['state' => 'idle'];
                echo json_encode(array_merge(['success' => true], $st));
                break;

            case 'admin_get_agent_job_logs':
                // Lists a job's run logs, or returns one log's content when ?file= is
                // given. Logs live in LOG_DIR/agent-jobs/<safe-job-name>/.
                if (!defined('LOG_DIR') || !LOG_DIR) { echo json_encode(['success' => true, 'logs' => [], 'hint' => 'LOG_DIR is not configured.']); break; }
                $ajl_id = trim($_REQUEST['id'] ?? '');
                if (!$ajl_id) throw new Exception('Missing id.');
                $ajl_file = WIKI_SYSTEM_DATA . 'agent_jobs.json';
                $ajl_data = file_exists($ajl_file) ? (json_decode(file_get_contents($ajl_file), true) ?? ['jobs' => []]) : ['jobs' => []];
                $ajl_job  = null;
                foreach ($ajl_data['jobs'] as $_jj) { if (($_jj['id'] ?? '') === $ajl_id) { $ajl_job = $_jj; break; } }
                if (!$ajl_job) throw new Exception('Job not found.');
                $ajl_safe = preg_replace('/[^a-zA-Z0-9_-]/', '-', $ajl_job['name'] ?? 'job');
                $ajl_dir  = rtrim(LOG_DIR, '/') . '/agent-jobs/' . $ajl_safe . '/';

                $ajl_want = trim($_REQUEST['file'] ?? '');
                if ($ajl_want !== '') {
                    $ajl_name = basename($ajl_want); // constrain to this job's dir
                    $ajl_path = $ajl_dir . $ajl_name;
                    if (substr($ajl_name, -4) !== '.log' || !is_file($ajl_path)) throw new Exception('Log file not found.');
                    $ajl_content = (string)file_get_contents($ajl_path);
                    if (strlen($ajl_content) > 200000) $ajl_content = "… (truncated to last 200 KB) …\n" . substr($ajl_content, -200000);
                    echo json_encode(['success' => true, 'file' => $ajl_name, 'content' => $ajl_content]);
                    break;
                }

                $ajl_list = [];
                if (is_dir($ajl_dir)) {
                    foreach (scandir($ajl_dir) ?: [] as $_lf) {
                        if (substr($_lf, -4) !== '.log') continue;
                        $_lp = $ajl_dir . $_lf;
                        $ajl_list[] = ['file' => $_lf, 'mtime' => filemtime($_lp), 'size' => filesize($_lp)];
                    }
                    usort($ajl_list, fn($a, $b) => $b['mtime'] <=> $a['mtime']);
                    $ajl_list = array_slice($ajl_list, 0, 100);
                }
                echo json_encode(['success' => true, 'logs' => $ajl_list]);
                break;

            case 'admin_realtime_status': {
                // What an operator cannot otherwise see: whether this PHP process can
                // reach the hub, and whether the browser's path to it resolves. Reported
                // as separate facts rather than one "ok", because the two halves fail for
                // different reasons — a publish goes to MERCURE_INTERNAL_URL directly
                // while a subscribe goes through nginx at MERCURE_PUBLIC_URL, and the
                // documented packaging trap is nginx's dot-path rule swallowing the
                // second while the first works perfectly.
                $rt_conf = [
                    'enabled'       => wiki_realtime_enabled(),
                    'flag'          => defined('ENABLE_REALTIME') && ENABLE_REALTIME,
                    'key_set'       => wiki_realtime_key() !== '',
                    'internal_url'  => defined('MERCURE_INTERNAL_URL') ? (string)MERCURE_INTERNAL_URL : '',
                    'public_url'    => wiki_realtime_public_url(),
                    'ticket_ttl'    => wiki_realtime_ticket_ttl(),
                    'curl'          => function_exists('curl_init'),
                    // The three identities the hub's Caddyfile has to agree with. Shown
                    // because a mismatch is the likeliest way realtime breaks since
                    // Mercure 1.0, and it presents as a flat 401 on publish — this is
                    // where an operator can compare the two sides without a shell.
                    // None of them is a secret; the key is reported as a boolean above.
                    'issuer'        => wiki_realtime_issuer(),
                    'resource_id'   => wiki_realtime_audience(),
                    'cookie_name'   => wiki_realtime_cookie_name(),
                ];
                // A real publish, to the caller's own diagnostic topic: nothing else
                // proves the token is accepted. Harmless if nobody is listening.
                $rt_probe = wiki_realtime_enabled()
                    ? wiki_realtime_post(wiki_rt_topic_diag((int)(get_current_actor()['uid'] ?? 0)),
                                         ['kind' => 'probe'])
                    : ['ok' => false, 'code' => 0, 'ms' => 0, 'error' => '', 'reason' => 'disabled'];

                // The subscriber's side of the path, as the browser would ask for it. A
                // hub answers a GET with no topic as 400; anything that is not the hub
                // (404 from nginx, 502) is the interesting result.
                $rt_sub = ['code' => 0, 'error' => '', 'reason' => 'skipped', 'url' => ''];
                $rt_pub_url = $rt_conf['public_url'];

                // See wiki_realtime_probe_targets(): the hostname is kept so TLS can
                // verify, and its resolution is pinned to loopback so the request never
                // depends on the published port being reachable from in here.
                $rt_cands = wiki_realtime_probe_targets($_SERVER, $rt_pub_url);
                $rt_sub['url'] = $rt_cands[0][0] ?? '';

                if ($rt_conf['enabled'] && function_exists('curl_init') && $rt_cands) {
                    // Two attempts per candidate, because a TLS verification failure says
                    // nothing about the question being asked. This is an unauthenticated
                    // GET whose body is discarded — the only thing wanted is the status
                    // code — so certificate trust adds no security to it, while a chain
                    // the server cannot verify would hide whether nginx forwards the path
                    // at all. A browser succeeds where curl fails because browsers use
                    // their own root store and chase a missing intermediate via the
                    // certificate's AIA extension; that is a real problem, but a
                    // different one, so it gets its own state rather than "unreachable".
                    $rt_probe_get = function (string $url, bool $verify, ?string $resolve): array {
                        $ch = curl_init($url);
                        curl_setopt_array($ch, [
                            CURLOPT_RETURNTRANSFER    => true,
                            CURLOPT_TIMEOUT           => 3,
                            CURLOPT_CONNECTTIMEOUT_MS => 1000,
                            CURLOPT_SSL_VERIFYPEER    => $verify,
                            CURLOPT_SSL_VERIFYHOST    => $verify ? 2 : 0,
                        ]);
                        // Keeps the hostname (so the certificate matches) while sending the
                        // request to loopback.
                        if ($resolve !== null) curl_setopt($ch, CURLOPT_RESOLVE, [$resolve]);
                        curl_exec($ch);
                        $out = ['code'  => (int)curl_getinfo($ch, CURLINFO_RESPONSE_CODE),
                                'error' => curl_error($ch), 'errno' => curl_errno($ch)];
                        return $out;
                    };
                    foreach ($rt_cands as [$rt_try, $rt_resolve]) {
                        $rt_got   = $rt_probe_get($rt_try, true, $rt_resolve);
                        $rt_tlsok = true;
                        // The SSL/certificate family: bad CA bundle, unverifiable peer,
                        // certificate problem, handshake failure.
                        if ($rt_got['code'] === 0 && in_array($rt_got['errno'], [35, 51, 58, 60, 77, 83], true)) {
                            $rt_retry = $rt_probe_get($rt_try, false, $rt_resolve);
                            if ($rt_retry['code'] !== 0) {
                                $rt_tlsok = false;
                                $rt_retry['error'] = $rt_got['error'];   // keep the real reason
                                $rt_got = $rt_retry;
                            }
                        }
                        // 400/401 both mean "a hub answered". 404 is nginx not forwarding.
                        $rt_hub = in_array($rt_got['code'], [200, 400, 401], true);
                        $rt_sub = [
                            'code'   => $rt_got['code'],
                            'error'  => $rt_got['error'],
                            'url'    => $rt_try,
                            'reason' => $rt_hub
                                ? ($rt_tlsok ? 'hub' : 'hub_unverified')
                                : ($rt_got['code'] === 0 ? 'unreachable' : 'not_hub'),
                        ];
                        // A hub answered, or something that is not a hub did — either way
                        // that is the answer. Only an unreachable address is worth
                        // retrying at the next candidate.
                        if ($rt_sub['reason'] !== 'unreachable') break;
                    }
                }
                echo json_encode(['success' => true, 'data' => [
                    'config' => $rt_conf, 'publish' => $rt_probe, 'subscribe' => $rt_sub,
                    'topic'  => wiki_rt_topic_diag((int)(get_current_actor()['uid'] ?? 0)),
                ]]);
                break;
            }

            case 'admin_realtime_test': {
                // The round trip: this publishes, the admin's own browser is subscribed to
                // the topic, and the page reports whether it arrived. Nothing short of
                // this proves the whole path — PHP to hub to nginx to EventSource.
                $rt_nonce = bin2hex(random_bytes(8));
                $rt_uid   = (int)(get_current_actor()['uid'] ?? 0);
                $rt_res   = wiki_realtime_post(wiki_rt_topic_diag($rt_uid),
                                               ['kind' => 'test', 'nonce' => $rt_nonce]);
                echo json_encode(['success' => true, 'data' => [
                    'nonce' => $rt_nonce, 'publish' => $rt_res,
                    'topic' => wiki_rt_topic_diag($rt_uid),
                ]]);
                break;
            }

            // ── Workflows (see workflows.php / workflow_runner.php) ─────────────────
            case 'admin_get_workflows':
                $wf_runs = wiki_wf_queue_read();
                $wf_week = time() - 7 * 86400;
                $wf_out = [];
                foreach (wiki_workflows_all() as $_wf) {
                    $_n = 0; $_q = 0;
                    foreach ($wf_runs as $_r) {
                        if (($_r['workflow_id'] ?? '') !== $_wf['id']) continue;
                        if (($_r['state'] ?? '') === 'queued') $_q++;
                        elseif (in_array($_r['state'] ?? '', ['ok', 'error'], true)
                                && (strtotime((string)($_r['finished_at'] ?? '')) ?: 0) >= $wf_week) $_n++;
                    }
                    $wf_out[] = $_wf + ['runs_7d' => $_n, 'queued' => $_q];
                }
                $wf_users = $wf_ai = [];
                foreach ((json_decode((string)@file_get_contents(WIKI_SYSTEM_DATA . 'users.json'), true)['users'] ?? []) as $_u) {
                    if (!empty($_u['is_ai'])) $wf_ai[] = ['uid' => (int)$_u['uid'], 'name' => (string)($_u['name'] ?? ''),
                                                          'disabled' => wiki_ai_disabled($_u)];
                    else $wf_users[] = ['uid' => (int)$_u['uid'], 'name' => (string)($_u['name'] ?? ''),
                                        'has_email' => wiki_user_notify_email($_u) !== ''];
                }
                echo json_encode(['success' => true, 'workflows' => $wf_out,
                    'spaces' => wiki_wf_list_spaces(), 'ai_users' => $wf_ai, 'users' => $wf_users,
                    'mail_configured' => is_mail_configured(),
                    'runner_stalled' => agent_job_runner_stalled(),
                    'runner_interval' => agent_job_runner_interval()]);
                break;

            case 'admin_save_workflow':
                $wf_in = json_decode((string)($_POST['workflow'] ?? ''), true);
                if (!is_array($wf_in)) throw new Exception('Malformed request.');
                $wf_ai_uids = $wf_user_uids = [];
                foreach ((json_decode((string)@file_get_contents(WIKI_SYSTEM_DATA . 'users.json'), true)['users'] ?? []) as $_u) {
                    if (!empty($_u['is_ai'])) $wf_ai_uids[] = (int)$_u['uid']; else $wf_user_uids[] = (int)$_u['uid'];
                }
                $wf_clean = wiki_workflow_normalize($wf_in, $wf_ai_uids, $wf_user_uids);
                $wf_id    = trim((string)($wf_in['id'] ?? ''));
                $wf_actor = get_current_actor();
                $wf_saved = wiki_workflows_mutate(function (array &$list) use ($wf_id, $wf_clean, $wf_actor) {
                    if ($wf_id !== '') {
                        foreach ($list as &$w) {
                            if (($w['id'] ?? '') !== $wf_id) continue;
                            // Saving is a fresh start: switching it back on after an
                            // automatic switch-off clears the count that caused it.
                            $w = array_merge($w, $wf_clean, ['updated_at' => date('c')]);
                            if (!empty($wf_clean['enabled'])) {
                                unset($w['disabled_reason']);
                                $w['stats']['failures'] = 0;
                            }
                            return $w;
                        }
                        unset($w);
                        throw new Exception('Workflow not found.');
                    }
                    $new = ['id' => 'wf_' . bin2hex(random_bytes(6))] + $wf_clean + [
                        'created_by' => ['uid' => $wf_actor['uid'] ?? null, 'name' => $wf_actor['name'] ?? null],
                        'created_at' => date('c'), 'updated_at' => date('c'), 'stats' => [],
                    ];
                    $list[] = $new;
                    return $new;
                });
                // The previous value of a watched field cannot be read after a write, so it
                // is remembered; record it now for every page, or the first change is missed.
                if (in_array('fm_changed', wiki_wf_trigger_types($wf_saved), true)) wiki_workflow_seed_fm($wf_saved);
                else wiki_wf_forget_state($wf_saved['id']);
                wiki_audit_log($wf_id === '' ? 'create' : 'update', 'success',
                    ['object_category' => 'workflow', 'object' => $wf_saved['name'], 'object_id' => $wf_saved['id']]);
                echo json_encode(['success' => true, 'workflow' => $wf_saved]);
                break;

            case 'admin_toggle_workflow':
                $wf_id = trim((string)($_POST['id'] ?? ''));
                $wf_on = !empty($_POST['enabled']) && $_POST['enabled'] !== '0' && $_POST['enabled'] !== 'false';
                $wf_saved = wiki_workflows_mutate(function (array &$list) use ($wf_id, $wf_on) {
                    foreach ($list as &$w) {
                        if (($w['id'] ?? '') !== $wf_id) continue;
                        $w['enabled'] = $wf_on;
                        if ($wf_on) { unset($w['disabled_reason']); $w['stats']['failures'] = 0; }
                        return $w;
                    }
                    unset($w);
                    return null;
                });
                if (!$wf_saved) throw new Exception('Workflow not found.');
                if ($wf_on) wiki_workflow_seed_fm($wf_saved);
                wiki_audit_log('update', 'success', ['object_category' => 'workflow', 'object' => $wf_saved['name'],
                    'object_id' => $wf_id, 'enabled' => $wf_on ? 'on' : 'off']);
                echo json_encode(['success' => true, 'workflow' => $wf_saved]);
                break;

            case 'admin_delete_workflow':
                $wf_id = trim((string)($_POST['id'] ?? ''));
                $wf_gone = wiki_workflows_mutate(function (array &$list) use ($wf_id) {
                    foreach ($list as $i => $w) {
                        if (($w['id'] ?? '') !== $wf_id) continue;
                        array_splice($list, $i, 1);
                        return $w;
                    }
                    return null;
                });
                if (!$wf_gone) throw new Exception('Workflow not found.');
                wiki_wf_forget_state($wf_id);
                // Waiting runs would only be skipped by the runner; drop them now.
                wiki_wf_queue_mutate(function (array &$runs) use ($wf_id) {
                    $runs = array_values(array_filter($runs, fn($r) =>
                        !(($r['workflow_id'] ?? '') === $wf_id && ($r['state'] ?? '') === 'queued')));
                });
                wiki_audit_log('delete', 'success', ['object_category' => 'workflow', 'object' => $wf_gone['name'], 'object_id' => $wf_id]);
                echo json_encode(['success' => true]);
                break;

            case 'admin_get_workflow_runs':
                $wf_id = trim((string)($_GET['id'] ?? ''));
                $wf_list = array_values(array_filter(wiki_wf_queue_read(), fn($r) => ($r['workflow_id'] ?? '') === $wf_id));
                usort($wf_list, fn($a, $b) => strcmp((string)($b['finished_at'] ?? $b['created_at'] ?? ''),
                                                      (string)($a['finished_at'] ?? $a['created_at'] ?? '')));
                // Queued and running first: they are what an admin is waiting on.
                usort($wf_list, fn($a, $b) => (int)in_array($b['state'] ?? '', ['queued', 'running'], true)
                                            - (int)in_array($a['state'] ?? '', ['queued', 'running'], true));
                $wf_list = array_map(function ($r) {
                    unset($r['base_url'], $r['chain']);
                    $r['has_log'] = !empty($r['log_file']) && is_file($r['log_file']);
                    unset($r['log_file']);
                    return $r;
                }, array_slice($wf_list, 0, 200));
                if (($_GET['log'] ?? '') !== '') {
                    $wf_log = '';
                    foreach (wiki_wf_queue_read() as $_r) {
                        if (($_r['id'] ?? '') === $_GET['log'] && ($_r['workflow_id'] ?? '') === $wf_id
                            && !empty($_r['log_file']) && is_file($_r['log_file'])) $wf_log = (string)file_get_contents($_r['log_file']);
                    }
                    echo json_encode(['success' => true, 'log' => $wf_log]);
                    break;
                }
                echo json_encode(['success' => true, 'runs' => $wf_list]);
                break;

            // Recent failed runs of every workflow, for the failure toast (modules/workflow_watch).
            // A week back, so a browser opened on Monday still has the baseline it compares
            // against; the toast itself only announces what fails after the page loaded.
            case 'admin_workflow_failures':
                $wf_since = time() - 7 * 86400;
                $wf_names = [];
                foreach (wiki_workflows_all() as $_w) $wf_names[$_w['id'] ?? ''] = (string)($_w['name'] ?? '');
                $wf_fail = [];
                foreach (wiki_wf_queue_read() as $_r) {
                    if (($_r['state'] ?? '') !== 'error') continue;
                    if ((strtotime((string)($_r['finished_at'] ?? '')) ?: 0) < $wf_since) continue;
                    $wf_fail[] = [
                        'id'            => (string)($_r['id'] ?? ''),
                        'workflow_id'   => (string)($_r['workflow_id'] ?? ''),
                        // The current name when the workflow still exists: it may have been
                        // renamed since, and the toast should name what the admin will find.
                        'workflow_name' => $wf_names[$_r['workflow_id'] ?? ''] ?? (string)($_r['workflow_name'] ?? ''),
                        'space'         => (string)($_r['space'] ?? ''),
                        'path'          => (string)($_r['path'] ?? ''),
                        'error'         => (string)($_r['error'] ?? ''),
                        'finished_at'   => (string)($_r['finished_at'] ?? ''),
                        'has_log'       => !empty($_r['log_file']) && is_file($_r['log_file']),
                    ];
                }
                usort($wf_fail, fn($a, $b) => strcmp($b['finished_at'], $a['finished_at']));
                echo json_encode(['success' => true, 'runs' => array_slice($wf_fail, 0, 50)]);
                break;

            case 'admin_test_workflow':
                require_once __DIR__ . '/workflow_runner.php';
                $wf_in = json_decode((string)($_POST['workflow'] ?? ''), true);
                if (!is_array($wf_in)) throw new Exception('Malformed request.');
                $wf_ai_uids = $wf_user_uids = [];
                foreach ((json_decode((string)@file_get_contents(WIKI_SYSTEM_DATA . 'users.json'), true)['users'] ?? []) as $_u) {
                    if (!empty($_u['is_ai'])) $wf_ai_uids[] = (int)$_u['uid']; else $wf_user_uids[] = (int)$_u['uid'];
                }
                // Validated exactly as a save would, so a test cannot pass what saving refuses.
                $wf_clean = ['id' => (string)($wf_in['id'] ?? '')] + wiki_workflow_normalize($wf_in, $wf_ai_uids, $wf_user_uids);
                $wf_space = (string)($_POST['test_space'] ?? '');
                if ($wf_space !== '' && !in_array($wf_space, wiki_wf_list_spaces(), true)) throw new Exception('Unknown space.');
                $wf_actor = get_current_actor();
                echo json_encode(['success' => true, 'preview' => wiki_workflow_preview($wf_clean, $wf_space,
                    (string)($_POST['test_path'] ?? ''), ['uid' => $wf_actor['uid'] ?? null, 'name' => $wf_actor['name'] ?? null, 'is_ai' => false])]);
                break;

            case 'admin_run_workflow':
                // The *saved* definition, never the form: what runs for real is what will
                // run when the trigger fires.
                require_once __DIR__ . '/workflow_runner.php';
                $wf_run_def = wiki_workflow_get(trim((string)($_POST['id'] ?? '')));
                if (!$wf_run_def) throw new Exception('Save the workflow before running it.');
                $wf_space = (string)($_POST['test_space'] ?? '');
                if ($wf_space !== '' && !in_array($wf_space, wiki_wf_list_spaces(), true)) throw new Exception('Unknown space.');
                $wf_path = _wiki_wf_rel((string)($_POST['test_path'] ?? ''));
                if ($wf_path === '') throw new Exception('Choose the page to run it for.');
                if (!is_file(wiki_wf_space_dir($wf_space) . '/' . $wf_path)) throw new Exception('That page does not exist.');
                $wf_actor = get_current_actor();
                @set_time_limit(120);
                $wf_done = wiki_workflow_run_now($wf_run_def, $wf_space, $wf_path,
                    ['uid' => $wf_actor['uid'] ?? null, 'name' => $wf_actor['name'] ?? null, 'is_ai' => false]);
                wiki_audit_log('update', 'success', ['object_category' => 'workflow', 'object' => $wf_run_def['name'],
                    'object_id' => $wf_run_def['id'], 'run' => 'manual', 'page' => $wf_path]);
                unset($wf_done['base_url'], $wf_done['chain'], $wf_done['log_file']);
                echo json_encode(['success' => true, 'run' => $wf_done]);
                break;

            case 'admin_get_mcp_servers':
                $mcp_out = array_map(fn($s) => [
                    'id'             => $s['id']        ?? '',
                    'name'           => $s['name']       ?? '',
                    'url'            => $s['url']        ?? '',
                    'auth_token_set' => !empty($s['auth_token']),
                    'auth_header'    => $s['auth_header'] ?? 'Authorization',
                    'auth_prefix'    => array_key_exists('auth_prefix', $s) ? $s['auth_prefix'] : 'Bearer',
                    'extra_headers'  => $s['extra_headers'] ?? [],
                    'wiki_native'    => !empty($s['wiki_native']),
                    'search_tool'    => $s['search_tool'] ?? '',
                    'search_arg'     => $s['search_arg']  ?? '',
                    'instructions'   => $s['instructions'] ?? '',
                    'created_at'     => $s['created_at'] ?? '',
                ], _load_mcp_servers());
                echo json_encode(['success' => true, 'data' => $mcp_out]);
                break;

            case 'admin_save_mcp_server':
                $mcp_id    = trim($_POST['id']         ?? '');
                $mcp_name  = trim($_POST['name']       ?? '');
                $mcp_url   = trim($_POST['url']        ?? '');
                $mcp_token = $_POST['auth_token']      ?? '';
                $mcp_auth_header = trim($_POST['auth_header'] ?? '');
                $mcp_auth_prefix = array_key_exists('auth_prefix', $_POST) ? trim($_POST['auth_prefix']) : 'Bearer';
                $mcp_extra_headers = _sanitize_extra_headers(json_decode($_POST['extra_headers'] ?? '[]', true));
                $mcp_native = !empty($_POST['wiki_native']) && $_POST['wiki_native'] !== '0' && $_POST['wiki_native'] !== 'false';
                $mcp_search_tool = trim($_POST['search_tool'] ?? '');
                $mcp_search_arg  = trim($_POST['search_arg']  ?? '');
                // Shared guidance for every AI user that enables this server — see
                // wiki_mcp_guidance(). Capped: it goes into every system prompt.
                $mcp_instructions = mb_substr(trim($_POST['instructions'] ?? ''), 0, 4000);
                if (!$mcp_name) throw new Exception('MCP server name is required.');
                if (!$mcp_url)  throw new Exception('MCP server URL is required.');
                $mcp_servers = _load_mcp_servers();
                if ($mcp_id !== '') {
                    $found_mcp = false;
                    foreach ($mcp_servers as &$_ms) {
                        if (($_ms['id'] ?? '') !== $mcp_id) continue;
                        $_ms['name'] = $mcp_name;
                        $_ms['url']  = $mcp_url;
                        $_ms['auth_header'] = $mcp_auth_header;
                        $_ms['auth_prefix'] = $mcp_auth_prefix;
                        $_ms['extra_headers'] = $mcp_extra_headers;
                        $_ms['wiki_native'] = $mcp_native;
                        $_ms['search_tool'] = $mcp_search_tool;
                        $_ms['search_arg']  = $mcp_search_arg;
                        $_ms['instructions'] = $mcp_instructions;
                        if ($mcp_token !== '') $_ms['auth_token'] = $mcp_token;
                        $found_mcp = true;
                        break;
                    }
                    unset($_ms);
                    if (!$found_mcp) throw new Exception('MCP server not found.');
                } else {
                    $mcp_servers[] = [
                        'id'          => bin2hex(random_bytes(16)),
                        'name'        => $mcp_name,
                        'url'         => $mcp_url,
                        'auth_token'  => $mcp_token,
                        'auth_header' => $mcp_auth_header,
                        'auth_prefix' => $mcp_auth_prefix,
                        'extra_headers' => $mcp_extra_headers,
                        'wiki_native' => $mcp_native,
                        'search_tool' => $mcp_search_tool,
                        'search_arg'  => $mcp_search_arg,
                        'instructions' => $mcp_instructions,
                        'created_at'  => date('c'),
                    ];
                }
                _save_mcp_servers($mcp_servers);
                echo json_encode(['success' => true]);
                break;

            case 'admin_delete_mcp_server':
                $del_mcp_id = trim($_POST['id'] ?? '');
                if (!$del_mcp_id) throw new Exception('Missing id.');
                _save_mcp_servers(array_values(array_filter(_load_mcp_servers(), fn($s) => ($s['id'] ?? '') !== $del_mcp_id)));
                echo json_encode(['success' => true]);
                break;

            case 'admin_test_mcp_server':
                $test_mcp_id    = trim($_POST['id']         ?? '');
                if ($test_mcp_id !== '') {
                    $test_server = null;
                    foreach (_load_mcp_servers() as $_ts) {
                        if (($_ts['id'] ?? '') === $test_mcp_id) { $test_server = $_ts; break; }
                    }
                    if (!$test_server) throw new Exception('MCP server not found.');
                } else {
                    // Unsaved server — test the form values as entered.
                    $test_server = [
                        'url'         => trim($_POST['url']        ?? ''),
                        'auth_token'  => $_POST['auth_token']      ?? '',
                        'auth_header' => trim($_POST['auth_header'] ?? ''),
                        'auth_prefix' => array_key_exists('auth_prefix', $_POST) ? trim($_POST['auth_prefix']) : 'Bearer',
                        'extra_headers' => _sanitize_extra_headers(json_decode($_POST['extra_headers'] ?? '[]', true)),
                    ];
                }
                $test_mcp_url = $test_server['url'] ?? '';
                if (!$test_mcp_url) throw new Exception('URL is required.');
                $test_res = _mcp_jsonrpc_test($test_mcp_url, _mcp_auth_header($test_server), 'tools/list', [], _extra_header_lines($test_server['extra_headers'] ?? []));
                if (!$test_res['ok']) {
                    echo json_encode(['success' => false, 'message' => 'Connection failed: ' . $test_res['error']]);
                    break;
                }
                $raw_tools  = $test_res['data']['tools'] ?? [];
                $tools_out  = array_map(fn($t) => [
                    'name'        => $t['name']        ?? '',
                    'description' => $t['description'] ?? '',
                ], $raw_tools);
                echo json_encode(['success' => true, 'tool_count' => count($tools_out), 'tools' => $tools_out]);
                break;

            // ── Email settings (mailer.php): the setup checklist's email wizard ───────────
            // config.php, when it configures a provider, is in charge and these only report
            // it. The key is never sent to the browser: a hint of its last characters is.
            case 'admin_mail_settings':
                $ms_const = _wiki_mail_from_constants();
                $ms_stored = wiki_mail_stored();
                echo json_encode(['success' => true,
                    'current'        => wiki_mail_public(wiki_mail_config()),
                    'stored'         => $ms_stored ? wiki_mail_public($ms_stored + ['source' => 'wiki']) : null,
                    // config.php names a provider but leaves something out: worth saying,
                    // since it is easy to think it is what is sending.
                    'config_partial' => $ms_const !== null && wiki_mail_incomplete($ms_const) !== '',
                    'test_to'        => (string)($_SESSION['user']['email'] ?? ''),
                    'app_title'      => APP_TITLE]);
                break;

            case 'admin_mail_test':
            case 'admin_mail_save':
                if ($_SERVER['REQUEST_METHOD'] !== 'POST') throw new Exception('POST required.');
                if ($_REQUEST['action'] === 'admin_mail_save' && wiki_mail_config()['source'] === 'config') {
                    throw new Exception('Email is set in config.php, which takes precedence. Change it there.');
                }
                $mt_cfg = wiki_mail_normalize($_POST);
                // A blank key is "the one already stored", for the same provider only — a key
                // for one service is never tried against another.
                $mt_prev = wiki_mail_stored();
                if ($mt_cfg['api_key'] === '' && $mt_prev && $mt_prev['provider'] === $mt_cfg['provider']) $mt_cfg['api_key'] = $mt_prev['api_key'];
                $mt_missing = wiki_mail_incomplete($mt_cfg);
                if ($mt_missing !== '') {
                    echo json_encode(['success' => false, 'missing' => $mt_missing, 'message' => 'Missing or invalid: ' . $mt_missing]);
                    break;
                }
                if ($_REQUEST['action'] === 'admin_mail_test') {
                    $mt_to = trim((string)($_POST['to'] ?? ''));
                    if (!filter_var($mt_to, FILTER_VALIDATE_EMAIL)) throw new Exception('Enter an address to send the test to.');
                    $mt_res = wiki_mail_send($mt_cfg, $mt_to, '', APP_TITLE . ' — test email', wiki_mail_test_body());
                    echo json_encode($mt_res['ok'] ? ['success' => true, 'to' => $mt_to]
                                                   : ['success' => false, 'message' => $mt_res['error']]);
                    break;
                }
                if (!wiki_mail_store($mt_cfg)) throw new Exception('Could not write mail_settings.json.');
                echo json_encode(['success' => true, 'current' => wiki_mail_public(wiki_mail_config())]);
                break;

            case 'admin_mail_remove':
                if ($_SERVER['REQUEST_METHOD'] !== 'POST') throw new Exception('POST required.');
                if (!wiki_mail_store(['provider' => ''])) throw new Exception('Could not remove mail_settings.json.');
                echo json_encode(['success' => true, 'current' => wiki_mail_public(wiki_mail_config())]);
                break;

            // ── The setup checklist (setup.php, modules/setup) ───────────────────────────
            case 'admin_setup_status':
                // Worked out from the configuration on every call: an item undone later
                // shows as undone again. The provider cards come with it — the wizard is
                // reached only from here, and only an administrator sees either.
                wiki_setup_pin_default();
                $ss_items = wiki_setup_status();
                echo json_encode(['success' => true, 'items' => $ss_items,
                    'complete' => wiki_setup_complete($ss_items),
                    'startup'  => wiki_setup_startup_pref(),
                    'presets'  => llm_presets()]);
                break;

            case 'admin_setup_startup':
                if ($_SERVER['REQUEST_METHOD'] !== 'POST') throw new Exception('POST required.');
                $ss_on = ($_POST['on'] ?? '') === '1';
                if (!wiki_setup_set_startup_pref($ss_on)) throw new Exception('Could not save the setting.');
                echo json_encode(['success' => true, 'startup' => $ss_on]);
                break;

            case 'admin_test_llm_connection':
                // One test for both forms. The provider form posts its fields (a key typed
                // but not yet saved is what is being tested); the AI user form posts only
                // the connection id and its model. A blank key means "the stored one",
                // resolved here — it is never sent to the browser.
                $tc_id   = trim($_POST['id'] ?? '');
                $tc_base = $tc_id !== '' ? wiki_llm_connection($tc_id) : null;
                if ($tc_id !== '' && $tc_base === null) throw new Exception('LLM provider not found.');
                $tc_provider = trim($_POST['provider'] ?? '') ?: ($tc_base['provider'] ?? 'openai');
                $tc_url      = array_key_exists('api_url', $_POST) ? trim($_POST['api_url']) : (string)($tc_base['api_url'] ?? '');
                if ($tc_url === '') $tc_url = llm_default_url($tc_provider);
                $tc_key      = (string)($_POST['api_key'] ?? '') ?: (string)($tc_base['api_key'] ?? '');
                $tc_headers  = array_key_exists('extra_headers', $_POST)
                    ? json_decode($_POST['extra_headers'], true) : ($tc_base['extra_headers'] ?? []);
                $tc_model    = trim($_POST['model'] ?? '');
                if (!$tc_model) throw new Exception('Model is required.');
                if (!$tc_key)   throw new Exception('API key is required.');
                $tc_res = _test_ai_connection($tc_provider, $tc_url, $tc_key, $tc_model, _extra_header_lines($tc_headers));
                if (!$tc_res['ok']) {
                    echo json_encode(['success' => false, 'message' => $tc_res['error']]);
                    break;
                }
                echo json_encode(['success' => true, 'reply' => $tc_res['reply']]);
                break;

            case 'admin_get_llm_connections':
                $lc_users = json_decode(@file_get_contents(WIKI_SYSTEM_DATA . 'users.json') ?: '{}', true)['users'] ?? [];
                $lc_out = [];
                foreach (wiki_llm_connections() as $c) {
                    $pub = wiki_llm_connection_public($c);
                    $pub['provider_label'] = llm_provider((string)($c['provider'] ?? 'openai'))['label'] ?? '';
                    // Which models are in use on it: the provider form's Test needs one,
                    // and offering the one an AI user already runs saves typing it.
                    $pub['used_by'] = [];
                    $pub['models']  = [];
                    foreach ($lc_users as $u) {
                        if (empty($u['is_ai']) || ($u['ai_config']['connection_id'] ?? '') !== ($c['id'] ?? '')) continue;
                        $pub['used_by'][] = (string)($u['name'] ?? '');
                        $m = trim((string)($u['ai_config']['model'] ?? ''));
                        if ($m !== '' && !in_array($m, $pub['models'], true)) $pub['models'][] = $m;
                    }
                    $lc_out[] = $pub;
                }
                echo json_encode(['success' => true, 'data' => $lc_out]);
                break;

            case 'admin_save_llm_connection':
                $lc_id       = trim($_POST['id'] ?? '');
                $lc_name     = mb_substr(trim($_POST['name'] ?? ''), 0, 100);
                $lc_provider = trim($_POST['provider'] ?? 'openai');
                $lc_url      = trim($_POST['api_url'] ?? '');
                $lc_key      = (string)($_POST['api_key'] ?? '');
                $lc_headers  = _sanitize_extra_headers(json_decode($_POST['extra_headers'] ?? '[]', true));
                if ($lc_name === '') throw new Exception('Name is required.');
                if (!in_array($lc_provider, array_column(llm_providers(), 'id'), true)) throw new Exception('Unknown provider type.');
                $lc_all = wiki_llm_connections();
                foreach ($lc_all as $c) {
                    if (($c['id'] ?? '') !== $lc_id && mb_strtolower((string)($c['name'] ?? '')) === mb_strtolower($lc_name)) {
                        throw new Exception('Another LLM provider already has that name.');
                    }
                }
                if ($lc_id !== '') {
                    $lc_found = false;
                    foreach ($lc_all as $i => $c) {
                        if (($c['id'] ?? '') !== $lc_id) continue;
                        $lc_all[$i]['name']          = $lc_name;
                        $lc_all[$i]['provider']      = $lc_provider;
                        $lc_all[$i]['api_url']       = $lc_url;
                        $lc_all[$i]['extra_headers'] = $lc_headers;
                        if ($lc_key !== '') $lc_all[$i]['api_key'] = $lc_key;   // blank = keep
                        unset($lc_all[$i]['migrated']);
                        $lc_found = true;
                        break;
                    }
                    if (!$lc_found) throw new Exception('LLM provider not found.');
                } else {
                    $lc_id = wiki_llm_connection_new_id();
                    $lc_all[] = [
                        'id' => $lc_id, 'name' => $lc_name, 'provider' => $lc_provider, 'api_url' => $lc_url,
                        'api_key' => $lc_key, 'extra_headers' => $lc_headers, 'created_at' => date('c'),
                    ];
                }
                if (!wiki_llm_connections_save($lc_all)) throw new Exception('Could not write llm_connections.json.');
                echo json_encode(['success' => true, 'id' => $lc_id]);
                break;

            case 'admin_delete_llm_connection':
                $lc_del = trim($_POST['id'] ?? '');
                if ($lc_del === '') throw new Exception('Missing id.');
                // Refused while in use, naming who: deleting it would leave those AI users
                // with no way to reach a model, and the first anyone would hear of it is a
                // failed reply in a chat thread.
                $lc_in_use = wiki_llm_connection_users($lc_del);
                if ($lc_in_use) {
                    echo json_encode(['success' => false, 'in_use' => array_values($lc_in_use),
                                      'message' => 'Still used by: ' . implode(', ', $lc_in_use)]);
                    break;
                }
                wiki_llm_connections_save(array_values(array_filter(wiki_llm_connections(), fn($c) => ($c['id'] ?? '') !== $lc_del)));
                echo json_encode(['success' => true]);
                break;

            default:
                throw new Exception('Invalid action.');
        }
        wiki_audit_finish($_audit, 'success', '', $indexer, $_audit_space);
        // A hint, never a payload: "the user list moved, re-read get_user_list". Fired only
        // when what browsers are shown changed — not for a lastLogin or mentionsSeenAt write.
        if ($_users_rev_before !== null && wiki_users_rev() !== $_users_rev_before) {
            wiki_realtime_publish(wiki_rt_topic_users());
        }
    } catch (Exception $e) {
        wiki_audit_finish($_audit, 'failure', $e->getMessage(), null, $_audit_space);
        header("HTTP/1.1 500 Internal Server Error");
        echo json_encode(['success' => false, 'message' => $e->getMessage()]);
    }
    exit;
}
?>