#!/usr/bin/env bash
# Astucia Wiki — Copyright (C) 2026 Mads Rotwitt
# Free software under the GNU GPL v3 or later. See LICENSE for the full notice,
# or <https://www.gnu.org/licenses/>. Distributed WITHOUT ANY WARRANTY.
#
# Which wiki tools an AI user may use (US-0025). `ai_config.tools`, absent = every tool:
#
#   how a choice is stored (all ticked = no key, so nothing changes for existing AI users;
#   not sent = kept) · the model is offered only the ticked tools, in chat, in a job and on
#   MCP · a call to an unticked tool is refused on every route, naming it, and audited as a
#   denial · a reader is never offered a writing tool, ticked or not · an API account and
#   an MCP server's tools are not governed by it.
# Every refusal has a control beside it.

set -uo pipefail
cd "$(dirname "$0")"
. lib/assert.sh
. lib/fixture.sh

fixture_start otp || exit 1
fixture_space Main

LLM_DIR=$WIKI_ROOT/llm; mkdir -p "$LLM_DIR"
cat > "$LLM_DIR/router.php" <<'PHP'
<?php
// Records the tools each request offered. Model "caller": first ask for the tool named in
// the latest user text after "call:", then answer with what that tool returned.
$in = json_decode(file_get_contents('php://input'), true) ?: [];
file_put_contents(__DIR__ . '/offered', implode(',', array_map(fn($t) => $t['function']['name'] ?? $t['name'] ?? '?', $in['tools'] ?? [])) . "\n", FILE_APPEND);
header('Content-Type: application/json');
$msgs = $in['messages'] ?? [];
$last = end($msgs) ?: [];
if (($in['model'] ?? '') === 'caller' && ($last['role'] ?? '') !== 'tool') {
    $text = '';
    foreach ($msgs as $m) if (($m['role'] ?? '') === 'user') $text = is_string($m['content'] ?? null) ? $m['content'] : json_encode($m['content'] ?? '');
    preg_match('/call:(\w+)/', $text, $mm);
    echo json_encode(['choices' => [['finish_reason' => 'tool_calls', 'message' => ['role' => 'assistant', 'content' => null,
        'tool_calls' => [['id' => 'c1', 'type' => 'function', 'function' => ['name' => $mm[1] ?? 'wiki_list_pages',
            'arguments' => json_encode(['path' => 'X.md', 'content' => '# X'])]]]]]]]);
    return true;
}
$reply = ($last['role'] ?? '') === 'tool' ? 'TOOL SAID: ' . $last['content'] : 'Answered.';
echo json_encode(['choices' => [['finish_reason' => 'stop', 'message' => ['role' => 'assistant', 'content' => $reply]]]]);
return true;
PHP
LLM_PORT=$(python3 -c 'import socket;s=socket.socket();s.bind(("127.0.0.1",0));print(s.getsockname()[1]);s.close()')
( cd "$LLM_DIR" && exec php -S "127.0.0.1:$LLM_PORT" router.php ) > "$LLM_DIR/log" 2>&1 &
LLM_PID=$!
trap 'kill "$LLM_PID" 2>/dev/null; fixture_stop' EXIT
until curl -sf --max-time 2 -X POST "http://127.0.0.1:$LLM_PORT/" -d '{}' >/dev/null 2>&1; do sleep 0.1; done

printf '[{"id":"c1","name":"Stub","provider":"openai","api_url":"http://127.0.0.1:%s/v1/chat/completions","api_key":"k","extra_headers":[]}]' "$LLM_PORT" > "$WIKI_SYS/llm_connections.json"
# Narrow: may list, read and post in a chat — nothing else.
NARROW='["wiki_list_pages","wiki_read_page","wiki_post_chat"]'
fixture_users "{\"schema\":3,\"users\":[
 {\"uid\":1,\"name\":\"Admin\",\"role\":\"admin\",\"auth\":\"otp\",\"email\":\"admin@example.com\"},
 {\"uid\":2,\"name\":\"Eddie\",\"role\":\"editor\",\"auth\":\"otp\",\"email\":\"eddie@example.com\"},
 {\"uid\":-11,\"name\":\"Narrow\",\"role\":\"editor\",\"is_ai\":true,\"service_token\":\"wk_ai_narrow\",\"ai_config\":{\"connection_id\":\"c1\",\"model\":\"caller\",\"tools\":$NARROW}},
 {\"uid\":-12,\"name\":\"Full\",\"role\":\"editor\",\"is_ai\":true,\"service_token\":\"wk_ai_full\",\"ai_config\":{\"connection_id\":\"c1\",\"model\":\"caller\"}},
 {\"uid\":-13,\"name\":\"Looker\",\"role\":\"reader\",\"is_ai\":true,\"ai_config\":{\"connection_id\":\"c1\",\"model\":\"caller\",\"tools\":[\"wiki_read_page\",\"wiki_write_page\"]}},
 {\"uid\":-20,\"name\":\"Script\",\"role\":\"editor\",\"is_system\":true,\"service_token\":\"wk_sys_script\"}]}"
printf '%s\n' '{"audit_log":true}' > "$WIKI_SYS/settings.json"
ADMIN=$WIKI_ROOT/admin.jar; EDIT=$WIKI_ROOT/edit.jar
fixture_login "$ADMIN" "uid=1&name=Admin&role=admin&auth=otp"
fixture_login "$EDIT"  "uid=2&name=Eddie&role=editor&auth=otp"
get_as "$ADMIN" 'api.php?action=list_spaces' > /dev/null
fixture_page 'Main/Doc.md' '# Doc'
get_as "$ADMIN" 'api.php?action=indexfiles&space=Main' > /dev/null

offered() { tail -n 1 "$LLM_DIR/offered"; }
CHAT=$WIKI_PAGES/Main/T.chat
say() {
    printf '{"messages":[],"nextMessageId":1,"topic":"T"}' > "$CHAT"
    post_as "$EDIT" 'api.php?action=post_chat_message&space=Main' \
        "file=T.chat&text=$(python3 -c 'import urllib.parse,sys;print(urllib.parse.quote(sys.argv[1]))' "$1")" > /dev/null
}
reply() { python3 -c 'import json,sys; print(json.load(open(sys.argv[1]))["messages"][-1]["text"])' "$CHAT"; }
job() {   # job <uid> <prompt>
    (cd "$WIKI_APP" && php -r '
require_once "config.php"; require_once "indexer.php"; require_once "ai_core.php";
$users = json_decode(file_get_contents(WIKI_SYSTEM_DATA . "users.json"), true)["users"];
$ai = current(array_filter($users, fn($u) => ($u["uid"] ?? 0) == $argv[1]));
$sd = rtrim(PAGES_DIR, "/") . "/Main";
$r = run_agent_job(["id" => "t", "prompt" => $argv[2], "space" => "Main"], $ai, new PageIndexer($sd), $sd);
echo $r["error"] ? "ERROR: " . $r["error"] : "REPLY: " . $r["reply"];' -- "$1" "$2" 2>&1)
}
mcp() {   # mcp <token> <method> [tool]
    local params='{}'
    [ -n "${3:-}" ] && params="{\"name\":\"$3\",\"arguments\":{\"path\":\"Y.md\",\"content\":\"# Y\"}}"
    curl -s -X POST -H "Authorization: Bearer $1" -H 'Content-Type: application/json' \
        -d "{\"jsonrpc\":\"2.0\",\"id\":1,\"method\":\"$2\",\"params\":$params}" "$WIKI_URL/mcp.php?space=Main"
}
mcp_names() { mcp "$1" tools/list | python3 -c 'import json,sys; print(",".join(t["name"] for t in json.load(sys.stdin)["result"]["tools"]))'; }
stored() { python3 -c 'import json,sys; u=next(u for u in json.load(open(sys.argv[1]))["users"] if u["uid"]==int(sys.argv[2])); print(json.dumps(u["ai_config"].get("tools","ABSENT")))' "$WIKI_SYS/users.json" "$1"; }
save() {  # save <uid> <name> <role> <ai_config json>
    post_as "$ADMIN" 'api.php?action=admin_save_ai_user' "uid=$1&name=$2&role=$3&ai_config=$(python3 -c 'import urllib.parse,sys;print(urllib.parse.quote(sys.argv[1]))' "$4")"
}
ALL=$(cd "$WIKI_APP" && php -r 'require_once "config.php"; require_once "wiki_ai_tools.php"; echo json_encode(wiki_ai_tool_names());')

section 'Storing the choice'
R=$(get_as "$ADMIN" 'api.php?action=admin_get_ai_users')
assert_contains 'the list carries the tool catalogue'    '{"name":"wiki_write_page","write":true,"commenter":false}' "$R"
assert_contains '  with reading tools marked as such'    '{"name":"wiki_read_page","write":false,"commenter":true}' "$R"
assert_eq 'an AI user with no choice has no key (control)' '"ABSENT"' "$(stored -12)"
save -12 Full editor "{\"connection_id\":\"c1\",\"model\":\"caller\",\"tools\":$ALL}" > /dev/null
assert_eq 'every tool ticked is stored as no key'        '"ABSENT"' "$(stored -12)"
save -12 Full editor '{"connection_id":"c1","model":"caller","tools":["wiki_read_page","wiki_bogus","wiki_list_pages"]}' > /dev/null
assert_eq 'a subset is stored, unknown names dropped, in tool order' '["wiki_list_pages", "wiki_read_page"]' "$(stored -12)"
save -12 Full editor '{"connection_id":"c1","model":"caller"}' > /dev/null
assert_eq 'not sent: what is stored is kept'             '["wiki_list_pages", "wiki_read_page"]' "$(stored -12)"
READING=$(python3 -c 'import json,sys; w={"wiki_write_page","wiki_write_json","wiki_upload_file","wiki_update_list_item","wiki_add_list_item","wiki_create_list","wiki_add_tags","wiki_set_tags","wiki_mention_users","wiki_post_chat","wiki_ask_ai_user","wiki_rename_page","wiki_remember","wiki_forget"}; print(json.dumps([t for t in json.loads(sys.argv[1]) if t not in w]))' "$ALL")
save -12 Full reader "{\"connection_id\":\"c1\",\"model\":\"caller\",\"tools\":$READING}" > /dev/null
assert_eq 'a reader with every reading tool: no key'     '"ABSENT"' "$(stored -12)"
save -12 Full editor "{\"connection_id\":\"c1\",\"model\":\"caller\",\"tools\":$ALL}" > /dev/null
R=$(post_as "$ADMIN" 'api.php?action=admin_save_ai_user' "uid=&name=Fresh&role=editor&ai_config=$(python3 -c 'import urllib.parse;print(urllib.parse.quote("{\"connection_id\":\"c1\",\"model\":\"m\",\"tools\":[\"wiki_read_page\"]}"))')")
NEW=$(printf '%s' "$R" | python3 -c 'import json,sys;print(json.load(sys.stdin)["uid"])')
assert_eq 'a new AI user stores its choice'              '["wiki_read_page"]' "$(stored "$NEW")"

section 'Only the ticked tools are offered'
say '#Narrow hello'
assert_eq 'chat: the narrow AI user is offered its three' 'wiki_list_pages,wiki_read_page,wiki_post_chat' "$(offered)"
say '#Full hello'
assert_contains '  control: the full one gets the writing tools' 'wiki_write_page' "$(offered)"
job -11 'hello' > /dev/null
assert_eq 'a job: the same three'                        'wiki_list_pages,wiki_read_page,wiki_post_chat' "$(offered)"
assert_eq 'MCP tools/list: the same three'               'wiki_list_pages,wiki_read_page,wiki_post_chat' "$(mcp_names wk_ai_narrow)"
assert_contains '  control: an API account gets every tool' 'wiki_write_page' "$(mcp_names wk_sys_script)"
say '#Looker hello'
assert_eq 'a reader is never offered a writing tool, even ticked' 'wiki_read_page' "$(offered)"

section 'A call to an unticked tool is refused'
say '#Narrow call:wiki_write_page'
assert_contains 'chat: refused, naming the tool'         'TOOL SAID: Error: the tool "wiki_write_page" is not enabled for AI user Narrow' "$(reply)"
assert_eq       '  and nothing was written'              'no' "$([ -f "$WIKI_PAGES/Main/X.md" ] && echo yes || echo no)"
say '#Full call:wiki_write_page'
assert_contains '  control: the full one writes'         'TOOL SAID: Page created: X.md' "$(reply)"
rm -f "$WIKI_PAGES/Main/X.md"
R=$(job -11 'call:wiki_write_page')
assert_contains 'a job: refused, naming the tool'        'is not enabled for AI user Narrow' "$R"
R=$(job -11 'call:wiki_list_pages')
assert_not_contains '  control: a ticked tool works'     'not enabled' "$R"
R=$(mcp wk_ai_narrow tools/call wiki_write_page)
assert_contains 'MCP: refused, naming the tool'          'the tool \"wiki_write_page\" is not enabled' "$R"
assert_eq       '  and nothing was written'              'no' "$([ -f "$WIKI_PAGES/Main/Y.md" ] && echo yes || echo no)"
R=$(mcp wk_sys_script tools/call wiki_write_page)
assert_eq       '  control: an API account writes'      'yes' "$([ -f "$WIKI_PAGES/Main/Y.md" ] && echo yes || echo no)"
R=$(mcp wk_ai_narrow tools/call wiki_search_pages)
assert_contains 'a reading tool that is not ticked is refused too' 'the tool \"wiki_search_pages\" is not enabled' "$R"
AUD=$(cat "$WIKI_ROOT"/logs/audit/*.log)
assert_contains 'the refusal is audited'                 '"change_type":"tool_not_enabled"' "$AUD"
assert_contains '  as a failure by the AI user, naming the tool' '"object":"wiki_search_pages"' "$(printf '%s' "$AUD" | grep tool_not_enabled | grep '"user":"Narrow"')"

section 'The role is still the ceiling'
R=$(job -13 'call:wiki_write_page')
assert_contains 'a reader that has a writing tool ticked is still refused' 'TOOL SAID: Error' "$R"
assert_eq       '  and nothing was written'              'no' "$([ -f "$WIKI_PAGES/Main/X.md" ] && echo yes || echo no)"

printf '\n'
exit $(( ASSERT_FAIL > 0 ))
