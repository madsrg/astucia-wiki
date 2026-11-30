#!/usr/bin/env bash
# Astucia Wiki — Copyright (C) 2026 Mads Rotwitt
# Free software under the GNU GPL v3 or later. See LICENSE for the full notice,
# or <https://www.gnu.org/licenses/>. Distributed WITHOUT ANY WARRANTY.
#
# Track changes on a list (`track_changes: true`, wiki_list_track_stamp() in lists.php):
#
#  - off by default — a list without the option gets no stamps;
#  - on: a new item gets _created/_createdBy/_updated/_updatedBy as the saver, a changed item
#    gets _updated/_updatedBy, an unchanged item keeps what it had — the server writes them,
#    so a forged stamp is replaced by the disk's, and "12" for 12 or a comment is no change;
#  - deleting a field marks nothing; turning tracking off keeps the stamps on disk;
#  - the AI tools stamp as the AI user, and wiki_create_list can turn tracking on;
#  - CSV and XML carry them.

set -uo pipefail
cd "$(dirname "$0")"
. lib/assert.sh
. lib/fixture.sh

fixture_start otp || exit 1
trap fixture_stop EXIT
fixture_space CRM
fixture_users '{"users":[
 {"uid":1,"name":"Admin","role":"admin","auth":"otp","email":"admin@example.com"},
 {"uid":2,"name":"Eve","role":"editor","auth":"otp","email":"eve@example.com"},
 {"uid":3,"name":"Carl","role":"editor","auth":"otp","email":"carl@example.com"},
 {"uid":-7,"name":"Bot","role":"editor","is_ai":true,"service_token":"wk_ai_trackbot","ai_config":{}}]}'
ADMIN=$WIKI_ROOT/admin.jar; EVE=$WIKI_ROOT/eve.jar; CARL=$WIKI_ROOT/carl.jar
fixture_login "$ADMIN" "uid=1&name=Admin&role=admin&auth=otp"
fixture_login "$EVE"   "uid=2&name=Eve&role=editor&auth=otp"
fixture_login "$CARL"  "uid=3&name=Carl&role=editor&auth=otp"

COLS='[{"id":"col_1","name":"ItemId","type":"autoincrement"},
  {"id":"col_2","name":"Name","type":"text_single","role":"title"},
  {"id":"col_3","name":"Score","type":"number"},
  {"id":"col_4","name":"Note","type":"text_single"}]'
cat > "$WIKI_PAGES/CRM/Plain.list" <<JSON
{"columns":$COLS,"items":[{"id":1,"col_1":1,"col_2":"Ann"}],"nextItemId":2}
JSON
cat > "$WIKI_PAGES/CRM/Tracked.list" <<JSON
{"columns":$COLS,"track_changes":true,
 "items":[{"id":1,"col_1":1,"col_2":"Ann","col_3":12},{"id":2,"col_1":2,"col_2":"Bo"}],"nextItemId":3}
JSON
get_as "$ADMIN" 'api.php?action=indexfiles&space=CRM' > /dev/null

# save_as <jar> <file> <python expression over `d`, the list on disk, returning the new list>
save_as() {
    local body
    body=$(python3 -c 'import json,sys
d = json.load(open(sys.argv[1]))
exec("out = " + sys.argv[2])
print(json.dumps(out))' "$WIKI_PAGES/CRM/$2" "$3")
    curl -s -b "$1" -c "$1" --max-time 15 -X POST -H 'Content-Type: application/json' --data-binary "$body" \
        "$WIKI_URL/api.php?action=save&space=CRM&file=$2"
}
gj() { python3 -c 'import json,sys
d = json.load(sys.stdin)
for k in sys.argv[1].split("."):
    d = d.get(k) if isinstance(d, dict) else (d[int(k)] if isinstance(d, list) and len(d) > int(k) else None)
print("" if d is None else (json.dumps(d) if isinstance(d, (dict, list, bool)) else d))' "$1"; }
# disk <file> <item id> [key]
disk() { python3 -c 'import json,sys
d = json.load(open(sys.argv[1]))
it = next((i for i in d["items"] if i["id"] == int(sys.argv[2])), None)
v = it.get(sys.argv[3]) if it is not None and len(sys.argv) > 3 else it
print(json.dumps(v, sort_keys=True))' "$WIKI_PAGES/CRM/$1" "$2" ${3:+"$3"}; }
put() { echo "dict(d, items=[dict(i, **{'$2': $3}) if i['id'] == $1 else i for i in d['items']])"; }
add() { echo "dict(d, items=d['items'] + [dict({'id': d['nextItemId'], 'col_1': d['nextItemId']}, **$1)], nextItemId=d['nextItemId'] + 1)"; }

section 'Off by default'
assert_eq 'a save to a list without the option (positive control)' 'true' "$(save_as "$EVE" Plain.list "$(add "{'col_2': 'Cy'}")" | gj success)"
assert_eq '  stamps nothing on the new item'        'null' "$(disk Plain.list 2 _created)"
assert_eq '  nor on a changed one'                  'null' "$(disk Plain.list 1 _updated)"
R=$(save_as "$EVE" Plain.list "$(put 1 _created '"2001-01-01T00:00:00Z"')")
assert_eq '  and a stamp sent by the writer is dropped' 'null' "$(disk Plain.list 1 _created)"

section 'A new item'
R=$(save_as "$EVE" Tracked.list "$(add "{'col_2': 'Cy', '_createdBy': {'uid': 1, 'name': 'Admin'}}")")
assert_eq 'saved'                                   'true' "$(echo "$R" | gj success)"
assert_eq '  created by the saver, not who it claims' '{"name": "Eve", "uid": 2}' "$(disk Tracked.list 3 _createdBy)"
assert_eq '  updated by the saver'                  '{"name": "Eve", "uid": 2}' "$(disk Tracked.list 3 _updatedBy)"
assert_contains '  created in UTC'                  'Z"' "$(disk Tracked.list 3 _created)"
assert_eq '  created and updated at the same time'  "$(disk Tracked.list 3 _created)" "$(disk Tracked.list 3 _updated)"
assert_eq '  the response carries the stamped list' 'Eve' "$(echo "$R" | gj list.items.2._createdBy.name)"
assert_eq 'the untouched items are not stamped'     'null' "$(disk Tracked.list 1 _updated)"

section 'A changed item'
CREATED=$(disk Tracked.list 3 _created)
sleep 1
assert_eq 'Carl changes it'                         'true' "$(save_as "$CARL" Tracked.list "$(put 3 col_4 '"hello"')" | gj success)"
assert_eq '  updated by Carl'                       '{"name": "Carl", "uid": 3}' "$(disk Tracked.list 3 _updatedBy)"
assert_eq '  still created by Eve'                  '{"name": "Eve", "uid": 2}' "$(disk Tracked.list 3 _createdBy)"
assert_eq '  at the time it was created'            "$CREATED" "$(disk Tracked.list 3 _created)"
assert_eq "  the update time moved on"              'true' "$(python3 -c "print(str($(disk Tracked.list 3 _updated) > $CREATED).lower())")"
save_as "$CARL" Tracked.list "$(put 1 col_4 '"x"')" > /dev/null
assert_eq 'an item from before tracking: updated'   '{"name": "Carl", "uid": 3}' "$(disk Tracked.list 1 _updatedBy)"
assert_eq '  but no invented creation'              'null' "$(disk Tracked.list 1 _created)"

section 'Not a change'
BEFORE=$(disk Tracked.list 1)
save_as "$EVE" Tracked.list "$(put 1 col_3 '"12"')" > /dev/null
assert_eq '"12" for 12 marks nothing'               "$BEFORE" "$(disk Tracked.list 1)"
save_as "$EVE" Tracked.list "$(put 2 col_4 '""')" > /dev/null
assert_eq '"" for nothing marks nothing'            'null' "$(disk Tracked.list 2 _updated)"
save_as "$EVE" Tracked.list "$(put 2 _comments '[{"text": "a note"}]')" > /dev/null
assert_contains 'a comment is added (positive control)' 'a note' "$(disk Tracked.list 2 _comments)"
assert_eq '  and is not a change to the item'       'null' "$(disk Tracked.list 2 _updated)"
save_as "$EVE" Tracked.list "$(put 3 _updatedBy "{'uid': 1, 'name': 'Admin'}")" > /dev/null
assert_eq 'a forged stamp is replaced by the disk'  '{"name": "Carl", "uid": 3}' "$(disk Tracked.list 3 _updatedBy)"
save_as "$EVE" Tracked.list "dict($(put 3 _created None), items=[{k: v for k, v in i.items() if k != '_created'} for i in d['items']])" > /dev/null
assert_eq 'a stamp left out is put back'            "$CREATED" "$(disk Tracked.list 3 _created)"
save_as "$EVE" Tracked.list "dict(d, columns=[c for c in d['columns'] if c['id'] != 'col_4'], items=[{k: v for k, v in i.items() if k != 'col_4'} for i in d['items']])" > /dev/null
assert_eq 'deleting a field (positive control)'     'null' "$(disk Tracked.list 3 col_4)"
assert_eq '  marks no item as changed'              '{"name": "Carl", "uid": 3}' "$(disk Tracked.list 3 _updatedBy)"

section 'Turned off'
save_as "$EVE" Tracked.list "dict({k: v for k, v in d.items() if k != 'track_changes'})" > /dev/null
assert_eq 'tracking off (positive control)'         'false' "$(python3 -c 'import json,sys;print(str("track_changes" in json.load(open(sys.argv[1]))).lower())' "$WIKI_PAGES/CRM/Tracked.list")"
assert_eq '  keeps the stamps on disk'              '{"name": "Carl", "uid": 3}' "$(disk Tracked.list 3 _updatedBy)"
save_as "$EVE" Tracked.list "$(put 3 col_2 '"Cyril"')" > /dev/null
assert_eq '  and a change no longer stamps'         '{"name": "Carl", "uid": 3}' "$(disk Tracked.list 3 _updatedBy)"
save_as "$EVE" Tracked.list "dict(d, track_changes=True)" > /dev/null

section 'AI users'
tool() {
    (cd "$WIKI_APP" && php -r '
require_once "config.php"; require_once "indexer.php"; require_once "space_settings.php";
require_once "search_index.php"; require_once "llm_providers.php"; require_once "wiki_ai_tools.php";
$space_dir = rtrim(PAGES_DIR, "/") . "/CRM";
$ai = ["uid" => -7, "name" => "Bot", "role" => "editor", "is_ai" => true];
echo execute_ai_tool($argv[1], json_decode($argv[2], true), $ai, new PageIndexer($space_dir), $space_dir);
' "$1" "$2" 2>&1)
}
R=$(tool wiki_add_list_item '{"path":"Tracked.list","fields":{"Name":"Dee"}}')
assert_contains 'an AI adds an item'                'Item 4 added' "$R"
assert_eq '  created by the AI user'                '{"name": "Bot", "uid": -7}' "$(disk Tracked.list 4 _createdBy)"
R=$(tool wiki_update_list_item '{"path":"Tracked.list","item_id":1,"fields":{"Score":13}}')
assert_contains 'an AI changes an item'             'updated' "$R"
assert_eq '  updated by the AI user'                '{"name": "Bot", "uid": -7}' "$(disk Tracked.list 1 _updatedBy)"
R=$(tool wiki_update_list_item '{"path":"Tracked.list","item_id":2,"comment":"from the bot"}')
assert_contains 'an AI comments (positive control)' 'added a comment' "$R"
assert_eq '  which is not a change to the item'     'null' "$(disk Tracked.list 2 _updated)"
R=$(tool wiki_add_list_item '{"path":"Plain.list","fields":{"Name":"Eli"}}')
assert_eq 'an AI add to an untracked list stamps nothing' 'null' "$(disk Plain.list 3 _created)"
R=$(tool wiki_create_list '{"path":"New.list","fields":[{"name":"Title","type":"text"}],"track_changes":true}')
assert_contains 'wiki_create_list with track_changes' 'List created' "$R"
assert_eq '  turns it on'                           'true' "$(python3 -c 'import json,sys;print(str(json.load(open(sys.argv[1])).get("track_changes")).lower())' "$WIKI_PAGES/CRM/New.list")"

section 'Exports'
CSV=$(get_as "$EVE" "export.php?space=CRM&path=Tracked.list&format=csv")
assert_contains 'CSV has the four columns'          'Created,"Created by",Modified,"Modified by"' "$CSV"
assert_contains '  with the names'                  'Bot' "$CSV"
if php -m 2>/dev/null | grep -qi simplexml; then
    XML=$(get_as "$EVE" "export.php?space=CRM&path=Tracked.list&format=xml")
    assert_contains 'XML has <created>'             '<created by="Bot"' "$XML"
    assert_contains '  and <updated>'               '<updated by="Bot"' "$XML"
else
    printf '  %s\n' "$(_dim 'XML skipped — no SimpleXML')"
fi
CSV=$(get_as "$EVE" "export.php?space=CRM&path=Plain.list&format=csv")
assert_not_contains 'an untracked list exports no such columns' 'Created by' "$CSV"

section 'Page generator templates'
TRACKED=$(python3 -c 'import json,sys
ix = json.load(open(sys.argv[1]))
print(next(k for k, v in ix.items() if v.get("path") == "Tracked.list"))' "$WIKI_PAGES/CRM/index.json")
printf -- '---\ngenerator_source: "CRM:%s"\ngenerator_folder: Out\n---\n# {{_title}}\nC=[{{_created}}] CB=[{{_createdBy}}] U=[{{_updated}}] UB=[{{_updatedBy}}]\n{{#_updated}}HASU{{/_updated}}{{^_updated}}NOU{{/_updated}}\n' \
    "$TRACKED" > "$WIKI_PAGES/CRM/Tpl.md"
get_as "$ADMIN" 'api.php?action=indexfiles&space=CRM' > /dev/null
TPL=$(python3 -c 'import json,sys
ix = json.load(open(sys.argv[1]))
print(next(k for k, v in ix.items() if v.get("path") == "Tpl.md"))' "$WIKI_PAGES/CRM/index.json")
R=$(post_as "$ADMIN" 'api.php?action=generator_render&space=CRM' "id=$TPL")
assert_eq 'the generator renders (positive control)' 'ok' "$(echo "$R" | gj status)"
assert_not_contains '  no unknown-field warning for the four' 'unknown_field' "$R"
CYRIL=$(cat "$WIKI_PAGES/CRM/Out/Cyril.md" 2>/dev/null)
assert_contains 'an item with all four: the names'        'CB=[Eve]' "$CYRIL"
assert_contains '  and who changed it'                    'UB=[Carl]' "$CYRIL"
EXPECT_C=$(cd "$WIKI_APP" && php -r 'require "lists.php"; echo wiki_list_comment_time(json_decode($argv[1]));' "$(disk Tracked.list 3 _created)")
assert_contains '  the times as comments print them'      "C=[$EXPECT_C]" "$CYRIL"
assert_contains '  a section on one shows'                'HASU' "$CYRIL"
BO=$(cat "$WIKI_PAGES/CRM/Out/Bo.md" 2>/dev/null)
assert_contains 'an item never changed: all empty'        'C=[] CB=[] U=[] UB=[]' "$BO"
assert_contains '  and its section hides'                 'NOU' "$BO"
save_as "$EVE" Tracked.list "dict({k: v for k, v in d.items() if k != 'track_changes'})" > /dev/null
post_as "$ADMIN" 'api.php?action=generator_render&space=CRM' "id=$TPL" > /dev/null
assert_contains 'tracking off: the template gets nothing' 'C=[] CB=[] U=[] UB=[]' "$(cat "$WIKI_PAGES/CRM/Out/Cyril.md" 2>/dev/null)"
save_as "$EVE" Tracked.list "dict(d, track_changes=True)" > /dev/null
C=$(post_as "$ADMIN" 'api.php?action=generator_create&space=CRM' "source=CRM:$TRACKED&path=StarterMd&folder=SM&format=md")
assert_contains 'the Markdown starter shows who changed the item' '{{#_updated}} — _Last changed{{#_updatedBy}} by {{_updatedBy}}' "$(cat "$WIKI_PAGES/CRM/StarterMd.md" 2>/dev/null)"
C=$(post_as "$ADMIN" 'api.php?action=generator_create&space=CRM' "source=CRM:$TRACKED&path=StarterHtml&folder=SH&format=html")
assert_contains '  so does the HTML one'                  '<p class="wk-muted">{{#_created}}Created' "$(cat "$WIKI_PAGES/CRM/StarterHtml.md" 2>/dev/null)"
C=$(post_as "$ADMIN" 'api.php?action=generator_create&space=CRM' "source=CRM:$(python3 -c 'import json,sys
ix = json.load(open(sys.argv[1]))
print(next(k for k, v in ix.items() if v.get("path") == "Plain.list"))' "$WIKI_PAGES/CRM/index.json")&path=StarterPlain&folder=SP&format=md")
assert_not_contains '  not for a list without tracking'   '_updated' "$(cat "$WIKI_PAGES/CRM/StarterPlain.md" 2>/dev/null)"

printf '\n'
exit $(( ASSERT_FAIL > 0 ))
