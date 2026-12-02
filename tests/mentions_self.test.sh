#!/usr/bin/env bash
# Astucia Wiki — Copyright (C) 2026 Mads Rotwitt
# Free software under the GNU GPL v3 or later. See LICENSE for the full notice,
# or <https://www.gnu.org/licenses/>. Distributed WITHOUT ANY WARRANTY.
#
# Naming yourself is not a mention of you (wiki_scan_mentions in mentions.php): a page you saved
# last, and your own chat messages, are left out of My Mentions and the badge. The same text
# saved or posted by somebody else is a mention, as before — every denial has that control.

set -uo pipefail
cd "$(dirname "$0")"
. lib/assert.sh
. lib/fixture.sh

fixture_start otp || exit 1
trap fixture_stop EXIT
fixture_space Main
fixture_users '{"users":[
  {"uid":1,"sub":"s1","name":"Admin","role":"admin","auth":"oidc"},
  {"uid":2,"sub":"s2","name":"Ed","role":"editor","auth":"oidc"}]}'
AD=$WIKI_ROOT/jar-a; ED=$WIKI_ROOT/jar-e
fixture_login "$AD" "uid=1&sub=s1&name=Admin&role=admin"
fixture_login "$ED" "uid=2&sub=s2&name=Ed&role=editor"
fixture_page 'Main/Mine.md'   '# Mine'
fixture_page 'Main/Theirs.md' '# Theirs'
printf '{"messages":[],"nextMessageId":1,"topic":"Talk"}' > "$WIKI_PAGES/Main/Talk.chat"
get_as "$AD" 'api.php?action=list_spaces' > /dev/null
get_as "$AD" 'api.php?action=indexfiles&space=Main' > /dev/null

save() { curl -s -b "$1" -X POST --data-binary "$3" "$WIKI_URL/api.php?action=save&space=Main&file=$2" > /dev/null; }
say()  { post_as "$1" 'api.php?action=post_chat_message&space=Main' "file=Talk.chat&text=$(python3 -c 'import urllib.parse,sys;print(urllib.parse.quote(sys.argv[1]))' "$2")" > /dev/null; }
eds_mentions() { get_as "$ED" 'api.php?action=get_mentions&name=Ed&uid=2' | python3 -c 'import json,sys; print(",".join(sorted(r["path"] for r in json.load(sys.stdin)["data"])))'; }

section 'A page'
save "$ED" Mine.md   $'# Mine\n\n@Ed note to self'
save "$AD" Theirs.md $'# Theirs\n\n@Ed have a look'
assert_eq "Ed naming himself in a page he saved is not a mention; Admin naming him is" 'Theirs.md' "$(eds_mentions)"
save "$AD" Mine.md   $'# Mine\n\n@Ed note to self\n\nAdmin added a line.'
assert_eq "once somebody else saves that page, it is a mention (they saved it naming him)" 'Mine.md,Theirs.md' "$(eds_mentions)"

section 'A chat'
say "$ED" '@Ed remember the release'
assert_eq "Ed's own message naming himself is not a mention"   'Mine.md,Theirs.md' "$(eds_mentions)"
say "$AD" '@Ed can you check?'
assert_eq "Admin's message naming him is (control)"           'Mine.md,Talk.chat,Theirs.md' "$(eds_mentions)"

printf '\n'
exit $(( ASSERT_FAIL > 0 ))
