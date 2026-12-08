#!/usr/bin/env bash
# Astucia Wiki — Copyright (C) 2026 Mads Rotwitt
# Free software under the GNU GPL v3 or later. See LICENSE for the full notice,
# or <https://www.gnu.org/licenses/>. Distributed WITHOUT ANY WARRANTY.
#
# Renaming a file in a files library where it is (rename_library_item): the library's name
# rule (no slashes, no leading dot), never an overwrite, never outside the library or the
# reader's Spaces, nothing in a frozen Space, and every rename in the audit log.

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
mkdir -p "$LIB/Sub"; : > "$LIB/.filesfolder"
printf 'one'   > "$LIB/one.txt"
printf 'two'   > "$LIB/two.txt"
printf 'deep'  > "$LIB/Sub/deep.txt"
printf 'case'  > "$LIB/Case.txt"
printf 'keep'  > "$LIB/keep.txt"
mkdir -p "$WIKI_PAGES/Secret/Vault"; : > "$WIKI_PAGES/Secret/Vault/.filesfolder"
printf 'secret' > "$WIKI_PAGES/Secret/Vault/plan.txt"
get_as "$ADMIN" 'api.php?action=list_spaces' > /dev/null

enc() { python3 -c 'import urllib.parse,sys;print(urllib.parse.quote(sys.argv[1]))' "$1"; }
ren() {  # ren <jar> <rel> <name> [library] [&space=X, or '' for none]
    post_as "$1" "api.php?action=rename_library_item${5-&space=Main}" \
        "folder_path=$(enc "${4-Docs}")&rel=$(enc "$2")&name=$(enc "$3")"
}

section 'Renaming'
R=$(ren "$RIA" one.txt 'First (1).txt')
assert_contains "a file is renamed"                  '"success":true' "$R"
assert_contains "  and the response names it"        '"rel":"First (1).txt"' "$R"
assert_eq       "  with its content"                 'one' "$(cat "$LIB/First (1).txt" 2>/dev/null)"
assert_file_missing "  and the old name is gone"     "$LIB/one.txt"
R=$(ren "$RIA" Sub/deep.txt 'Deeper.txt')
assert_contains "in a subfolder, it stays there"     '"rel":"Sub\/Deeper.txt"' "$R"
assert_file_exists "  on disk"                       "$LIB/Sub/Deeper.txt"
R=$(ren "$RIA" two.txt 'two.txt')
assert_contains "the same name changes nothing"      '"unchanged":true' "$R"
R=$(ren "$RIA" Case.txt 'case.txt')
assert_contains "a change of case only"              '"success":true' "$R"
assert_file_exists "  on disk"                       "$LIB/case.txt"
R=$(ren "$RIA" two.txt 'a/b.txt')
assert_contains "slashes are dropped from a name, not followed" '"rel":"ab.txt"' "$R"
assert_file_exists "  so it stays in its folder"     "$LIB/ab.txt"

section 'Refused'
refused() {  # refused <label> <jar> <rel> <name> <expect> [library] [space]
    local before; before=$(cd "$LIB" && find . | sort | md5sum)
    R=$(ren "$2" "$3" "$4" "${6-Docs}" "${7-&space=Main}")
    assert_contains "$1" "$5" "$R"
    assert_eq "  …and nothing changed" "$before" "$(cd "$LIB" && find . | sort | md5sum)"
}
refused "an existing name is never overwritten"  "$RIA" keep.txt 'ab.txt'    'already exists'
refused "a name starting with a dot"             "$RIA" keep.txt '.htaccess' 'Invalid name'
refused "an empty name"                          "$RIA" keep.txt '   '       'Invalid name'
refused "a file that is not there"               "$RIA" gone.txt 'x.txt'     'no longer there'
refused "out of the library with .."             "$RIA" ../Main.md 'x.md'    'Invalid name'
refused "a folder that is not a library"         "$RIA" Main.md 'x.md'       'Not a files library' ''
refused "a reader"                               "$REX" keep.txt 'k.txt'     'Readers cannot modify'
refused "another Space by path, no ?space="      "$RIA" plan.txt 'p.txt'     'denied' Secret/Vault ''
assert_eq "  the other Space's file is untouched" 'secret' "$(cat "$WIKI_PAGES/Secret/Vault/plan.txt")"
R=$(ren "$RIA" keep.txt 'kept.txt')
assert_contains "control: the same editor can rename it" '"success":true' "$R"

section 'A read-only Space'
post_as "$ADMIN" 'api.php?action=admin_set_space_readonly' 'space_name=Main&readonly=1' > /dev/null
refused "a frozen Space refuses a rename"        "$ADMIN" kept.txt 'k2.txt'  'read-only'
post_as "$ADMIN" 'api.php?action=admin_set_space_readonly' 'space_name=Main&readonly=0' > /dev/null
R=$(ren "$ADMIN" kept.txt 'k2.txt')
assert_contains "thawed, the same rename goes through" '"success":true' "$R"

section 'Audit log'
audit=$(cat "$WIKI_ROOT"/logs/audit/*.log 2>/dev/null)
line=$(grep '"api_action":"rename_library_item"' <<<"$audit" | grep '"object":"Docs/one.txt"' | head -1)
assert_contains "a rename is recorded with the new name" '"object_new":"Docs/First (1).txt"' "$line"
assert_contains "  as a rename of an attachment"        '"action":"rename"' "$line"
line=$(grep '"api_action":"rename_library_item"' <<<"$audit" | grep '"object":"Docs/keep.txt"' | grep '"status":"failure"' | head -1)
assert_contains "a refused one is recorded as a failure" '"status":"failure"' "$line"

printf '\n'
exit $(( ASSERT_FAIL > 0 ))
