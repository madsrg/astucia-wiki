#!/usr/bin/env bash
# Astucia Wiki — Copyright (C) 2026 Mads Rotwitt
# Free software under the GNU GPL v3 or later. See LICENSE for the full notice,
# or <https://www.gnu.org/licenses/>. Distributed WITHOUT ANY WARRANTY.
#
# The API Agent Instructions and the api_schema say what is true.
#
# The text was hand-written beside the actions it describes and drifted from them:
# update_tags documented with `file=` and comma-separated tags (it takes the page id and a
# JSON list — the documented call was refused), get_path_from_id with `id` (it is
# `pageid`), search with fields it never returned, and no word about MCP, Spaces or files
# libraries. This suite runs every documented call, with an API account's real token as an
# outside agent would, and checks that each action the instructions or the schema name is
# one api.php has. Also: the text is tailored to the account it is asked for, only for an
# administrator, and an API account's form offers it as an AI user's does.

set -uo pipefail
cd "$(dirname "$0")"
. lib/assert.sh
. lib/fixture.sh

fixture_start otp || exit 1
trap fixture_stop EXIT

fixture_space Main; fixture_space Other
fixture_users '{"schema":3,"users":[
 {"uid":1,"name":"Admin","role":"admin","auth":"otp","email":"admin@example.com"},
 {"uid":2,"name":"Eddie","role":"editor","auth":"otp","email":"eddie@example.com"},
 {"uid":-20,"name":"Importer","role":"editor","is_system":true,"service_token":"wk_sys_importer","spaces":["Main"]},
 {"uid":-21,"name":"Helper","role":"reader","is_ai":true,"service_token":"wk_ai_helper","ai_config":{}}]}'
ADMIN=$WIKI_ROOT/admin.jar; EDIT=$WIKI_ROOT/edit.jar
fixture_login "$ADMIN" "uid=1&name=Admin&role=admin&auth=otp"
fixture_login "$EDIT"  "uid=2&name=Eddie&role=editor&auth=otp"
fixture_page 'Main/Doc.md' '# Doc

Body text about release notes.'
printf '{"topic":"T","nextMessageId":2,"messages":[{"id":1,"uid":1,"name":"Admin","text":"first","timestamp":"2026-12-01T10:00:00Z"}]}' > "$WIKI_PAGES/Main/Team.chat"
mkdir -p "$WIKI_PAGES/Main/templates"; printf '# Notes\n' > "$WIKI_PAGES/Main/templates/meeting-notes.md"
mkdir -p "$WIKI_PAGES/Main/Files"; : > "$WIKI_PAGES/Main/Files/.filesfolder"; printf 'csv' > "$WIKI_PAGES/Main/Files/data.csv"
get_as "$ADMIN" 'api.php?action=list_spaces' > /dev/null
get_as "$ADMIN" 'api.php?action=indexfiles&space=Main' > /dev/null

TOK='Authorization: Bearer wk_sys_importer'
api_get()  { curl -s -H "$TOK" "$WIKI_URL/api.php?$1"; }
api_post() { curl -s -H "$TOK" -X POST --data "$2" "$WIKI_URL/api.php?$1"; }
j() { python3 -c 'import json,sys; d=json.load(sys.stdin); print(eval(sys.argv[1]))' "$1"; }

section 'The text, and who it is for'
I=$(get_as "$ADMIN" 'api.php?action=api_agent_instructions&uid=-20' | j 'd["instructions"]')
assert_contains "it names the API account"            'Importer (API account)'     "$I"
assert_contains "  its role"                           'editor — may read and write' "$I"
assert_contains "  and its Spaces"                     'Spaces : Main'              "$I"
assert_contains "it points an agent at MCP"            'mcp.php?space=SpaceName'    "$I"
assert_contains "  and at list_spaces"                 'action=list_spaces'         "$I"
assert_contains "the token is a placeholder"           'Bearer YOUR_TOKEN_HERE'     "$I"
assert_not_contains "  never the stored token or hash" 'wk_sys_importer'            "$I"
I=$(get_as "$ADMIN" 'api.php?action=api_agent_instructions&uid=-21' | j 'd["instructions"]')
assert_contains "for an AI user it says so"            'Helper (AI user)'           "$I"
assert_contains "  reader, every Space"                'reader — may read, not write' "$I"
I=$(get_as "$EDIT" 'api.php?action=api_agent_instructions&uid=-20' | j 'd["instructions"]')
assert_not_contains "a non-admin gets no account details" 'Importer'                "$I"
assert_contains     "  but the instructions themselves (control)" 'action=list_spaces' "$I"
I=$(get_as "$ADMIN" 'api.php?action=api_agent_instructions&uid=2' | j 'd["instructions"]')
assert_not_contains "a person's uid is not an account here" 'Eddie'                 "$I"

section 'Every action named exists'
I=$(get_as "$ADMIN" 'api.php?action=api_agent_instructions' | j 'd["instructions"]')
S=$(get_as "$ADMIN" 'api.php?action=api_schema')
named=$( { printf '%s\n' "$I" | grep -o 'action=[a-z_]*' | cut -d= -f2; printf '%s' "$S" | j '"\n".join(a["action"] for a in d["actions"])'; } | sort -u)
missing=""
for a in $named; do grep -q "case '$a':" "$WIKI_APP/api.php" || missing="$missing $a"; done
assert_eq "no documented action is missing from api.php" '' "$missing"
assert_eq "the schema documents what the text does"   '' "$(comm -13 <(printf '%s' "$S" | j '"\n".join(sorted(a["action"] for a in d["actions"]))') <(printf '%s\n' "$I" | grep -o 'action=[a-z_]*' | cut -d= -f2 | grep -vx api_schema | sort -u) | tr '\n' ' ' | sed 's/ $//')"

section 'The documented calls work, with an API account token'
R=$(api_get 'action=list_spaces')
assert_eq "list_spaces: the token's Spaces"            "['Main']" "$(printf '%s' "$R" | j 'd["data"]')"
R=$(api_get 'action=list&space=Main')
DOC_ID=$(printf '%s' "$R" | j 'next(x["id"] for x in d["data"] if x["path"]=="Doc.md")')
assert_contains "list: pages with ids"                 '"path":"Doc.md"' "$R"
R=$(api_get 'action=get&space=Main&file=Doc.md')
REV=$(printf '%s' "$R" | j 'd["rev"]')
assert_contains "get: content and a rev"               'release notes' "$R"
R=$(curl -s -H "$TOK" -X POST --data-binary $'# Doc\n\nUpdated by the agent.' "$WIKI_URL/api.php?action=save&space=Main&file=Doc.md&base=$REV")
assert_contains "save with base: saved"                '"success":true' "$R"
code=$(curl -s -o /dev/null -w '%{http_code}' -H "$TOK" -X POST --data-binary 'stale' "$WIKI_URL/api.php?action=save&space=Main&file=Doc.md&base=$REV")
assert_eq       "save with a stale base: 409, as documented" '409' "$code"
assert_contains "  and nothing was written"            'Updated by the agent' "$(cat "$WIKI_PAGES/Main/Doc.md")"
R=$(api_post 'action=create_file&space=Main' 'path=Reports/Weekly.md')
assert_contains "create_file into a missing folder says which, as documented" 'The folder \"Reports\" does not exist' "$R"
api_post 'action=create_folder&space=Main' 'path=Reports' > /dev/null
R=$(api_post 'action=create_file&space=Main' 'path=Reports/Weekly.md&template=meeting-notes')
assert_contains "create_file from a template, once the folder exists" '"success":true' "$R"
assert_eq       "  with the template's content" '# Notes' "$(head -1 "$WIKI_PAGES/Main/Reports/Weekly.md")"
R=$(api_post 'action=create_folder&space=Main' 'path=Archive')
assert_contains "create_folder"                        '"success":true' "$R"
R=$(api_get 'action=search&space=Main&query=agent')
assert_eq "search: the fields documented"              'Doc.md True True' "$(printf '%s' "$R" | j '" ".join([d["data"][0]["path"], str("header" in d["data"][0]), str("preview" in d["data"][0])])')"
R=$(api_post 'action=update_tags&space=Main' "id=$DOC_ID&tags=[\"report\",\"weekly\"]")
assert_contains "update_tags: id and a JSON list"      '"success":true' "$R"
R=$(api_get 'action=get_pages_by_tag&space=Main&tag=report')
assert_contains "get_pages_by_tag finds it"            '"path":"Doc.md"' "$R"
R=$(api_get "action=get_path_from_id&space=Main&pageid=$DOC_ID")
assert_contains "get_path_from_id with pageid"         '"path":"Doc.md"' "$R"
R=$(api_get 'action=chat_messages&space=Main&file=Team.chat&limit=50')
assert_contains "chat_messages"                        '"text":"first"' "$R"
R=$(api_post 'action=post_chat_message&space=Main' 'file=Team.chat&text=hello from a script')
assert_contains "post_chat_message"                    '"success":true' "$R"
R=$(api_post 'action=create_chat&space=Main' 'path=Ops.chat&topic=Ops')
assert_contains "create_chat"                          '"success":true' "$R"
R=$(api_get 'action=list_md_templates&space=Main')
assert_contains "list_md_templates"                    'meeting-notes' "$R"
R=$(api_get 'action=list_folder_files&space=Main&folder_path=Files')
FPATH=$(printf '%s' "$R" | j 'd["data"][0]["path"]')
assert_eq       "list_folder_files: each file's path"  'Main/Files/data.csv' "$FPATH"
assert_eq       "getfile.php fetches it with the token" 'csv' "$(curl -s -H "$TOK" "$WIKI_URL/getfile.php?path=$FPATH")"
printf 'pdf' > "$WIKI_ROOT/r.pdf"
R=$(curl -s -H "$TOK" -F folder_path=Files -F sub=Reports -F "file=@$WIKI_ROOT/r.pdf" "$WIKI_URL/api.php?action=upload_to_folder&space=Main")
assert_contains "upload_to_folder"                     '"name":"r.pdf"' "$R"
R=$(curl -s -H "$TOK" -F page_path=Doc.md -F "file=@$WIKI_ROOT/r.pdf" "$WIKI_URL/api.php?action=upload_attachment&space=Main")
ATT=$(printf '%s' "$R" | j 'd["filename"]')
assert_eq       "upload_attachment returns its filename" 'r.pdf' "$ATT"
assert_eq       "  and the documented link fetches it"   'pdf' "$(curl -s -H "$TOK" "$WIKI_URL/getfile.php?path=Doc.md.uploads/$ATT&space=Main")"

section 'MCP, as documented'
R=$(curl -s -X POST -H "$TOK" -H 'Content-Type: application/json' -d '{"jsonrpc":"2.0","id":1,"method":"tools/list"}' "$WIKI_URL/mcp.php?space=Main")
assert_contains "the same token lists the tools"       '"wiki_read_page"' "$R"

section 'The API account form offers it'
grep -q "api-f-agent-instructions-btn" "$WIKI_APP/modules/admin/index.js"
assert_eq "an API account's form has the button" 0 $?
assert_eq "  and asks for that account's instructions" 1 "$(grep -c "showAgentInstructions(revealedTokens.get(u.uid) || '', u.uid));" "$WIKI_APP/modules/admin/index.js" | awk '{print ($1>=1)?1:0}')"

printf '\n'
exit $(( ASSERT_FAIL > 0 ))
