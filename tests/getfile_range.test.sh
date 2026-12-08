#!/usr/bin/env bash
# Astucia Wiki — Copyright (C) 2026 Mads Rotwitt
# Free software under the GNU GPL v3 or later. See LICENSE for the full notice,
# or <https://www.gnu.org/licenses/>. Distributed WITHOUT ANY WARRANTY.
#
# getfile.php answers a single byte range — what a <video> asks for to seek, and what
# Safari needs to play a video at all (the files library's image/video viewer).

set -uo pipefail
cd "$(dirname "$0")"
. lib/assert.sh
. lib/fixture.sh

fixture_start off || exit 1
trap fixture_stop EXIT
fixture_space Main
LIB="$WIKI_PAGES/Main/Media"
mkdir -p "$LIB"; : > "$LIB/.filesfolder"
python3 -c 'import sys; sys.stdout.write("".join(chr(48 + i % 10) for i in range(1000)))' > "$LIB/clip.mp4"
curl -s "$WIKI_URL/api.php?action=list_spaces" > /dev/null
URL="$WIKI_URL/getfile.php?path=Media/clip.mp4&space=Main"

# get <range> — "status|content-range|content-length|body"
get() {
    local h; h=$(mktemp)
    local body; body=$(curl -s -D "$h" ${1:+-H "Range: $1"} "$URL")
    local st cr cl ar
    st=$(head -1 "$h" | awk '{print $2}')
    cr=$(grep -i '^content-range:' "$h" | cut -d' ' -f2- | tr -d '\r')
    cl=$(grep -i '^content-length:' "$h" | cut -d' ' -f2- | tr -d '\r')
    ar=$(grep -i '^accept-ranges:' "$h" | cut -d' ' -f2- | tr -d '\r')
    rm -f "$h"
    printf '%s|%s|%s|%s|%s' "$st" "$cr" "$cl" "$ar" "${body:0:40}"
}

section 'the whole file'
assert_eq "no Range: 200, all of it, ranges offered" "200||1000|bytes|0123456789012345678901234567890123456789" "$(get '')"

section 'one range'
assert_eq "bytes=10-19"            "206|bytes 10-19/1000|10|bytes|0123456789"  "$(get 'bytes=10-19')"
assert_eq "bytes=995- (open end)"  "206|bytes 995-999/1000|5|bytes|56789"      "$(get 'bytes=995-')"
assert_eq "bytes=-3 (the last 3)"  "206|bytes 997-999/1000|3|bytes|789"        "$(get 'bytes=-3')"
assert_eq "an end past the file is clipped" "206|bytes 998-999/1000|2|bytes|89" "$(get 'bytes=998-5000')"

section 'what is not served as a range'
assert_eq "a start past the end: 416" "416|bytes */1000|||"                     "$(get 'bytes=2000-')"
assert_contains "several ranges: the whole file" "200||1000|"                   "$(get 'bytes=0-1,5-6')"
assert_contains "malformed: the whole file"      "200||1000|"                   "$(get 'bytes=abc')"

section 'Download keeps working with a range (resume)'
h=$(curl -s -D - -o /dev/null -H 'Range: bytes=0-9' "$URL&download=1")
assert_contains "206"                      "206"        "$h"
assert_contains "still an attachment"      "attachment" "$h"

printf '\n'
exit $(( ASSERT_FAIL > 0 ))
