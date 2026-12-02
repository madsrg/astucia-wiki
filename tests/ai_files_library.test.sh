#!/usr/bin/env bash
# Astucia Wiki — Copyright (C) 2026 Mads Rotwitt
# Free software under the GNU GPL v3 or later. See LICENSE for the full notice,
# or <https://www.gnu.org/licenses/>. Distributed WITHOUT ANY WARRANTY.
#
# AI users and files libraries: wiki_list_library, wiki_fetch_file, wiki_upload_file, and
# wiki_read_page refusing a path inside a library.
#
# A library holds uploaded files, not pages: nothing in it is indexed, so an AI could not
# see it, and wiki_read_page — which has no library check — could still read a .md stored
# there by exact path. Now a library is listed and fetched through its own tools, exactly
# as stored (no extraction), and files are saved into one under the rules a person's
# upload follows (files_library.php): never overwrite, no dot-names, inside the library.
#
# Over MCP with real AI tokens, as an outside agent would call them; every route meets in
# execute_ai_tool(), which is where the Space, role and read-only guards are. Each refusal
# has a positive control beside it.

set -uo pipefail
cd "$(dirname "$0")"
. lib/assert.sh
. lib/fixture.sh

fixture_start otp || exit 1
trap fixture_stop EXIT

fixture_space Alpha
fixture_space Bravo
fixture_users '{"schema":3,"users":[
 {"uid":1,"name":"Admin","role":"admin","auth":"otp","email":"admin@example.com"},
 {"uid":-11,"name":"Filer","role":"editor","is_ai":true,"service_token":"wk_ai_filer","ai_config":{}},
 {"uid":-12,"name":"Scoped","role":"editor","is_ai":true,"service_token":"wk_ai_scoped","spaces":["Alpha"],"ai_config":{}},
 {"uid":-13,"name":"Looker","role":"reader","is_ai":true,"service_token":"wk_ai_look","ai_config":{}}]}'
printf '%s\n' '{"audit_log":true}' > "$WIKI_SYS/settings.json"
JAR=$WIKI_ROOT/jar
fixture_login "$JAR" "uid=1&name=Admin&role=admin&auth=otp"

LIB=$WIKI_PAGES/Alpha/Files
mkdir -p "$LIB/Reports"; : > "$LIB/.filesfolder"
printf 'hello library\n' > "$LIB/notes.txt"
printf 'a,b\n1,2\n' > "$LIB/Reports/data.csv"
printf '# In a library\n' > "$LIB/stored.md"
printf '\x89PNG\r\n\x1a\n\x00\x01\x02binary' > "$LIB/pic.png"
python3 -c 'import sys; open(sys.argv[1],"w").write("x" * 300000)' "$LIB/big.txt"
head -c 1200000 /dev/urandom > "$LIB/huge.bin"
fixture_page 'Alpha/Doc.md' '# Doc outside the library'
ln -s ../Doc.md "$LIB/escape.md"
mkdir -p "$WIKI_PAGES/Bravo/Secret"; : > "$WIKI_PAGES/Bravo/Secret/.filesfolder"
printf 'bravo only\n' > "$WIKI_PAGES/Bravo/Secret/s.txt"
get_as "$JAR" 'api.php?action=list_spaces' > /dev/null
get_as "$JAR" 'api.php?action=indexfiles&space=Alpha' > /dev/null

call() {  # call <token> <tool> [args-json] [space] → the tool's text
    local sp="${4-Alpha}"; local url="$WIKI_URL/mcp.php"; [ -n "$sp" ] && url="$url?space=$sp"
    curl -s -X POST -H "Authorization: Bearer $1" -H 'Content-Type: application/json' \
        -d "{\"jsonrpc\":\"2.0\",\"id\":1,\"method\":\"tools/call\",\"params\":{\"name\":\"$2\",\"arguments\":${3:-{\}}}}" \
        "$url" | python3 -c 'import json,sys; r=json.load(sys.stdin); print("".join(c.get("text","") for c in r.get("result",{}).get("content",[])) or json.dumps(r.get("error")))'
}
q() { python3 -c 'import json,sys; d=json.loads(sys.argv[1]); print(eval(sys.argv[2]))' "$1" "$2"; }

section 'Offered by role'
names() { curl -s -X POST -H "Authorization: Bearer $1" -H 'Content-Type: application/json' -d '{"jsonrpc":"2.0","id":1,"method":"tools/list"}' "$WIKI_URL/mcp.php?space=Alpha"; }
N=$(names wk_ai_filer)
assert_contains     "an editor gets wiki_list_library" '"wiki_list_library"' "$N"
assert_contains     "  wiki_fetch_file"                '"wiki_fetch_file"'   "$N"
assert_contains     "  and wiki_upload_file"           '"wiki_upload_file"'  "$N"
N=$(names wk_ai_look)
assert_contains     "a reader can list (control)"      '"wiki_list_library"' "$N"
assert_not_contains "  but is not offered the upload"  '"wiki_upload_file"'  "$N"

section 'wiki_list_library'
R=$(call wk_ai_filer wiki_list_library)
assert_eq "no path: the libraries in the Space"     "['Files']" "$(q "$R" 'd["libraries"]')"
R=$(call wk_ai_filer wiki_list_library '{"path":"Files"}')
assert_eq "a library: folders first, then files A-Z" "Reports big.txt escape.md huge.bin notes.txt pic.png stored.md" "$(q "$R" '" ".join(i["name"] for i in d["items"])')"
assert_eq "  a file has size, type and a link"       "14 text/plain getfile.php?path=Alpha%2FFiles%2Fnotes.txt" "$(q "$R" '" ".join(str(i[k]) for i in d["items"] if i["name"]=="notes.txt" for k in ("size","type","url"))')"
assert_not_contains "  the marker is never listed"   '.filesfolder' "$R"
R=$(call wk_ai_filer wiki_list_library '{"path":"Files/Reports"}')
assert_eq "a folder inside it"                       "Files/Reports/data.csv" "$(q "$R" 'd["items"][0]["path"]')"
assert_contains "a page folder is not a library"     'is not in a files library' "$(call wk_ai_filer wiki_list_library '{"path":"Doc.md"}')"
assert_contains "a dot-name is refused"              'starting with a dot' "$(call wk_ai_filer wiki_list_library '{"path":"Files/.filesfolder"}')"
assert_contains "wiki_list_pages points at the tool" 'use wiki_list_library' "$(names wk_ai_filer)"

section 'wiki_fetch_file'
R=$(call wk_ai_filer wiki_fetch_file '{"path":"Files/notes.txt"}')
assert_eq "a text file comes back as text"            "text|hello library" "$(q "$R" 'd["encoding"]+"|"+d["content"].strip()')"
R=$(call wk_ai_filer wiki_fetch_file '{"path":"Files/pic.png"}')
assert_eq "a binary file: details and link, no content" "image/png False" "$(q "$R" 'd["type"], "content" in d' | tr -d "(),'")"
R=$(call wk_ai_filer wiki_fetch_file '{"path":"Files/pic.png","as_base64":true}')
assert_eq "  as base64 on request, byte for byte"      "$(base64 -w0 "$LIB/pic.png")" "$(q "$R" 'd["content"]')"
R=$(call wk_ai_filer wiki_fetch_file '{"path":"Files/big.txt"}')
# Through stdin: 256 KB is too long for a command-line argument.
assert_eq "a long text file is cut at 256 KB, and says so" "262144 True" "$(printf '%s' "$R" | python3 -c 'import json,sys; d=json.load(sys.stdin); print(len(d["content"]), d["truncated"])')"
assert_contains "base64 over 1 MB is refused, with the link" 'over the 1 MB limit' "$(call wk_ai_filer wiki_fetch_file '{"path":"Files/huge.bin","as_base64":true}')"
R=$(call wk_ai_filer wiki_fetch_file '{"path":"Files/stored.md"}')
assert_contains "a .md in a library is fetched as a file" '# In a library' "$R"
R=$(call wk_ai_filer wiki_fetch_file '{"path":"Files/escape.md"}')
assert_contains     "a symlink out of the library is refused" 'is not in a files library' "$R"
assert_not_contains "  and the page behind it is not read"    'Doc outside' "$R"
R=$(call wk_ai_filer wiki_fetch_file '{"path":"Doc.md"}')
assert_contains "a page is not a library file"         'is not in a files library' "$R"
R=$(call wk_ai_filer wiki_fetch_file '{"path":"Files/../Doc.md"}')
assert_not_contains "climbing out reads nothing"       'Doc outside' "$R"

section 'wiki_read_page no longer reads inside a library'
R=$(call wk_ai_filer wiki_read_page '{"path":"Files/stored.md"}')
assert_contains     "refused, pointing at wiki_fetch_file" 'Use wiki_fetch_file' "$R"
assert_not_contains "  and the file is not read"           '# In a library' "$R"
assert_contains     "a page outside still reads (control)" 'Doc outside' "$(call wk_ai_filer wiki_read_page '{"path":"Doc.md"}')"

section 'wiki_upload_file'
R=$(call wk_ai_filer wiki_upload_file '{"path":"Files/Exports","name":"Q3 sales.csv","content":"region,total\nEU,10\n"}')
assert_eq "saved, into a folder created for it"     "Files/Exports/Q3 sales.csv" "$(q "$R" 'd["path"]')"
assert_eq "  with exactly the content sent"         "$(printf 'region,total\nEU,10\n')" "$(cat "$LIB/Exports/Q3 sales.csv")"
assert_contains "  and a link"                       'getfile.php?path=Alpha%2FFiles%2FExports%2FQ3%20sales.csv' "$R"
R=$(call wk_ai_filer wiki_upload_file '{"path":"Files/Exports","name":"Q3 sales.csv","content":"second"}')
assert_eq "the same name again is never overwritten" "Q3 sales (1).csv" "$(q "$R" 'd["saved"]')"
assert_contains "  the result says it was renamed"   'already existed' "$R"
assert_eq "  and the first file is untouched"        "$(printf 'region,total\nEU,10\n')" "$(cat "$LIB/Exports/Q3 sales.csv")"
B64=$(printf '\x00\x01\xffbin' | base64 -w0)
R=$(call wk_ai_filer wiki_upload_file "{\"path\":\"Files\",\"name\":\"blob.bin\",\"content\":\"$B64\",\"encoding\":\"base64\"}")
assert_eq "base64 is decoded, byte for byte"         "$B64" "$(base64 -w0 "$LIB/blob.bin")"
nothing() {  # nothing <label> <args-json> <expected error> [token]
    local before; before=$(find "$WIKI_PAGES" -type f | sort | md5sum)
    local r; r=$(call "${4:-wk_ai_filer}" wiki_upload_file "$2")
    assert_contains "$1" "$3" "$r"
    assert_eq "  and nothing was written" "$before" "$(find "$WIKI_PAGES" -type f | sort | md5sum)"
}
nothing "invalid base64 is refused"      '{"path":"Files","name":"x.bin","content":"@@@","encoding":"base64"}' 'not valid base64'
nothing "a dot-name is refused"          '{"path":"Files","name":".htaccess","content":"x"}'                  'may not start with a dot'
nothing "outside a library is refused"   '{"path":"Notes","name":"x.txt","content":"x"}'                       'is not in a files library'
nothing "the marker cannot be replaced"  '{"path":"Files","name":".filesfolder","content":"x"}'              'may not start with a dot'
nothing "a reader cannot upload"         '{"path":"Files","name":"r.txt","content":"x"}'                       'read-only (reader) role' wk_ai_look
R=$(call wk_ai_filer wiki_upload_file '{"path":"Files","name":"../../Escape.md","content":"x"}')
assert_eq "a name with a path keeps only its last part, in the library" "Files/Escape.md" "$(q "$R" 'd["path"]')"

section 'Overwrite, only when asked'
R=$(call wk_ai_filer wiki_upload_file '{"path":"Files/Exports","name":"Q3 sales.csv","content":"replaced\n","overwrite":true}')
assert_eq       "overwrite: true replaces the file, same name" "Files/Exports/Q3 sales.csv" "$(q "$R" 'd["path"]')"
assert_eq       "  with the new content"                       'replaced' "$(cat "$LIB/Exports/Q3 sales.csv")"
assert_contains "  and says it replaced it"                    'was replaced' "$R"
assert_eq       "  and made no (2) beside it"                  '' "$(ls "$LIB/Exports" | grep -F 'Q3 sales (2)')"
assert_eq       "  nor left its temporary file behind"         '' "$(ls -A "$LIB/Exports" | grep '^\.upload-')"
R=$(call wk_ai_filer wiki_upload_file '{"path":"Files/Exports","name":"fresh.txt","content":"new","overwrite":true}')
assert_eq       "overwrite with a new name just saves it"      'fresh.txt' "$(q "$R" 'd["saved"]')"
assert_not_contains "  and does not claim to have replaced anything" 'replaced' "$R"
R=$(call wk_ai_filer wiki_upload_file '{"path":"Files/Exports","name":"fresh.txt","content":"again"}')
assert_eq       "without the flag, still never overwritten (control)" 'fresh (1).txt' "$(q "$R" 'd["saved"]')"
assert_contains "  and the result says how to replace it"      'Pass \"overwrite\": true' "$R"
assert_eq       "  the original kept"                          'new' "$(cat "$LIB/Exports/fresh.txt")"
nothing "a folder is never replaced"     '{"path":"Files","name":"Reports","content":"x","overwrite":true}'   'is a folder'
assert_eq       "  the folder and its file are still there"    'a,b' "$(head -1 "$LIB/Reports/data.csv")"

section 'Space isolation'
R=$(call wk_ai_scoped wiki_list_library '{"path":"Bravo/Secret"}' '')
assert_contains     "a Space-limited AI cannot reach another Space's library" 'access denied' "$R"
assert_contains     "  nor fetch from it"                                      'access denied' "$(call wk_ai_scoped wiki_fetch_file '{"path":"Bravo/Secret/s.txt"}' '')"
assert_contains     "an unrestricted AI can (control)"                         'bravo only' "$(call wk_ai_filer wiki_fetch_file '{"path":"Bravo/Secret/s.txt"}' '')"
before=$(find "$WIKI_PAGES/Bravo" -type f | sort | md5sum)
assert_contains     "and the limited one cannot upload there"                  'access denied' "$(call wk_ai_scoped wiki_upload_file '{"path":"Bravo/Secret","name":"x.txt","content":"x"}' '')"
assert_eq           "  nothing written in Bravo"                               "$before" "$(find "$WIKI_PAGES/Bravo" -type f | sort | md5sum)"

section 'A read-only Space'
post_as "$JAR" 'api.php?action=admin_set_space_readonly' 'space_name=Alpha&readonly=1' > /dev/null
assert_contains "an upload into a frozen Space is refused" 'is read-only' "$(call wk_ai_filer wiki_upload_file '{"path":"Files","name":"frozen.txt","content":"x"}')"
assert_contains "  reading still works (control)"          'hello library' "$(call wk_ai_filer wiki_fetch_file '{"path":"Files/notes.txt"}')"
post_as "$JAR" 'api.php?action=admin_set_space_readonly' 'space_name=Alpha&readonly=0' > /dev/null
assert_contains "thawed, the same upload goes through"     '"saved": "frozen.txt"' "$(call wk_ai_filer wiki_upload_file '{"path":"Files","name":"frozen.txt","content":"x"}')"

section 'Audit log'
audit=$(cat "$WIKI_ROOT"/logs/audit/*.log 2>/dev/null)
line=$(grep '"tool":"wiki_upload_file"' <<<"$audit" | grep 'Q3 sales (1).csv' | head -1)
assert_contains "the upload is recorded under the name it was saved as" 'Files/Exports/Q3 sales (1).csv' "$line"
assert_contains "  as an attach"                                         '"action":"attach"' "$line"
assert_contains "  by the AI user"                                       'Filer' "$line"
line=$(grep '"tool":"wiki_upload_file"' <<<"$audit" | grep 'Files/Exports/Q3 sales.csv' | grep '"action":"update"' | head -1)
assert_contains "a replacement is recorded as an update of that file" 'Files/Exports/Q3 sales.csv' "$line"

section 'A person'"'"'s upload still follows the shared rules (control)'
printf 'one' > "$WIKI_ROOT/up.txt"
r=$(curl -s -b "$JAR" -F "folder_path=Files" -F "file=@$WIKI_ROOT/up.txt;filename=notes.txt" "$WIKI_URL/api.php?action=upload_to_folder&space=Alpha")
assert_contains "a clashing name becomes (1), as before" '"name":"notes (1).txt"' "$r"
assert_eq       "  and the original is untouched"          'hello library' "$(cat "$LIB/notes.txt")"

printf '\n'
exit $(( ASSERT_FAIL > 0 ))
