#!/usr/bin/env bash
# Astucia Wiki — Copyright (C) 2026 Mads Rotwitt
# Free software under the GNU GPL v3 or later. See LICENSE for the full notice,
# or <https://www.gnu.org/licenses/>. Distributed WITHOUT ANY WARRANTY.
#
# Moving files and folders inside a files library (`move_library_item`), the request
# behind drag and drop in the library listing. One item per request.
#
# The rules, each with a positive control: both ends inside the same library (through
# ff_library_dir(), so dot-names and the Space guard apply), never overwrite, a folder never
# into itself or below itself, no way out through a symlink, readers and frozen Spaces
# refused, and every move in the audit log with where it went.

set -uo pipefail
cd "$(dirname "$0")"
. lib/assert.sh
. lib/fixture.sh

fixture_start otp || exit 1
trap fixture_stop EXIT

fixture_space Main; fixture_space Secret
fixture_users '{"users":[
  {"uid":1,"name":"Admin","role":"admin","auth":"otp","email":"admin@example.com"},
  {"uid":2,"name":"Ria","role":"editor","auth":"otp","email":"ria@example.com","spaces":["Main"]},
  {"uid":4,"name":"Rex","role":"reader","auth":"otp","email":"rex@example.com"}
]}'
printf '%s\n' '{"audit_log":true}' > "$WIKI_SYS/settings.json"
ADMIN=$WIKI_ROOT/jar-admin; RIA=$WIKI_ROOT/jar-ria; REX=$WIKI_ROOT/jar-rex
fixture_login "$ADMIN" "uid=1&name=Admin&role=admin"
fixture_login "$RIA"   "uid=2&name=Ria&role=editor&spaces=Main"
fixture_login "$REX"   "uid=4&name=Rex&role=reader"

fixture_page 'Main/Main.md' '# Main'
LIB="$WIKI_PAGES/Main/Docs"
mkdir -p "$LIB/Inbox" "$LIB/Archive/2026" "$LIB/Projects/Apollo"; : > "$LIB/.filesfolder"
printf 'one'   > "$LIB/one.txt"
printf 'two'   > "$LIB/two.txt"
printf 'clash' > "$LIB/clash.txt"; printf 'already' > "$LIB/Archive/clash.txt"
printf 'apollo' > "$LIB/Projects/Apollo/plan.pdf"
fixture_page 'Main/Outside.md' '# Outside the library'
ln -s ../.. "$LIB/Inbox/up"            # a symlink pointing out of the library
mkdir -p "$WIKI_PAGES/Secret/Vault"; : > "$WIKI_PAGES/Secret/Vault/.filesfolder"
printf 'secret' > "$WIKI_PAGES/Secret/Vault/plan.txt"
get_as "$ADMIN" 'api.php?action=list_spaces' > /dev/null

move() {  # move <jar> <rel> <dest> [library] [&space=X, or '' for none]
    post_as "$1" "api.php?action=move_library_item${5-&space=Main}" \
        "folder_path=$(python3 -c 'import urllib.parse,sys;print(urllib.parse.quote(sys.argv[1]))' "${4-Docs}")&rel=$(python3 -c 'import urllib.parse,sys;print(urllib.parse.quote(sys.argv[1]))' "$2")&dest=$(python3 -c 'import urllib.parse,sys;print(urllib.parse.quote(sys.argv[1]))' "$3")"
}
tree() { (cd "$LIB" && find . -mindepth 1 -not -name .filesfolder | sort | tr '\n' ' '); }

section 'Moving files and folders'
R=$(move "$RIA" one.txt Inbox)
assert_contains "a file into a folder"                 '"success":true' "$R"
assert_eq       "  it is there, with its content"      'one' "$(cat "$LIB/Inbox/one.txt" 2>/dev/null)"
assert_file_missing "  and gone from where it was"     "$LIB/one.txt"
R=$(move "$RIA" Inbox/one.txt '')
assert_eq       "back up to the top of the library"    'one' "$(cat "$LIB/one.txt" 2>/dev/null)"
R=$(move "$RIA" Projects Archive)
assert_contains "a folder into another"                '"success":true' "$R"
assert_eq       "  with everything in it"              'apollo' "$(cat "$LIB/Archive/Projects/Apollo/plan.pdf" 2>/dev/null)"
R=$(move "$RIA" Archive/Projects '')
assert_eq       "and back out"                         'apollo' "$(cat "$LIB/Projects/Apollo/plan.pdf" 2>/dev/null)"
R=$(move "$RIA" two.txt '')
assert_contains "to where it already is: nothing to do" '"unchanged":true' "$R"
assert_eq       "  and the file is untouched"          'two' "$(cat "$LIB/two.txt")"

section 'Refused, and nothing changes'
refused() {  # refused <label> <jar> <rel> <dest> <message> [library] [space]
    local before; before=$(find "$WIKI_PAGES" | sort | md5sum)
    local r; r=$(move "$2" "$3" "$4" "${6-Docs}" "${7-&space=Main}")
    assert_contains "$1" "$5" "$r"
    assert_eq "  and nothing moved" "$before" "$(find "$WIKI_PAGES" | sort | md5sum)"
}
refused "a name already in the destination"   "$RIA" clash.txt Archive  'already exists in that folder'
assert_eq "  the one there keeps its content"  'already' "$(cat "$LIB/Archive/clash.txt")"
refused "a folder into itself"                "$RIA" Projects Projects 'cannot be moved into itself'
refused "a folder into its own subfolder"     "$RIA" Projects Projects/Apollo 'cannot be moved into itself'
refused "a destination that does not exist"   "$RIA" two.txt Nowhere   'does not exist'
refused "an item that does not exist"         "$RIA" ghost.txt Inbox   'no longer there'
refused "climbing out with .."                "$RIA" two.txt ../..     'Invalid name'
refused "the library marker"                  "$RIA" .filesfolder Inbox 'Invalid name'
refused "out through a symlink"               "$RIA" two.txt Inbox/up   'Not inside the files library'
refused "a folder that is not a library"      "$RIA" Main.md ''         'Not a files library' ''
refused "a reader"                            "$REX" two.txt Inbox     'Readers cannot modify'
refused "another Space by path, no ?space="   "$RIA" plan.txt ''       'denied' Secret/Vault ''
R=$(move "$RIA" two.txt Inbox)
assert_contains "control: the same editor can move inside Main" '"success":true' "$R"

section 'A read-only Space'
post_as "$ADMIN" 'api.php?action=admin_set_space_readonly' 'space_name=Main&readonly=1' > /dev/null
refused "a frozen Space refuses a move"       "$ADMIN" Inbox/two.txt '' 'read-only'
post_as "$ADMIN" 'api.php?action=admin_set_space_readonly' 'space_name=Main&readonly=0' > /dev/null
R=$(move "$ADMIN" Inbox/two.txt '')
assert_contains "thawed, the same move goes through" '"success":true' "$R"

section 'Audit log'
audit=$(cat "$WIKI_ROOT"/logs/audit/*.log 2>/dev/null)
line=$(grep '"api_action":"move_library_item"' <<<"$audit" | grep '"object":"Docs/Projects"' | grep '"status":"success"' | head -1)
assert_contains "a move is recorded with where it went" '"object_new":"Docs/Archive/Projects"' "$line"
assert_contains "  as a rename of an attachment"        '"action":"rename"' "$line"
line=$(grep '"api_action":"move_library_item"' <<<"$audit" | grep '"object":"Docs/clash.txt"' | head -1)
assert_contains "a refused one is recorded as a failure" '"status":"failure"' "$line"

printf '\n'
exit $(( ASSERT_FAIL > 0 ))
