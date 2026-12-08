<?php
// Astucia Wiki — Copyright (C) 2026 Mads Rotwitt
// Free software under the GNU GPL v3 or later. See LICENSE for the full notice,
// or <https://www.gnu.org/licenses/>. Distributed WITHOUT ANY WARRANTY.
//
// What the wiki tells an outside agent or script about its API: the "API Agent
// Instructions" an administrator copies from an AI user's or an API account's form
// (`api_agent_instructions`), and the machine-readable schema (`api_schema`).
//
// Both lived inline in api.php's switch and drifted from the actions they describe:
// update_tags was documented with `file=` and comma-separated tags (it takes the page id
// and a JSON list), get_path_from_id with `id` (it takes `pageid`), search with fields it
// does not return, and nothing mentioned MCP, Spaces or files libraries.
// tests/api_agent_instructions.test.sh runs the documented calls against a real wiki, and
// checks every action named here exists, so the text cannot quietly go wrong again.

/**
 * The instructions, with the account they are for when one is given — [name, kind
 * ('ai'|'api'), role, spaces (null = every Space)]. The token is never known here: it is
 * stored as a hash, so the text carries YOUR_TOKEN_HERE, which the admin panel replaces
 * when it has just shown the token.
 */
function wiki_api_agent_instructions(string $base_url, ?array $account = null): string {
    $mcp_url = preg_replace('#api\.php$#', 'mcp.php', $base_url);
    $token   = 'YOUR_TOKEN_HERE';
    $site    = preg_replace('#/api\.php$#', '/', $base_url);

    $who = '';
    if ($account) {
        $kind   = ($account['kind'] ?? '') === 'ai' ? 'AI user' : 'API account';
        $role   = (string)($account['role'] ?? 'editor');
        $rights = $role === 'reader' ? 'reader — may read, not write'
                : ($role === 'commenter' ? 'commenter — may read and post chat messages (post_chat_message, or wiki_post_chat on MCP); may not change content or start an AI user — an AI mention in a message is ignored'
                : ($role === 'admin' ? 'admin — may read and write' : 'editor — may read and write'));
        $spaces = $account['spaces'] ?? null;
        $who = "## This account\n\n"
             . "Name   : " . ($account['name'] ?? '') . " ({$kind})\n"
             . "Role   : {$rights}\n"
             . "Spaces : " . (is_array($spaces) && $spaces ? implode(', ', $spaces) : 'every Space') . "\n"
             . "REST   : " . [
                   'no'     => 'not allowed — this AI user\'s token works on MCP only (an administrator can allow REST)',
                   'reader' => 'allowed, read-only (no writing tool is ticked for this AI user)',
                   'yes'    => 'allowed',
               ][$account['rest'] ?? 'yes'] . "\n"
             . (($account['kind'] ?? '') === 'ai'
                 ? "Its own instructions : " . (!empty($account['shares_prompt'])
                       ? "sent to MCP clients — in the handshake, and as the MCP prompt ai_user_instructions"
                       : "not sent to MCP clients") . "\n"
                 : '')
             . "\n";
    }

    return
"These instructions let an AI agent — or a script — use Astucia Wiki through its API with one\n" .
"account's token. Paste them into the agent's instructions, or follow them in code.\n" .
"\n" .
$who .
"## Two ways in, one token\n" .
"\n" .
"1. MCP — for an AI agent or an MCP client (Claude Code, Cursor, an agent framework …).\n" .
"   Endpoint  : {$mcp_url}?space=SpaceName\n" .
"   Transport : Streamable HTTP, JSON-RPC 2.0 over POST\n" .
"   Auth      : Authorization: Bearer {$token}\n" .
"   tools/list returns every tool this account may use, each described: reading, searching\n" .
"   and writing pages, lists and their items, tags and the taxonomy, chats, files libraries,\n" .
"   people to mention. One MCP connection works in the one Space named by ?space=.\n" .
"   This is the better route for an agent: the tools are made for it and describe themselves.\n" .
"\n" .
"2. REST — for scripts, and for what the tools do not cover. An AI user's token may use it\n" .
"   only when an administrator allowed REST access for that AI user; an API account always may.\n" .
"   Endpoint  : {$base_url}?action=…\n" .
"   Auth      : Authorization: Bearer {$token}\n" .
"   The actions are listed below; ?action=api_schema returns them machine-readable.\n" .
"\n" .
"## Spaces\n" .
"\n" .
"Content is organised in Spaces. GET {$base_url}?action=list_spaces returns the Spaces this\n" .
"token can reach (\"data\"), and which of them are read-only (\"readonly\"). Name the Space on\n" .
"every REST call — ?space=SpaceName in the URL works for GET and POST alike. Without it a call\n" .
"goes to the wiki's root, outside every Space, which is not where the content is.\n" .
"\n" .
"## Responses and paths\n" .
"\n" .
"Every response is JSON: {\"success\":true,…} or {\"success\":false,\"message\":\"reason\"}.\n" .
"Paths are relative to the Space, e.g. \"Folder/Page.md\", and case-sensitive.\n" .
"Page types: .md Markdown page · .list structured list · .json data page · .chat chat thread ·\n" .
".drawio diagram · .search saved search. A folder marked as a files library holds uploaded\n" .
"files (PDFs, spreadsheets, images …) that are not pages.\n" .
"Every page has a stable numeric id; link to it as [Title](?pageid=ID&space=SPACE).\n" .
"\n" .
"## Page content\n" .
"\n" .
".md pages are Markdown with these wiki extensions:\n" .
"  ```mermaid fenced block  renders as a diagram (flowchart, sequence, state, ER, gantt, pie,\n" .
"                           xychart). Write one instead of ASCII art or an image link.\n" .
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
"A page may start with a YAML front-matter block (--- … ---). Keep it as it is when rewriting\n" .
"a page; `get` returns the page without it and `save` keeps the one on disk.\n" .
"Preserve these constructs verbatim when rewriting a page that already uses them.\n" .
"\n" .
"## REST actions\n" .
"\n" .
"### List the Spaces this token can reach\n" .
"GET {$base_url}?action=list_spaces\n" .
"Returns: {\"success\":true,\"data\":[\"Main\",\"Sales\"],\"readonly\":[…]}\n" .
"\n" .
"### List every file and folder in a Space\n" .
"GET {$base_url}?action=list&space=Main\n" .
"Returns a recursive tree: [{\"name\",\"path\",\"type\":\"file|folder\",\"id\",\"tags\",\"children\"},…]\n" .
"\n" .
"### Read a page\n" .
"GET {$base_url}?action=get&space=Main&file=Folder/Page.md\n" .
"Returns: {\"success\":true,\"data\":\"<content>\",\"rev\":\"<revision>\",…}\n" .
"\n" .
"### Save (overwrite) a page\n" .
"POST {$base_url}?action=save&space=Main&file=Folder/Page.md&base=<rev from get>\n" .
"Body: the raw page content as plain text (not form-encoded).\n" .
"With base, a page somebody changed since you read it is not overwritten: the answer is\n" .
"HTTP 409 with what is on disk now — read it again, merge, and save with the new rev.\n" .
"Returns: {\"success\":true,…,\"rev\":\"<new revision>\"}\n" .
"\n" .
"### Create a page\n" .
"POST {$base_url}?action=create_file&space=Main\n" .
"Body (form-encoded): path=Folder/NewPage.md  (optional: &template=meeting-notes —\n" .
"?action=list_md_templates lists the Space's templates). The folder must exist: create it\n" .
"first with create_folder. An existing page is never replaced (\"File already exists.\").\n" .
"\n" .
"### Create a folder\n" .
"POST {$base_url}?action=create_folder&space=Main\n" .
"Body (form-encoded): path=Folder/SubFolder\n" .
"\n" .
"### Search\n" .
"GET {$base_url}?action=search&space=Main&query=keyword  (&all_spaces=1 for every Space)\n" .
"Returns: {\"success\":true,\"data\":[{\"id\",\"path\",\"space\",\"header\",\"preview\"},…]}\n" .
"\n" .
"### Pages with a tag\n" .
"GET {$base_url}?action=get_pages_by_tag&space=Main&tag=tagname  (a taxonomy path such as\n" .
"Department/Finance also finds the tags below it)\n" .
"Returns: {\"success\":true,\"data\":[{\"id\",\"path\"},…]}\n" .
"\n" .
"### Set a page's tags\n" .
"POST {$base_url}?action=update_tags&space=Main\n" .
"Body (form-encoded): id=<page id>&tags=[\"report\",\"weekly\"]   (tags: a JSON list; it\n" .
"replaces the page's tags. The page id is in `list` and `search` results.)\n" .
"If the wiki's taxonomy refuses a tag: {\"success\":false,\"refused\":true,\"message\":…}\n" .
"\n" .
"### Find a page by its id\n" .
"GET {$base_url}?action=get_path_from_id&space=Main&pageid=123\n" .
"Returns: {\"success\":true,\"path\":\"Folder/Page.md\"}\n" .
"\n" .
"### Read a chat thread\n" .
"GET {$base_url}?action=chat_messages&space=Main&file=Folder/Thread.chat\n" .
"Optional: &before_id=N (older), &since_id=N (newer only), &limit=50 (max 200)\n" .
"Returns: {\"success\":true,\"messages\":[{\"id\",\"name\",\"text\",\"timestamp\"},…],\"has_more\":false}\n" .
"\n" .
"### Post in a chat thread\n" .
"POST {$base_url}?action=post_chat_message&space=Main\n" .
"Body (form-encoded): file=Folder/Thread.chat&text=Your message\n" .
"@Name mentions a person, who is notified. #Name is only text when a token posts it: an AI\n" .
"user is not started this way. To ask one, use the MCP tool wiki_ask_ai_user — the question\n" .
"is posted in a thread and the AI user answers there.\n" .
"\n" .
"### Create a chat thread\n" .
"POST {$base_url}?action=create_chat&space=Main\n" .
"Body (form-encoded): path=Folder/Thread.chat  (optional: &topic=…)\n" .
"\n" .
"### Page templates\n" .
"GET {$base_url}?action=list_md_templates&space=Main\n" .
"Returns: {\"success\":true,\"templates\":[\"meeting-notes\",…]}\n" .
"\n" .
"### Files libraries\n" .
"GET  {$base_url}?action=list_folder_files&space=Main&folder_path=Files  (&sub=Reports for a\n" .
"     folder inside it) — folders and files, each file with its \"path\"\n" .
"GET  {$site}getfile.php?path=<that path>  — the file itself (same token)\n" .
"POST {$base_url}?action=upload_to_folder&space=Main  — multipart: folder_path=Files,\n" .
"     optional sub=Reports, file=@report.pdf. Nothing is overwritten: a name already taken\n" .
"     is saved as \"name (1).ext\", and the answer says the name it got.\n" .
"\n" .
"### Attach a file to a page\n" .
"POST {$base_url}?action=upload_attachment&space=Main  — multipart: page_path=Folder/Page.md,\n" .
"     file=@image.png. The answer's \"filename\" is the name it was stored under (a clash is\n" .
"     renamed). Link it from the page as ![](getfile.php?path=Folder/Page.md.uploads/<filename>&space=Main)\n" .
"\n" .
"### Full reference\n" .
"GET {$base_url}?action=api_schema  — the actions above, machine-readable.\n" .
"\n" .
"## What gets refused\n" .
"\n" .
"- Writes from a reader-role account, and any write in a read-only Space.\n" .
"- Anything in a Space this token is not allowed into.\n" .
"- A Space's skills/ folder, which only administrators change.\n" .
"- An AI user's token while an administrator has paused all AI users: HTTP 503, with the reason.\n" .
"- An AI user's token on REST, unless REST access is allowed for it: HTTP 403 — use MCP.\n" .
"\n" .
"## Guidelines\n" .
"\n" .
"- Check \"success\" before using a response; on failure, \"message\" says why.\n" .
"- Read a page before overwriting it, and save with base= so a change you did not see is not lost.\n" .
"- Search before creating a page, to avoid duplicates.\n" .
"- When rewriting Markdown, keep the page's heading structure and front matter.\n" .
"- Link pages by id ([Title](?pageid=ID&space=SPACE)), never by file path.";
}

/** The REST actions, machine-readable, for `api_schema`. The same set as the instructions. */
function wiki_api_schema(string $base_url): array {
    $q = fn($name, $req, $desc) => ['name' => $name, 'in' => 'query', 'required' => $req, 'description' => $desc];
    $p = fn($name, $req, $desc) => ['name' => $name, 'in' => 'post',  'required' => $req, 'description' => $desc];
    return [
        'success'  => true,
        'version'  => '2.0',
        'base_url' => $base_url,
        'mcp_url'  => preg_replace('#api\.php$#', 'mcp.php', $base_url),
        'auth' => [
            'header' => 'Authorization: Bearer <token>',
            'tokens' => [
                'api_account' => 'wk_sys_… — an API account, for integrations and scripts',
                'ai_user'     => 'wk_ai_…  — an AI user, borrowed by an outside agent',
            ],
            'note' => 'Generated in the admin panel and shown once. The account\'s role (admin/editor/reader) and its Spaces decide what it may do.',
        ],
        'space' => [
            'param' => 'space',
            'note'  => 'Name the Space on every call (?space=SpaceName, in the URL for GET and POST). list_spaces returns the Spaces the token can reach. Without it a call goes to the wiki root, outside every Space.',
        ],
        'conventions' => [
            'response_envelope' => '{"success":true, ...} or {"success":false,"message":"reason"}',
            'paths'             => 'Relative to the Space root, case-sensitive, e.g. "Folder/Page.md"',
            'extensions'        => '.md Markdown page, .list structured list, .json data page, .chat chat thread, .drawio diagram, .search saved search',
            'links'             => 'Link a page by its numeric id: [Title](?pageid=ID&space=SPACE)',
        ],
        'actions' => [
            ['action' => 'ping', 'method' => 'GET', 'description' => 'Health check.', 'params' => [], 'response' => ['success' => true]],
            ['action' => 'list_spaces', 'method' => 'GET', 'description' => 'The Spaces this token can reach, and which are read-only.',
             'params' => [], 'response' => ['success' => true, 'data' => ['string'], 'readonly' => ['string']]],
            ['action' => 'list', 'method' => 'GET', 'description' => 'Every file and folder in the Space, as a recursive tree.',
             'params' => [], 'response' => ['success' => true, 'data' => [['name' => 'string', 'path' => 'string', 'type' => 'file|folder', 'id' => 'int|null', 'tags' => ['string'], 'children' => '...']]]],
            ['action' => 'get', 'method' => 'GET', 'description' => 'Read a page. A Markdown page comes without its front-matter block.',
             'params' => [$q('file', true, 'Relative path, e.g. Notes/Meeting.md')],
             'response' => ['success' => true, 'data' => 'string', 'rev' => 'string (send back as base when saving)']],
            ['action' => 'save', 'method' => 'POST', 'description' => 'Overwrite a page. The body is the raw content, not form-encoded. With base, a page changed since it was read answers 409 and is not written.',
             'params' => [$q('file', true, 'Relative path'), $q('base', false, 'The rev from get'), ['name' => '(body)', 'in' => 'body', 'required' => true, 'description' => 'Raw page content']],
             'response' => ['success' => true, 'rev' => 'string']],
            ['action' => 'create_file', 'method' => 'POST', 'description' => 'Create a Markdown page, optionally from a template.',
             'params' => [$p('path', true, 'Relative path including the file name, e.g. Reports/Weekly.md. The folder must exist (create_folder).'), $p('template', false, 'Template name from list_md_templates')],
             'response' => ['success' => true]],
            ['action' => 'create_folder', 'method' => 'POST', 'description' => 'Create a folder.',
             'params' => [$p('path', true, 'Relative folder path')], 'response' => ['success' => true]],
            ['action' => 'search', 'method' => 'GET', 'description' => 'Full-text search of the Space\'s pages.',
             'params' => [$q('query', true, 'Search text'), $q('all_spaces', false, '1 to search every Space the token can reach')],
             'response' => ['success' => true, 'data' => [['id' => 'int', 'path' => 'string', 'space' => 'string', 'header' => 'string', 'preview' => 'string']]]],
            ['action' => 'get_pages_by_tag', 'method' => 'GET', 'description' => 'Pages carrying a tag (a taxonomy path also finds the tags below it).',
             'params' => [$q('tag', true, 'Tag'), $q('all_spaces', false, '1 for every Space')],
             'response' => ['success' => true, 'data' => [['id' => 'int', 'path' => 'string']]]],
            ['action' => 'update_tags', 'method' => 'POST', 'description' => 'Replace a page\'s tags. A tag the taxonomy refuses answers success:false, refused:true.',
             'params' => [$p('id', true, 'The page id'), $p('tags', true, 'A JSON list, e.g. ["report","weekly"]')],
             'response' => ['success' => true, 'tags' => ['string']]],
            ['action' => 'get_path_from_id', 'method' => 'GET', 'description' => 'A page\'s current path from its id.',
             'params' => [$q('pageid', true, 'The page id')], 'response' => ['success' => true, 'path' => 'string']],
            ['action' => 'chat_messages', 'method' => 'GET', 'description' => 'Read a chat thread, newest last, with paging.',
             'params' => [$q('file', true, 'Relative path to the .chat'), $q('before_id', false, 'Older than this message id'), $q('since_id', false, 'Newer than this message id'), $q('limit', false, 'Default 50, max 200')],
             'response' => ['success' => true, 'messages' => [['id' => 'int', 'name' => 'string', 'text' => 'string', 'timestamp' => 'ISO8601']], 'has_more' => 'bool']],
            ['action' => 'post_chat_message', 'method' => 'POST', 'description' => 'Post in a chat thread. @Name notifies a person. Posted with a token, #Name does not start an AI user — the MCP tool wiki_ask_ai_user does.',
             'params' => [$p('file', true, 'Relative path to the .chat'), $p('text', true, 'Message (Markdown)')],
             'response' => ['success' => true]],
            ['action' => 'create_chat', 'method' => 'POST', 'description' => 'Create a chat thread.',
             'params' => [$p('path', true, 'e.g. Teams/General.chat'), $p('topic', false, 'Topic line')], 'response' => ['success' => true]],
            ['action' => 'list_md_templates', 'method' => 'GET', 'description' => 'The Space\'s page templates.',
             'params' => [], 'response' => ['success' => true, 'templates' => ['string']]],
            ['action' => 'list_folder_files', 'method' => 'GET', 'description' => 'The folders and files of a files library, or of a folder inside it. Fetch a file with getfile.php?path=<its path>, same token.',
             'params' => [$q('folder_path', true, 'The library, e.g. Files'), $q('sub', false, 'A folder inside it, e.g. Reports')],
             'response' => ['success' => true, 'data' => [['type' => 'dir|file', 'name' => 'string', 'rel' => 'string', 'size' => 'int', 'mtime' => 'int', 'path' => 'string']]]],
            ['action' => 'upload_to_folder', 'method' => 'POST', 'description' => 'Upload a file into a files library (multipart). Never overwrites: a taken name becomes "name (1).ext".',
             'params' => [$p('folder_path', true, 'The library'), $p('sub', false, 'A folder inside it, created if missing'), ['name' => 'file', 'in' => 'multipart', 'required' => true, 'description' => 'The file']],
             'response' => ['success' => true, 'name' => 'string', 'renamed' => 'bool']],
            ['action' => 'upload_attachment', 'method' => 'POST', 'description' => 'Attach a file to a page (multipart).',
             'params' => [$p('page_path', true, 'The page'), ['name' => 'file', 'in' => 'multipart', 'required' => true, 'description' => 'The file']],
             'response' => ['success' => true, 'filename' => 'string (link as getfile.php?path=<page>.uploads/<filename>&space=<Space>)', 'renamed' => 'bool']],
        ],
    ];
}
