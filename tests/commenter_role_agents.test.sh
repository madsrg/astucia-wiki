#!/usr/bin/env bash
# Astucia Wiki — Copyright (C) 2026 Mads Rotwitt
# Free software under the GNU GPL v3 or later. See LICENSE for the full notice,
# or <https://www.gnu.org/licenses/>. Distributed WITHOUT ANY WARRANTY.
#
# The Commenter role for AI users and API accounts.
#
# A commenter may read and post in chats, and nothing else — not change content, and not
# start an AI user. For an agent that is: of the writing tools only wiki_post_chat, offered
# and allowed (wiki_ask_ai_user, wiki_mention_users, memory and every content tool refused,
# in one check in execute_ai_tool); on REST, when allowed, the same rules as a commenting
# person; an AI commenter without wiki_post_chat ticked is a reader on REST; and its chat
# reply never hands the conversation on to another AI user.
#
# Every refusal is paired with an editor's success, so a malformed request cannot pass a
# denial without reaching the guard.

set -uo pipefail
cd "$(dirname "$0")"
. lib/assert.sh
. lib/fixture.sh

fixture_start otp || exit 1
trap fixture_stop EXIT
fixture_space Main

printf '[{"id":"c1","name":"Stub","provider":"openai","api_url":"http://127.0.0.1:9/none","api_key":"k","extra_headers":[]}]' > "$WIKI_SYS/llm_connections.json"
fixture_users '{"schema":3,"users":[
 {"uid":1,"name":"Admin","role":"admin","auth":"otp","email":"admin@example.com"},
 {"uid":-11,"name":"Chatter","role":"commenter","is_ai":true,"service_token":"wk_ai_chatter","ai_config":{"connection_id":"c1","model":"m","rest_api":true}},
 {"uid":-12,"name":"Mute","role":"commenter","is_ai":true,"service_token":"wk_ai_mute","ai_config":{"connection_id":"c1","model":"m","rest_api":true,"tools":["wiki_list_pages","wiki_read_page"]}},
 {"uid":-13,"name":"Writer","role":"editor","is_ai":true,"service_token":"wk_ai_writer","ai_config":{"connection_id":"c1","model":"m","rest_api":true}},
 {"uid":-14,"name":"Atlas","role":"editor","is_ai":true,"ai_config":{"connection_id":"c1","model":"m","always_background":true}},
 {"uid":-20,"name":"Bot","role":"commenter","is_system":true,"service_token":"wk_sys_bot"},
 {"uid":-21,"name":"Script","role":"editor","is_system":true,"service_token":"wk_sys_script"}]}'
ADMIN=$WIKI_ROOT/admin.jar
fixture_login "$ADMIN" "uid=1&name=Admin&role=admin&auth=otp"
fixture_page 'Main/Doc.md' '# Doc'
for t in T Bot Rest RestBot; do printf '{"messages":[],"nextMessageId":1,"topic":"T"}' > "$WIKI_PAGES/Main/$t.chat"; done
get_as "$ADMIN" 'api.php?action=list_spaces' > /dev/null
get_as "$ADMIN" 'api.php?action=indexfiles&space=Main' > /dev/null

mcp() {   # mcp <token> <tool> <arguments json>
    curl -s -X POST -H "Authorization: Bearer $1" -H 'Content-Type: application/json' \
        -d "{\"jsonrpc\":\"2.0\",\"id\":1,\"method\":\"tools/call\",\"params\":{\"name\":\"$2\",\"arguments\":$3}}" "$WIKI_URL/mcp.php?space=Main"
}
names() {
    curl -s -X POST -H "Authorization: Bearer $1" -H 'Content-Type: application/json' \
        -d '{"jsonrpc":"2.0","id":1,"method":"tools/list","params":{}}' "$WIKI_URL/mcp.php?space=Main" \
    | python3 -c 'import json,sys; print(","+",".join(t["name"] for t in json.load(sys.stdin)["result"]["tools"])+",")'
}
rest_save() { curl -s -H "Authorization: Bearer $1" -X POST --data-binary "$3" "$WIKI_URL/api.php?action=save&space=Main&file=$2"; }
rest_post() { curl -s -H "Authorization: Bearer $1" -X POST --data "file=$2&text=$3" "$WIKI_URL/api.php?action=post_chat_message&space=Main"; }
WRITE='{"path":"New.md","content":"# New"}'

section 'MCP: what a commenter AI user is offered'
L=$(names wk_ai_chatter)
assert_contains "it may read"                     ',wiki_read_page,'  "$L"
assert_contains "  and post in a chat"            ',wiki_post_chat,'  "$L"
for t in wiki_write_page wiki_ask_ai_user wiki_mention_users wiki_set_tags wiki_create_list wiki_rename_page wiki_upload_file; do
    assert_not_contains "  not $t"                ",$t,"              "$L"
done
assert_contains "control: an editor AI is offered wiki_write_page" ',wiki_write_page,' "$(names wk_ai_writer)"

section 'MCP: what it may do'
R=$(mcp wk_ai_chatter wiki_post_chat '{"target":"T.chat","message":"Chatter says hi"}')
assert_contains "posts in a chat"                 'Posted in T.chat.' "$R"
assert_contains "  the message is there"          'Chatter says hi'   "$(cat "$WIKI_PAGES/Main/T.chat")"
R=$(mcp wk_ai_chatter wiki_write_page "$WRITE")
assert_contains "writing a page: refused"         'has the commenter role' "$R"
assert_file_missing "  no page was made"          "$WIKI_PAGES/Main/New.md"
R=$(mcp wk_ai_chatter wiki_ask_ai_user '{"name":"Atlas","question":"hello?"}')
assert_contains "asking an AI user: refused"      'has the commenter role' "$R"
R=$(mcp wk_ai_writer wiki_write_page "$WRITE")
assert_file_exists "control: an editor AI writes the page" "$WIKI_PAGES/Main/New.md"

section 'MCP: a commenter API account'
R=$(mcp wk_sys_bot wiki_post_chat '{"target":"Bot.chat","message":"Bot says hi"}')
assert_contains "posts in a chat"                 'Bot says hi'       "$(cat "$WIKI_PAGES/Main/Bot.chat")"
R=$(mcp wk_sys_bot wiki_write_page '{"path":"BotPage.md","content":"# B"}')
assert_contains "writing a page: refused"         'has the commenter role' "$R"
assert_file_missing "  no page was made"          "$WIKI_PAGES/Main/BotPage.md"
mcp wk_sys_script wiki_write_page '{"path":"ScriptPage.md","content":"# S"}' > /dev/null
assert_file_exists "control: an editor API account writes" "$WIKI_PAGES/Main/ScriptPage.md"

section 'REST: the same rules as a commenting person'
R=$(rest_post wk_ai_chatter Rest.chat 'Over REST')
assert_contains "an AI commenter posts"           '"success":true'    "$R"
R=$(rest_save wk_ai_chatter Doc.md 'changed by Chatter')
assert_contains "  but may not save a page"       'Commenters can post in chats but cannot modify content' "$R"
assert_contains "  which is unchanged"            '# Doc'             "$(cat "$WIKI_PAGES/Main/Doc.md")"
R=$(rest_post wk_sys_bot RestBot.chat 'Bot over REST')
assert_contains "a commenter API account posts"   '"success":true'    "$R"
R=$(rest_save wk_sys_bot Doc.md 'changed by Bot')
assert_contains "  but may not save a page"       'Commenters can post in chats but cannot modify content' "$R"
R=$(rest_post wk_ai_mute Rest.chat 'Mute speaks')
assert_contains "without wiki_post_chat ticked it is a reader on REST" 'Readers cannot modify content' "$R"
R=$(rest_save wk_ai_writer Doc.md '# Doc by Writer')
assert_contains "control: an editor AI saves over REST" '"success":true' "$R"

section 'a commenter AI hands nothing on'
handoff() {  # handoff <from uid> — Chatter's or Writer's reply naming #Atlas; prints the target or none
    printf '{"messages":[{"id":1,"uid":1,"name":"Admin","timestamp":"2026-12-01T10:00:00+00:00","text":"go"},{"id":2,"uid":%s,"name":"X","timestamp":"2026-12-01T10:01:00+00:00","text":"Over to #Atlas for the rest."}],"nextMessageId":3,"topic":"H"}' "$1" > "$WIKI_PAGES/Main/H.chat"
    (cd "$WIKI_APP" && php -r '
require_once "config.php"; require_once "indexer.php"; require_once "ai_core.php"; require_once "ai_handoff.php";
$u = json_decode(file_get_contents(WIKI_SYSTEM_DATA . "users.json"), true)["users"];
$from = array_values(array_filter($u, fn($x) => (int)$x["uid"] === (int)$argv[1]))[0];
$r = wiki_ai_handoff_prepare(PAGES_DIR . "Main/H.chat", 2, $from);
echo $r ? "target=" . $r["target"]["name"] : "none";' -- "$1" 2>&1)
}
assert_eq "a commenter's reply naming #Atlas starts nothing" 'none'         "$(handoff -11)"
assert_eq "control: an editor's reply hands on to Atlas"     'target=Atlas' "$(handoff -13)"

section 'admins can give the role'
q() { python3 -c 'import urllib.parse,sys;print(urllib.parse.quote(sys.argv[1]))' "$1"; }
R=$(post_as "$ADMIN" 'api.php?action=admin_save_ai_user' "uid=-12&name=Mute&role=commenter&ai_config=$(q '{"connection_id":"c1","model":"m"}')")
assert_contains "saving an AI commenter succeeds" '"success":true'    "$R"
assert_eq "  and keeps the role" 'commenter' \
    "$(python3 -c "import json;print([u['role'] for u in json.load(open('$WIKI_SYS/users.json'))['users'] if u['uid']==-12][0])")"

printf '\n'
exit $(( ASSERT_FAIL > 0 ))
