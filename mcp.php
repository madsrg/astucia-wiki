<?php
// Astucia Wiki — Copyright (C) 2026 Mads Rotwitt
// Free software under the GNU GPL v3 or later. See LICENSE for the full notice,
// or <https://www.gnu.org/licenses/>. Distributed WITHOUT ANY WARRANTY.
// =================================================================
// ASTUCIA WIKI — MCP SERVER
// Exposes the wiki_* tools (also used for in-app AI chat @mentions) over the
// Model Context Protocol: JSON-RPC 2.0 via the Streamable HTTP transport.
// https://modelcontextprotocol.io
//
// Auth: same Bearer service tokens as api.php (wk_ai_… AI users, wk_sys_…
// API accounts) — configure these in Admin → AI. Role (editor/reader)
// controls write access exactly as it does for chat/agent jobs.
//
// Stateless by design: every call re-authenticates via the Bearer token and
// rebuilds its own PageIndexer, so there is no server-held session to track —
// no Mcp-Session-Id bookkeeping is needed.
// =================================================================

require_once __DIR__ . '/config.php';
require_once __DIR__ . '/indexer.php';
require_once __DIR__ . '/service_auth.php';
require_once __DIR__ . '/git_helpers.php';
require_once __DIR__ . '/wiki_ai_tools.php';

header('Content-Type: application/json');

$ai_auth_user = resolve_service_token_auth();
if (!$ai_auth_user) {
    header('HTTP/1.1 401 Unauthorized');
    echo json_encode(['jsonrpc' => '2.0', 'id' => null, 'error' => [
        'code'    => -32001,
        'message' => 'Authentication required: Authorization: Bearer <wk_ai_… or wk_sys_…> token.',
    ]]);
    exit;
}

// GET: human/agent-readable connection info (not part of the JSON-RPC protocol itself).
if ($_SERVER['REQUEST_METHOD'] === 'GET') {
    $scheme   = (!empty($_SERVER['HTTPS']) && $_SERVER['HTTPS'] !== 'off') ? 'https' : 'http';
    $base_url = $scheme . '://' . $_SERVER['HTTP_HOST'] . strtok($_SERVER['REQUEST_URI'], '?');
    echo json_encode([
        'success'  => true,
        'protocol' => 'Model Context Protocol (MCP) — JSON-RPC 2.0 over Streamable HTTP',
        'endpoint' => $base_url,
        'auth'     => 'Authorization: Bearer <token>  (AI user or API account token from Admin → AI)',
        'space'    => 'Add ?space=SpaceName to target a specific space. Omit for the default space.',
        'note'     => 'POST JSON-RPC 2.0 requests here: initialize, tools/list, tools/call, prompts/list, prompts/get.',
    ], JSON_PRETTY_PRINT);
    exit;
}

if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
    header('HTTP/1.1 405 Method Not Allowed');
    echo json_encode(['jsonrpc' => '2.0', 'id' => null, 'error' => ['code' => -32600, 'message' => 'Only GET (info) and POST (JSON-RPC) are supported.']]);
    exit;
}

$raw  = file_get_contents('php://input');
$body = json_decode($raw, true);
if (!is_array($body)) {
    echo json_encode(['jsonrpc' => '2.0', 'id' => null, 'error' => ['code' => -32700, 'message' => 'Parse error: invalid JSON.']]);
    exit;
}

$id              = $body['id'] ?? null;
$method          = $body['method'] ?? '';
$params          = $body['params'] ?? [];
$is_notification = !array_key_exists('id', $body);

// Resolve the wiki space (mirrors api.php's ?space= convention), gated by the
// same per-Space ACL as session users: null = unrestricted, else an allowlist.
$space_dir = rtrim(PAGES_DIR, '/');
$_sp = trim($_GET['space'] ?? '');
if ($_sp !== '') {
    $_sp_safe = basename($_sp);
    $_sp_candidate = $space_dir . '/' . $_sp_safe;
    if ($_sp_safe !== '' && $_sp_safe[0] !== '.' && is_dir($_sp_candidate)) {
        $allowed_spaces = actor_spaces_filter($ai_auth_user['role'] ?? 'reader', $ai_auth_user);
        if ($allowed_spaces !== null && !in_array($_sp_safe, $allowed_spaces, true)) {
            header('HTTP/1.1 403 Forbidden');
            echo json_encode(['jsonrpc' => '2.0', 'id' => $id, 'error' => ['code' => -32001, 'message' => 'Access denied to this space.']]);
            exit;
        }
        $space_dir = $_sp_candidate;
    }
}
$indexer = new PageIndexer($space_dir);
require_once __DIR__ . '/audit.php';
wiki_audit_set_context(['via' => 'mcp']);

// Same opportunistic reconcile as api.php's bootstrap: this endpoint is separate, and
// without it an MCP client would read an index that has not seen changes made outside
// the wiki. Debounced, so the usual cost is one small stamp-file read.
$_mcp_search_idx = null;
if (defined('SEARCH_ENGINE') && SEARCH_ENGINE === 'sqlite') {
    require_once __DIR__ . '/search_index.php';
    try { $_mcp_search_idx = new SearchIndex(); } catch (\Throwable $_e) {}
}
require_once __DIR__ . '/graph.php';
require_once __DIR__ . '/index_sync.php';
try { index_sync_maybe($space_dir, $indexer, $_mcp_search_idx); } catch (\Throwable $_e) {}

switch ($method) {
    case 'initialize':
        // The wiki's conventions and this Space's rules, which an MCP client shows its model —
        // what the wiki's own AI runs are told, minus anything per-conversation. ai_core.php
        // holds the shared prompt texts; loaded only here, as the handshake is the one call
        // that needs them.
        require_once __DIR__ . '/ai_core.php';
        echo json_encode([
            'jsonrpc' => '2.0',
            'id'      => $id,
            'result'  => [
                'protocolVersion' => '2024-11-05',
                // Skills are offered as MCP prompts too, so an outside agent borrowing this
                // token can pull the same procedures in — see prompts/list below.
                'capabilities'    => ['tools' => (object)[], 'prompts' => (object)[]],
                'serverInfo'      => ['name' => 'astuciawiki', 'version' => '1.0'],
                'instructions'    => wiki_mcp_server_instructions($space_dir, $ai_auth_user),
            ],
        ]);
        break;

    case 'notifications/initialized':
    case 'notifications/cancelled':
        // Notifications carry no id and expect no JSON-RPC response body.
        header('HTTP/1.1 202 Accepted');
        break;

    case 'ping':
        echo json_encode(['jsonrpc' => '2.0', 'id' => $id, 'result' => (object)[]]);
        break;

    case 'tools/list':
        $tools = array_map(fn($t) => [
            'name'        => $t['name'],
            'description' => $t['description'],
            'inputSchema' => $t['params'],
            // Same gate as the chat and job paths: a memory tool is only listed where
            // the space keeps memories and this token's AI user learns.
            // And only the tools ticked for this AI user (US-0025); an API account gets all.
        ], wiki_ai_offered_tools(wiki_tool_definitions(wiki_ai_memory_enabled($ai_auth_user['ai_config'] ?? [])
                                 && wiki_space_dir_memory($space_dir),
                                 wiki_skills_active($space_dir, $ai_auth_user['ai_config'] ?? [])), $ai_auth_user));
        echo json_encode(['jsonrpc' => '2.0', 'id' => $id, 'result' => ['tools' => $tools]]);
        break;

    case 'prompts/list':
        // The skills that apply to this token in this space — the same two switches and
        // the same list (Space skills shadowing wiki-wide ones) the system prompt uses, so
        // an outside agent sees exactly what an inline AI would.
        $mcp_prompts = [];
        if (wiki_skills_active($space_dir, $ai_auth_user['ai_config'] ?? [])) {
            foreach (wiki_skills_list($space_dir) as $sk) {
                $mcp_prompts[] = ['name' => $sk['name'], 'description' => $sk['description'], 'arguments' => []];
            }
        }
        // The AI user's own instructions, when its administrator chose to share them.
        require_once __DIR__ . '/ai_core.php';
        if (wiki_ai_mcp_shared_prompt($ai_auth_user) !== '') {
            $mcp_prompts[] = ['name' => 'ai_user_instructions', 'arguments' => [],
                              'description' => 'The instructions of the wiki\'s AI user "' . ($ai_auth_user['name'] ?? '') . '", whose token this is — its role and remit.'];
        }
        echo json_encode(['jsonrpc' => '2.0', 'id' => $id, 'result' => ['prompts' => $mcp_prompts]]);
        break;

    case 'prompts/get':
        $mcp_pname = (string)($params['name'] ?? '');
        if ($mcp_pname === 'ai_user_instructions') {
            require_once __DIR__ . '/ai_core.php';
            $mcp_own = wiki_ai_mcp_shared_prompt($ai_auth_user);
            if ($mcp_own === '') {
                echo json_encode(['jsonrpc' => '2.0', 'id' => $id, 'error' => ['code' => -32602, 'message' => 'Unknown prompt: ' . $mcp_pname]]);
                break;
            }
            echo json_encode(['jsonrpc' => '2.0', 'id' => $id, 'result' => [
                'description' => 'The instructions of the wiki\'s AI user "' . ($ai_auth_user['name'] ?? '') . '"',
                'messages'    => [['role' => 'user', 'content' => ['type' => 'text', 'text' =>
                    'Work as the wiki\'s AI user "' . ($ai_auth_user['name'] ?? '') . '", following its instructions:' . "\n\n" . $mcp_own]]],
            ]]);
            break;
        }
        $mcp_sk    = wiki_skills_active($space_dir, $ai_auth_user['ai_config'] ?? [])
                   ? wiki_skill_read($space_dir, $mcp_pname) : ['ok' => false, 'error' => 'skills are not available here'];
        if (!$mcp_sk['ok']) {
            echo json_encode(['jsonrpc' => '2.0', 'id' => $id, 'error' => ['code' => -32602, 'message' => 'Unknown prompt: ' . $mcp_pname]]);
            break;
        }
        $mcp_found = wiki_skill_find($space_dir, $mcp_pname);
        echo json_encode(['jsonrpc' => '2.0', 'id' => $id, 'result' => [
            'description' => $mcp_found['description'] ?? '',
            'messages'    => [['role' => 'user', 'content' => ['type' => 'text', 'text' => $mcp_sk['text']]]],
        ]]);
        break;

    case 'tools/call':
        $tool_name  = $params['name'] ?? '';
        $tool_input = $params['arguments'] ?? [];
        if (!is_array($tool_input)) $tool_input = [];
        $result   = execute_ai_tool($tool_name, $tool_input, $ai_auth_user, $indexer, $space_dir);
        $is_error = str_starts_with($result, 'Error:');
        echo json_encode([
            'jsonrpc' => '2.0',
            'id'      => $id,
            'result'  => [
                'content' => [['type' => 'text', 'text' => $result]],
                'isError' => $is_error,
            ],
        ]);
        break;

    default:
        if ($is_notification) { header('HTTP/1.1 202 Accepted'); break; }
        echo json_encode(['jsonrpc' => '2.0', 'id' => $id, 'error' => ['code' => -32601, 'message' => "Method not found: {$method}"]]);
}
