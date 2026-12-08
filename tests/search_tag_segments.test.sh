#!/usr/bin/env bash
# Astucia Wiki — Copyright (C) 2026 Mads Rotwitt
# Free software under the GNU GPL v3 or later. See LICENSE for the full notice,
# or <https://www.gnu.org/licenses/>. Distributed WITHOUT ANY WARRANTY.
#
# A tag search finds a taxonomy term by its own name, not only by its full path:
# `tag:Mammal` finds `Animal class/Mammal` (wiki_tax_search_matches, taxonomy.php). It
# used to find nothing, since the filter compared from the root of the path. Whole
# segments only, and searching only — a tag's own page keeps the exact rule.

set -uo pipefail
cd "$(dirname "$0")"
. lib/assert.sh
. lib/fixture.sh

fixture_start off || exit 1
trap fixture_stop EXIT
fixture_space Main
fixture_page 'Main/fox.md'     '# Fox'
fixture_page 'Main/whale.md'   '# Whale'
fixture_page 'Main/robin.md'   '# Robin'
fixture_page 'Main/mamba.md'   '# Mamba'
fixture_page 'Main/europe.md'  '# Europe market'
curl -s "$WIKI_URL/api.php?action=list_spaces" > /dev/null
curl -s "$WIKI_URL/api.php?action=indexfiles&space=Main" > /dev/null

page_id() { python3 -c 'import json,sys
print(next(k for k,v in json.load(open(sys.argv[1])).items() if v.get("path")==sys.argv[2]))' "$WIKI_PAGES/Main/index.json" "$1"; }
tag() { curl -s -X POST "$WIKI_URL/api.php?action=update_tags&space=Main" \
          --data-urlencode "id=$(page_id "$1")" --data-urlencode "tags=$2" > /dev/null; }
tag fox.md    '["Animal class/Mammal"]'
tag whale.md  '["Animal class/Mammal/Whales"]'
tag robin.md  '["Animal class/Bird"]'
tag mamba.md  '["Animal class/Reptile", "Mamba"]'
tag europe.md '["Market/Europe"]'

# found <query> — the paths a search returns, sorted
found() { curl -s -G "$WIKI_URL/api.php" --data-urlencode action=advanced_search --data-urlencode space=Main \
            --data-urlencode "q=$1" \
          | python3 -c 'import json,sys; print(" ".join(sorted(r["path"] for r in json.load(sys.stdin).get("data") or [])))'; }

section 'a term by its own name'
assert_eq "tag:Mammal finds the term and what is below it" "fox.md whale.md" "$(found 'tag:Mammal')"
assert_eq "  in any case"                                  "fox.md whale.md" "$(found 'tag:mammal')"
assert_eq "tag:Whales, a leaf two levels down"             "whale.md"        "$(found 'tag:Whales')"
assert_eq "tag:Mammal/Whales, a tail of the path"          "whale.md"        "$(found 'tag:Mammal/Whales')"
assert_eq "tag:Europe"                                     "europe.md"       "$(found 'tag:Europe')"

section 'what still works as before'
assert_eq "the full path"                                  "fox.md whale.md" "$(found 'tag:"Animal class/Mammal"')"
assert_eq "a folder finds everything below it"             "fox.md mamba.md robin.md whale.md" "$(found 'tag:"Animal class"')"
assert_eq "a plain tag"                                    "mamba.md"        "$(found 'tag:Mamba')"
assert_eq "two tags must both match"                       "mamba.md"        "$(found 'tag:Reptile tag:Mamba')"

section 'whole segments only'
assert_eq "not part of a word (Mam)"                       ""                "$(found 'tag:Mam')"
assert_eq "not part of a segment (class/Mammal)"           ""                "$(found 'tag:class/Mammal')"
assert_eq "not a segment out of order (Mammal/Animal class)" ""              "$(found 'tag:"Mammal/Animal class"')"

section "a tag's own page keeps the exact rule"
r=$(curl -s -G "$WIKI_URL/api.php" --data-urlencode action=get_pages_by_tag --data-urlencode space=Main --data-urlencode tag=Mammal)
assert_not_contains "get_pages_by_tag Mammal is not Animal class/Mammal" 'fox.md' "$r"

printf '\n'
exit $(( ASSERT_FAIL > 0 ))
