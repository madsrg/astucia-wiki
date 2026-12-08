#!/usr/bin/env bash
# Astucia Wiki — Copyright (C) 2026 Mads Rotwitt
# Free software under the GNU GPL v3 or later. See LICENSE for the full notice,
# or <https://www.gnu.org/licenses/>. Distributed WITHOUT ANY WARRANTY.
#
# An AI user's own instructions, sent to MCP clients using its token — when, and only when,
# an administrator chose to (`ai_config.mcp_share_prompt`).
#
# An outside agent on mcp.php borrowed the AI user's permissions but not its role: it got the
# wiki's conventions and the Space's rules, never the prompt an administrator wrote for that
# AI user. Behind one switch the prompt now goes two ways — appended to the handshake
# instructions, and as the MCP prompt `ai_user_instructions` — and nowhere when it is off.

set -uo pipefail
cd "$(dirname "$0")"
. lib/assert.sh
. lib/fixture.sh

fixture_start otp || exit 1
trap fixture_stop EXIT

fixture_space Main; fixture_space Prompts
printf '[{"id":"c1","name":"Stub","provider":"openai","api_url":"http://127.0.0.1:9/none","api_key":"k","extra_headers":[]}]' > "$WIKI_SYS/llm_connections.json"
fixture_users '{"schema":3,"users":[
 {"uid":1,"name":"Admin","role":"admin","auth":"otp","email":"admin@example.com"},
 {"uid":-11,"name":"Writer","role":"editor","is_ai":true,"service_token":"wk_ai_writer","ai_config":{"connection_id":"c1","model":"m","system_prompt":"You are the technical writer. Draft only in Articles/.","mcp_share_prompt":true}},
 {"uid":-12,"name":"Private","role":"editor","is_ai":true,"service_token":"wk_ai_private","ai_config":{"connection_id":"c1","model":"m","system_prompt":"SECRET REMIT: never shared."}},
 {"uid":-13,"name":"Paged","role":"editor","is_ai":true,"service_token":"wk_ai_paged","spaces":["Main"],"ai_config":{"connection_id":"c1","model":"m","system_prompt":"inline fallback","system_prompt_space":"Prompts","system_prompt_page":"Reviewer.md","mcp_share_prompt":true}},
 {"uid":-14,"name":"Blank","role":"editor","is_ai":true,"service_token":"wk_ai_blank","ai_config":{"connection_id":"c1","model":"m","mcp_share_prompt":true}},
 {"uid":-20,"name":"Script","role":"editor","is_system":true,"service_token":"wk_sys_script"}]}'
printf '%s\n' '{"audit_log":true}' > "$WIKI_SYS/settings.json"
ADMIN=$WIKI_ROOT/admin.jar
fixture_login "$ADMIN" "uid=1&name=Admin&role=admin&auth=otp"
fixture_page 'Prompts/Reviewer.md' 'You review pages for tone. FROM THE PROMPT PAGE.'
get_as "$ADMIN" 'api.php?action=list_spaces' > /dev/null

rpc() { curl -s -X POST -H "Authorization: Bearer $1" -H 'Content-Type: application/json' -d "$2" "$WIKI_URL/mcp.php?space=Main"; }
hello()  { rpc "$1" '{"jsonrpc":"2.0","id":1,"method":"initialize","params":{"protocolVersion":"2024-11-05","capabilities":{},"clientInfo":{"name":"t","version":"1"}}}' | python3 -c 'import json,sys; print(json.load(sys.stdin)["result"].get("instructions",""))'; }
plist()  { rpc "$1" '{"jsonrpc":"2.0","id":2,"method":"prompts/list"}' | python3 -c 'import json,sys; print(",".join(p["name"] for p in json.load(sys.stdin)["result"]["prompts"]))'; }
pget()   { rpc "$1" '{"jsonrpc":"2.0","id":3,"method":"prompts/get","params":{"name":"ai_user_instructions"}}'; }

section 'Shared: in the handshake, and as an MCP prompt'
I=$(hello wk_ai_writer)
assert_contains "the wiki's own part is still there"   'the "Main" Space of an Astucia Wiki' "$I"
assert_contains "then who it is working as"            'working as the wiki'"'"'s AI user "Writer"' "$I"
assert_contains "  and its instructions"               'You are the technical writer. Draft only in Articles/.' "$I"
assert_contains "listed as an MCP prompt"              'ai_user_instructions' "$(plist wk_ai_writer)"
R=$(pget wk_ai_writer)
T=$(printf '%s' "$R" | python3 -c 'import json,sys; print(json.load(sys.stdin)["result"]["messages"][0]["content"]["text"])')
assert_contains "  which returns the instructions"     'Draft only in Articles/' "$T"
assert_contains "  naming the AI user"                 'AI user \"Writer\"' "$R"

section 'Not shared: nowhere'
I=$(hello wk_ai_private)
assert_not_contains "not in the handshake"             'SECRET REMIT' "$I"
assert_contains     "  which still has the wiki's part (control)" 'Astucia Wiki' "$I"
assert_not_contains "not listed as a prompt"           'ai_user_instructions' "$(plist wk_ai_private)"
R=$(pget wk_ai_private)
assert_not_contains "and asking for it by name gets nothing" 'SECRET REMIT' "$R"
assert_contains     "  but an error"                   'Unknown prompt' "$R"

section 'Where the instructions come from'
I=$(hello wk_ai_paged)
assert_contains     "the prompt page wins, as in the wiki's own runs" 'FROM THE PROMPT PAGE' "$I"
assert_not_contains "  not the inline fallback"        'inline fallback' "$I"
I=$(hello wk_ai_blank)
assert_not_contains "shared but empty: no default persona sent" 'helpful assistant' "$I"
assert_not_contains "  and no introduction to nothing" 'working as' "$I"
assert_not_contains "  nor a prompt"                   'ai_user_instructions' "$(plist wk_ai_blank)"
I=$(hello wk_sys_script)
assert_not_contains "an API account has none to send"  'working as' "$I"

section 'The admin switch'
save() {
    post_as "$ADMIN" 'api.php?action=admin_save_ai_user' "uid=-12&name=Private&role=editor&ai_config=$(python3 -c 'import urllib.parse,sys;print(urllib.parse.quote(sys.argv[1]))' "$1")"
}
stored() { python3 -c 'import json,sys; u=next(u for u in json.load(open(sys.argv[1]))["users"] if u["uid"]==-12); print(u["ai_config"].get("mcp_share_prompt","ABSENT"))' "$WIKI_SYS/users.json"; }
assert_eq "off unless set"                             'ABSENT' "$(stored)"
save '{"connection_id":"c1","model":"m","system_prompt":"SECRET REMIT: never shared.","mcp_share_prompt":true}' > /dev/null
assert_eq "ticked: stored"                             'True' "$(stored)"
assert_contains "  and now sent"                       'SECRET REMIT' "$(hello wk_ai_private)"
save '{"connection_id":"c1","model":"m","system_prompt":"SECRET REMIT: never shared."}' > /dev/null
assert_eq "not sent: kept"                             'True' "$(stored)"
save '{"connection_id":"c1","model":"m","system_prompt":"SECRET REMIT: never shared.","mcp_share_prompt":false}' > /dev/null
assert_eq "unticked: gone"                             'ABSENT' "$(stored)"
assert_not_contains "  and no longer sent"             'SECRET REMIT' "$(hello wk_ai_private)"
audit=$(cat "$WIKI_ROOT"/logs/audit/*.log 2>/dev/null)
assert_contains "sharing is in the audit log"          '"change_type":"ai_prompt_shared_mcp"' "$audit"
assert_contains "  and so is stopping"                 '"change_type":"ai_prompt_unshared_mcp"' "$audit"
grep -q 'id="ai-f-mcp-share-prompt"' "$WIKI_APP/modules/admin/index.js"
assert_eq "the AI user form has the switch"            0 $?

section 'The API Agent Instructions say so'
ins() { get_as "$ADMIN" "api.php?action=api_agent_instructions&uid=$1" | python3 -c 'import json,sys; print(json.load(sys.stdin)["instructions"])'; }
assert_contains "shared"                               'Its own instructions : sent to MCP clients' "$(ins -11)"
assert_contains "not shared"                           'Its own instructions : not sent' "$(ins -12)"
assert_not_contains "an API account has no such line"  'Its own instructions' "$(ins -20)"

printf '\n'
exit $(( ASSERT_FAIL > 0 ))
