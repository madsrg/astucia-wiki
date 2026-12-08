#!/usr/bin/env bash
# Astucia Wiki — Copyright (C) 2026 Mads Rotwitt
# Free software under the GNU GPL v3 or later. See LICENSE for the full notice,
# or <https://www.gnu.org/licenses/>. Distributed WITHOUT ANY WARRANTY.
#
# The Commenter role: a reader who may take part in conversations.
#
# A commenter may post in a chat and in a page's Page Chat (opening that thread if nobody
# has yet), and delete their own messages — and nothing else that writes: no page, list,
# folder, tag or chat of their own anywhere else, no thread settings, no /aiJob. A mention
# of an AI user in what they post is ignored: the message posts as written, no placeholder
# is added, and the response names the AI (`ai_ignored`) so the browser can say why. An AI
# acting on a commenter's request would write what the commenter cannot.
#
# Every refusal is paired with the same request from an editor succeeding, so a request
# malformed in some unrelated way cannot pass a denial without reaching the guard.

set -uo pipefail
cd "$(dirname "$0")"
. lib/assert.sh
. lib/fixture.sh

fixture_start otp || exit 1
trap fixture_stop EXIT
fixture_space Main
CJAR=$WIKI_ROOT/commenter
EJAR=$WIKI_ROOT/editor
RJAR=$WIKI_ROOT/reader

fixture_users '{"users":[
  {"uid":1,"sub":"s1","name":"Alice","role":"admin","auth":"oidc"},
  {"uid":2,"sub":"s2","name":"Carol","role":"commenter","auth":"oidc"},
  {"uid":3,"sub":"s3","name":"Eddie","role":"editor","auth":"oidc"},
  {"uid":4,"sub":"s4","name":"Rita","role":"reader","auth":"oidc"},
  {"uid":-9,"name":"Atlas","role":"editor","is_ai":true,
   "ai_config":{"provider":"openai","model":"m","api_key":"k","always_background":true}}
]}'
fixture_login "$CJAR" "uid=2&sub=s2&name=Carol&role=commenter"
fixture_login "$EJAR" "uid=3&sub=s3&name=Eddie&role=editor"
fixture_login "$RJAR" "uid=4&sub=s4&name=Rita&role=reader"

fixture_page Main/Plan.md '# Plan'
fixture_page Main/Notes.md '# Notes'
for t in talk talk-e ai ai-e del; do
    printf '{"messages":[],"nextMessageId":1,"topic":"T"}' > "$WIKI_PAGES/Main/$t.chat"
done
curl -s "$WIKI_URL/api.php?action=list_spaces" > /dev/null
get_as "$EJAR" 'api.php?action=indexfiles&space=Main' > /dev/null

q() { python3 -c 'import urllib.parse,sys;print(urllib.parse.quote(sys.argv[1]))' "$1"; }
post_msg() { post_as "$1" 'api.php?action=post_chat_message&space=Main' "file=$2&text=$(q "$3")"; }
field() { python3 -c "import json,sys; d=json.load(sys.stdin); print($1)"; }

section 'a commenter may talk'
r=$(post_msg "$CJAR" talk.chat 'Looks good to me')
assert_contains "posts in a chat"                 '"success":true' "$r"
assert_contains "  as themselves"                 '"name":"Carol"' "$r"
r=$(post_as "$CJAR" 'api.php?action=create_chat&space=Main' "path=Plan.chat&topic=&git_commit=0")
assert_contains "opens a page's thread (Page Chat)" '"success":true' "$r"
assert_file_exists "  the sidecar is there"       "$WIKI_PAGES/Main/Plan.chat"
r=$(post_msg "$CJAR" Plan.chat 'A question about the plan')
assert_contains "  and posts in it"               '"success":true' "$r"

section 'deleting: their own messages only'
post_msg "$EJAR" del.chat 'Eddie wrote this' > /dev/null
post_msg "$CJAR" del.chat 'Carol wrote this' > /dev/null
r=$(post_as "$CJAR" 'api.php?action=delete_chat_message&space=Main' 'file=del.chat&id=2')
assert_contains "deletes their own message"       '"success":true' "$r"
r=$(post_as "$CJAR" 'api.php?action=delete_chat_message&space=Main' 'file=del.chat&id=1')
assert_not_contains "not someone else's"          '"success":true' "$r"
assert_contains "  which is still there"          'Eddie wrote this' "$(cat "$WIKI_PAGES/Main/del.chat")"

section 'an AI mention is ignored'
r=$(post_msg "$CJAR" ai.chat '#Atlas summarise this')
assert_contains "the message posts"               '"success":true' "$r"
assert_contains "  as written"                    '#Atlas summarise this' "$r"
assert_eq "the response names the ignored AI"     'Atlas' "$(printf '%s' "$r" | field "d.get('ai_ignored')")"
assert_eq "  no placeholder in the thread"        '0' "$(printf '%s' "$r" | field "sum(1 for m in d['data']['messages'] if m.get('pending'))")"
assert_eq "  nothing queued"                      'None' "$(printf '%s' "$r" | field "d.get('queued_job')")"
assert_eq "  one message, theirs"                 '1' "$(printf '%s' "$r" | field "len(d['data']['messages'])")"
# Control: the same message from an editor does start Atlas (queued, so no model is called).
r=$(post_msg "$EJAR" ai-e.chat '#Atlas summarise this')
assert_eq "control: an editor's mention starts the AI" '1' "$(printf '%s' "$r" | field "sum(1 for m in d['data']['messages'] if m.get('pending'))")"
assert_eq "  and nothing is ignored"              'None' "$(printf '%s' "$r" | field "d.get('ai_ignored')")"

section 'a commenter cannot change content'
deny() {  # deny <label> <action> <data>
    local rc
    rc=$(post_as "$CJAR" "api.php?action=$2&space=Main" "$3")
    assert_contains "$1: refused"                 'Commenters can post in chats but cannot modify content' "$rc"
}
# save takes its path in the query string and the page as the raw body.
save_as() { curl -s -b "$1" -c "$1" --max-time 15 -X POST --data-binary "$3" "$WIKI_URL/api.php?action=save&space=Main&file=$2"; }
r=$(save_as "$CJAR" Notes.md 'changed by Carol')
assert_contains "save a page: refused"            'Commenters can post in chats but cannot modify content' "$r"
assert_contains "  the page is unchanged"         '# Notes' "$(cat "$WIKI_PAGES/Main/Notes.md")"
deny 'create a page'      create_file 'path=New.md&content=x'
assert_file_missing "  no page was made"          "$WIKI_PAGES/Main/New.md"
deny 'create a folder'    create_folder 'path=Folder'
deny 'create a list'      create_list 'path=L.list'
deny 'a chat of their own' create_chat 'path=Mine.chat&topic=&git_commit=0'
assert_file_missing "  no chat was made"          "$WIKI_PAGES/Main/Mine.chat"
deny "a thread for a page that does not exist" create_chat 'path=Ghost.chat&topic=&git_commit=0'
deny 'set tags'           update_tags 'path=Notes.md&tags=x'
deny 'delete a page'      delete 'path=Notes.md'
assert_file_exists "  the page is still there"    "$WIKI_PAGES/Main/Notes.md"
deny 'change the topic'   update_chat_topic 'file=talk.chat&topic=New'
deny 'queue an /aiJob'    queue_agent_job 'file=talk.chat&text=x'
deny 'pin a message'      toggle_sticky 'file=talk.chat&id=1'

section 'controls: an editor may'
r=$(save_as "$EJAR" Notes.md '# Notes edited by Eddie')
assert_contains "save a page"                     '"success":true' "$r"
assert_contains "  and it is saved"               'edited by Eddie' "$(cat "$WIKI_PAGES/Main/Notes.md")"
r=$(post_as "$EJAR" 'api.php?action=create_chat&space=Main' "path=Theirs.chat&topic=&git_commit=0")
assert_contains "create a chat of their own"      '"success":true' "$r"

section 'a reader still may not post'
r=$(post_msg "$RJAR" talk.chat 'Reader here')
assert_contains "refused"                         'Readers cannot modify content' "$r"
r=$(post_as "$RJAR" 'api.php?action=create_chat&space=Main' "path=Notes.chat&topic=&git_commit=0")
assert_contains "  nor open a page's thread"      'Readers cannot modify content' "$r"

section 'the page knows the role'
html=$(get_as "$CJAR" 'index.php?space=Main')
assert_contains "body carries role-reader and role-commenter" 'class="role-reader role-commenter"' "$html"
assert_contains "WIKI_ROLE is commenter"          "window.WIKI_ROLE       = 'commenter'" "$html"

section 'admins can give the role'
JAR=$WIKI_ROOT/admin
fixture_login "$JAR" "uid=1&sub=s1&name=Alice&role=admin"
users=$(get_as "$JAR" 'api.php?action=admin_get_users')
people=$(printf '%s' "$users" | python3 -c "
import json,sys
d=json.load(sys.stdin)['data']
for u in d:
    if u['uid']==4: u['role']='commenter'
print(json.dumps(d))")
r=$(post_as "$JAR" 'api.php?action=admin_save_users' "users=$(q "$people")")
assert_contains "saving a commenter succeeds"     '"success":true' "$r"
assert_eq "  and keeps the role (not turned into editor)" 'commenter' \
    "$(python3 -c "import json;print([u['role'] for u in json.load(open('$WIKI_SYS/users.json'))['users'] if u['uid']==4][0])")"

printf '\n'
exit $(( ASSERT_FAIL > 0 ))
