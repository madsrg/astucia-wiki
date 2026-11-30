#!/usr/bin/env bash
# Astucia Wiki — Copyright (C) 2026 Mads Rotwitt
# Free software under the GNU GPL v3 or later. See LICENSE for the full notice,
# or <https://www.gnu.org/licenses/>. Distributed WITHOUT ANY WARRANTY.
#
# Deleting a page deletes its chat (page_chat.php's sidecar convention). The file tree no
# longer lists a page chat as a row of its own, so one left behind would surface as a stray
# thread next to nothing. Only the `.md` page's own thread goes: a standalone thread, or a
# thread that shares its name with a list, is not a page chat and stays.
#
# Also the folder case, which was broken before this for a different reason: a folder
# holding a page with attachments could not be deleted at all — `Plan.md` sorts before
# `Plan.md.uploads`, the uploads went with the page, and the loop then failed to unlink the
# folder it had already removed.

set -uo pipefail
cd "$(dirname "$0")"
. lib/assert.sh
. lib/fixture.sh

fixture_start otp || exit 1
trap fixture_stop EXIT
fixture_space Main
fixture_users '{"users":[{"uid":1,"sub":"s1","name":"Admin","role":"admin","auth":"oidc"}]}'
JAR=$WIKI_ROOT/jar
fixture_login "$JAR" "uid=1&sub=s1&name=Admin&role=admin"
M=$WIKI_PAGES/Main
CHAT='{"messages":[{"id":1,"uid":1,"name":"Admin","text":"hello","timestamp":"2026-01-01T00:00:00+00:00"}],"nextMessageId":2,"topic":""}'

printf '# Plan\n'  > "$M/Plan.md";   printf '%s' "$CHAT" > "$M/Plan.chat"
printf 'busy'      > "$M/Plan.chat.ai-status.5"
printf '# Other\n' > "$M/Other.md"
printf '%s' "$CHAT" > "$M/Standalone.chat"
printf '{"columns":[{"id":"col_2","name":"N","type":"text_single","role":"title"}],"items":[],"nextItemId":1}' > "$M/Reg.list"
printf '%s' "$CHAT" > "$M/Reg.chat"
mkdir -p "$M/F/Plan.md.uploads"; printf 'x' > "$M/F/Plan.md.uploads/a.txt"
printf '# F\n' > "$M/F/Plan.md"; printf '%s' "$CHAT" > "$M/F/Plan.chat"; printf '# Q\n' > "$M/F/Q.md"
get_as "$JAR" 'api.php?action=indexfiles&space=Main' > /dev/null
indexed() { python3 -c 'import json,sys; print("yes" if any(v["path"]==sys.argv[2] for v in json.load(open(sys.argv[1])).values()) else "no")' "$M/index.json" "$1"; }
there()   { [ -e "$M/$1" ] && echo yes || echo no; }
del()     { post_as "$JAR" 'api.php?action=delete&space=Main' "path=$1"; }

section 'A page takes its chat with it'
assert_eq 'control: the chat is indexed to begin with'  'yes' "$(indexed Plan.chat)"
R=$(del Plan.md)
assert_contains 'the page is deleted'                   '"success":true' "$R"
assert_eq '  the page file'                             'no'  "$(there Plan.md)"
assert_eq '  its chat'                                  'no'  "$(there Plan.chat)"
assert_eq '  the chat is out of the index'              'no'  "$(indexed Plan.chat)"
assert_eq '  a run'"'"'s status file too'               'no'  "$(there Plan.chat.ai-status.5)"

section 'Only a page'"'"'s own thread'
del Other.md > /dev/null
assert_eq 'a standalone thread is untouched'            'yes' "$(there Standalone.chat)"
R=$(del Reg.list)
assert_contains 'a list is deleted'                     '"success":true' "$R"
assert_eq '  a thread named like the list stays'        'yes' "$(there Reg.chat)"
R=$(del Standalone.chat)
assert_contains 'a thread can still be deleted by itself' '"success":true' "$R"
assert_eq '  and is gone'                               'no'  "$(there Standalone.chat)"

section 'A folder with a page, its attachments and its chat'
R=$(del F)
assert_contains 'the folder is deleted'                 '"success":true' "$R"
assert_eq '  all of it'                                 'no'  "$(there F)"
assert_eq '  nothing of it left in the index'           'no'  "$(python3 -c 'import json,sys; print("yes" if any(v["path"].startswith("F/") for v in json.load(open(sys.argv[1])).values()) else "no")' "$M/index.json")"

printf '\n'
exit $(( ASSERT_FAIL > 0 ))
