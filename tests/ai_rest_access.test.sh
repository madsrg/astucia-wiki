#!/usr/bin/env bash
# Astucia Wiki — Copyright (C) 2026 Mads Rotwitt
# Free software under the GNU GPL v3 or later. See LICENSE for the full notice,
# or <https://www.gnu.org/licenses/>. Distributed WITHOUT ANY WARRANTY.
#
# An AI user's token on REST, and what MCP tells an agent when it connects.
#
# An AI user's token reached api.php and getfile.php with only its role to stop it, while on
# mcp.php every call passes its tool choice, the pause and the other guards. So:
#   - REST is refused to an AI user's token unless an administrator allowed it
#     (`ai_config.rest_api`, off unless set — existing AI users included). MCP is unaffected.
#   - Allowed, an AI user whose tool choice has no writing tool is a reader on REST.
#   - API accounts are not AI users: REST is what they are for, unchanged.
#   - The MCP handshake carries the wiki's conventions and the Space's rules (`instructions`).
# Each refusal is paired with a control that goes through.

set -uo pipefail
cd "$(dirname "$0")"
. lib/assert.sh
. lib/fixture.sh

fixture_start otp || exit 1
trap fixture_stop EXIT

fixture_space Main; fixture_space Frozen
printf '[{"id":"c1","name":"Stub","provider":"openai","api_url":"http://127.0.0.1:9/none","api_key":"k","extra_headers":[]}]' > "$WIKI_SYS/llm_connections.json"
fixture_users '{"schema":3,"users":[
 {"uid":1,"name":"Admin","role":"admin","auth":"otp","email":"admin@example.com"},
 {"uid":-11,"name":"Closed","role":"editor","is_ai":true,"service_token":"wk_ai_closed","ai_config":{"connection_id":"c1","model":"m"}},
 {"uid":-12,"name":"Open","role":"editor","is_ai":true,"service_token":"wk_ai_open","ai_config":{"connection_id":"c1","model":"m","rest_api":true}},
 {"uid":-13,"name":"Looker","role":"editor","is_ai":true,"service_token":"wk_ai_looker","ai_config":{"connection_id":"c1","model":"m","rest_api":true,"tools":["wiki_list_pages","wiki_read_page"]}},
 {"uid":-20,"name":"Script","role":"editor","is_system":true,"service_token":"wk_sys_script"}]}'
printf '%s\n' '{"audit_log":true}' > "$WIKI_SYS/settings.json"
ADMIN=$WIKI_ROOT/admin.jar
fixture_login "$ADMIN" "uid=1&name=Admin&role=admin&auth=otp"
fixture_page 'Main/Doc.md' '# Doc'
mkdir -p "$WIKI_PAGES/Main/Files"; : > "$WIKI_PAGES/Main/Files/.filesfolder"; printf 'csv' > "$WIKI_PAGES/Main/Files/d.csv"
get_as "$ADMIN" 'api.php?action=list_spaces' > /dev/null
get_as "$ADMIN" 'api.php?action=indexfiles&space=Main' > /dev/null

rest()  { curl -s -w ' HTTP%{http_code}' -H "Authorization: Bearer $1" "$WIKI_URL/api.php?$2"; }
restp() { curl -s -w ' HTTP%{http_code}' -H "Authorization: Bearer $1" -X POST --data "$3" "$WIKI_URL/api.php?$2"; }
file()  { curl -s -w ' HTTP%{http_code}' -H "Authorization: Bearer $1" "$WIKI_URL/getfile.php?path=Main/Files/d.csv"; }
mcp()   { curl -s -X POST -H "Authorization: Bearer $1" -H 'Content-Type: application/json' -d "$2" "$WIKI_URL/mcp.php?space=${3:-Main}"; }

section 'An AI user token on REST: refused unless allowed'
R=$(rest wk_ai_closed 'action=list&space=Main')
assert_contains "api.php refuses it, 403"               'HTTP403' "$R"
assert_contains "  saying to use MCP"                   'Use the MCP endpoint' "$R"
assert_contains "  marked as such"                      '"rest_refused":true' "$R"
assert_contains "getfile.php refuses it too"            'HTTP403' "$(file wk_ai_closed)"
R=$(mcp wk_ai_closed '{"jsonrpc":"2.0","id":1,"method":"tools/call","params":{"name":"wiki_read_page","arguments":{"path":"Doc.md"}}}')
assert_contains "the same token on MCP works"           '# Doc' "$R"
R=$(rest wk_ai_open 'action=list&space=Main')
assert_contains "allowed: api.php answers"              '"path":"Doc.md"' "$R"
assert_contains "  getfile.php too"                     'csv HTTP200' "$(file wk_ai_open)"
R=$(restp wk_ai_open 'action=create_folder&space=Main' 'path=ByOpen')
assert_contains "  and an editor with writing tools writes" '"success":true' "$R"

section 'Allowed, but no writing tool ticked: read-only on REST'
R=$(restp wk_ai_looker 'action=create_folder&space=Main' 'path=ByLooker')
assert_contains     "a write is refused as a reader's"  'Readers cannot modify' "$R"
assert_file_missing "  and nothing was created"         "$WIKI_PAGES/Main/ByLooker"
assert_contains     "reading still works (control)"     '"path":"Doc.md"' "$(rest wk_ai_looker 'action=list&space=Main')"

section 'API accounts are unchanged'
assert_contains "an API account reads"                  '"path":"Doc.md"' "$(rest wk_sys_script 'action=list&space=Main')"
assert_contains "  writes"                              '"success":true' "$(restp wk_sys_script 'action=create_folder&space=Main' 'path=ByScript')"
assert_contains "  and fetches files"                   'csv HTTP200' "$(file wk_sys_script)"

section 'The pause still comes first'
printf '%s\n' '{"audit_log":true,"ai_pause":{"at":"2026-12-02T10:00:00+00:00","by":"Admin","by_uid":1}}' > "$WIKI_SYS/settings.json"
assert_contains "an allowed AI token is paused: 503"    'HTTP503' "$(rest wk_ai_open 'action=list&space=Main')"
assert_contains "  an API account carries on (control)" 'HTTP200' "$(rest wk_sys_script 'action=list&space=Main')"
printf '%s\n' '{"audit_log":true}' > "$WIKI_SYS/settings.json"

section 'The admin switch'
save() {  # save <uid> <ai_config json>
    post_as "$ADMIN" 'api.php?action=admin_save_ai_user' "uid=$1&name=Closed&role=editor&ai_config=$(python3 -c 'import urllib.parse,sys;print(urllib.parse.quote(sys.argv[1]))' "$2")"
}
stored() { python3 -c 'import json,sys; u=next(u for u in json.load(open(sys.argv[1]))["users"] if u["uid"]==int(sys.argv[2])); print(u["ai_config"].get("rest_api","ABSENT"))' "$WIKI_SYS/users.json" "$1"; }
assert_eq "off by default: no key"                      'ABSENT' "$(stored -11)"
save -11 '{"connection_id":"c1","model":"m","rest_api":true}' > /dev/null
assert_eq "ticked: stored"                              'True' "$(stored -11)"
assert_contains "  and the token now reaches REST"      '"path":"Doc.md"' "$(rest wk_ai_closed 'action=list&space=Main')"
save -11 '{"connection_id":"c1","model":"m"}' > /dev/null
assert_eq "not sent: kept"                              'True' "$(stored -11)"
save -11 '{"connection_id":"c1","model":"m","rest_api":false}' > /dev/null
assert_eq "unticked: gone"                              'ABSENT' "$(stored -11)"
assert_contains "  and REST is refused again"           'HTTP403' "$(rest wk_ai_closed 'action=list&space=Main')"
audit=$(cat "$WIKI_ROOT"/logs/audit/*.log 2>/dev/null)
assert_contains "allowing is in the audit log"          '"change_type":"ai_rest_allowed"' "$audit"
assert_contains "  and so is refusing"                  '"change_type":"ai_rest_refused"' "$audit"
grep -q 'id="ai-f-rest-api"' "$WIKI_APP/modules/admin/index.js"
assert_eq "the AI user form has the switch"             0 $?

section 'The instructions say what this token may do'
ins() { get_as "$ADMIN" "api.php?action=api_agent_instructions&uid=$1" | python3 -c 'import json,sys; print(json.load(sys.stdin)["instructions"])'; }
assert_contains "not allowed"                           'REST   : not allowed' "$(ins -11)"
assert_contains "allowed"                               'REST   : allowed'     "$(ins -12)"
assert_contains "allowed, read-only"                    'allowed, read-only'   "$(ins -13)"
assert_contains "an API account: allowed"               'REST   : allowed'     "$(ins -20)"

section 'What MCP tells an agent when it connects'
R=$(mcp wk_ai_closed '{"jsonrpc":"2.0","id":1,"method":"initialize","params":{"protocolVersion":"2024-11-05","capabilities":{},"clientInfo":{"name":"t","version":"1"}}}')
I=$(printf '%s' "$R" | python3 -c 'import json,sys; print(json.load(sys.stdin)["result"].get("instructions",""))')
assert_contains "the Space it is in"                    'the "Main" Space of an Astucia Wiki' "$I"
assert_contains "how to link"                           '?pageid=ID&space=Main' "$I"
assert_contains "the Markdown conventions"              'mermaid' "$I"
assert_contains "how to reach a person"                 '@Name' "$I"
assert_not_contains "nothing frozen about Main (control)" 'read-only' "$I"
post_as "$ADMIN" 'api.php?action=admin_set_space_readonly' 'space_name=Frozen&readonly=1' > /dev/null
R=$(mcp wk_sys_script '{"jsonrpc":"2.0","id":1,"method":"initialize","params":{}}' Frozen)
I=$(printf '%s' "$R" | python3 -c 'import json,sys; print(json.load(sys.stdin)["result"].get("instructions",""))')
assert_contains "a frozen Space's rule is in it"        'This space is read-only' "$I"
assert_contains "and tools/list still works after it"   '"wiki_read_page"' "$(mcp wk_sys_script '{"jsonrpc":"2.0","id":2,"method":"tools/list"}' Frozen)"

printf '\n'
exit $(( ASSERT_FAIL > 0 ))
