#!/usr/bin/env bash
# Astucia Wiki — Copyright (C) 2026 Mads Rotwitt
# Free software under the GNU GPL v3 or later. See LICENSE for the full notice,
# or <https://www.gnu.org/licenses/>. Distributed WITHOUT ANY WARRANTY.
#
# getfile.php with a service token. An AI user or API account can read and write the pages it
# may reach through api.php and mcp.php; it may now fetch their attachments too, under the
# same Space rule. Also: no dot-folder anywhere below the base — `path=.git/config` served
# git's internals before, to anyone signed in.
#
# Every refusal has a positive control beside it.

set -uo pipefail
cd "$(dirname "$0")"
. lib/assert.sh
. lib/fixture.sh

fixture_start otp || exit 1
trap fixture_stop EXIT
fixture_space Alpha
fixture_space Bravo
fixture_users '{"users":[
 {"uid":1,"name":"Admin","role":"admin","auth":"otp","email":"admin@example.com"},
 {"uid":2,"name":"Rita","role":"reader","auth":"otp","email":"rita@example.com","spaces":["Alpha"]},
 {"uid":-7,"name":"Bot","role":"editor","is_ai":true,"service_token":"wk_ai_bot","spaces":["Alpha"],"ai_config":{"rest_api":true}},
 {"uid":-8,"name":"Off","role":"editor","is_ai":true,"disabled":true,"service_token":"wk_ai_off","ai_config":{"rest_api":true}},
 {"uid":-20,"name":"Script","role":"editor","is_system":true,"service_token":"wk_sys_script"}]}'
AD=$WIKI_ROOT/jar-a; RD=$WIKI_ROOT/jar-r
fixture_login "$AD" "uid=1&name=Admin&role=admin&auth=otp"
fixture_login "$RD" "uid=2&name=Rita&role=reader&auth=otp&spaces=Alpha"

mkdir -p "$WIKI_PAGES/Alpha/Doc.md.uploads" "$WIKI_PAGES/Bravo/Doc.md.uploads" "$WIKI_PAGES/.git" "$WIKI_PAGES/Alpha/.git"
printf 'ALPHA-IMAGE' > "$WIKI_PAGES/Alpha/Doc.md.uploads/photo.png"
printf 'BRAVO-IMAGE' > "$WIKI_PAGES/Bravo/Doc.md.uploads/secret.png"
printf '[remote "origin"]\n\turl = https://user:SECRET@example.com/repo.git\n' > "$WIKI_PAGES/.git/config"
cp "$WIKI_PAGES/.git/config" "$WIKI_PAGES/Alpha/.git/config"

# tok <token> <query> → "<status> <body>"
tok() { curl -s -o "$WIKI_ROOT/body" -w '%{http_code}' -H "Authorization: Bearer $1" "$WIKI_URL/getfile.php?$2"; printf ' %s' "$(cat "$WIKI_ROOT/body")"; }
anon() { curl -s -o "$WIKI_ROOT/body" -w '%{http_code}' "$WIKI_URL/getfile.php?$1"; printf ' %s' "$(cat "$WIKI_ROOT/body")"; }
sess() { curl -s -o "$WIKI_ROOT/body" -w '%{http_code}' -b "$1" "$WIKI_URL/getfile.php?$2"; printf ' %s' "$(cat "$WIKI_ROOT/body")"; }
PHOTO='path=Doc.md.uploads/photo.png&space=Alpha'

section 'A service token'
assert_eq "an AI user's token fetches an attachment in its Space"  '200 ALPHA-IMAGE' "$(tok wk_ai_bot "$PHOTO")"
assert_eq "an API account's token does too"                        '200 ALPHA-IMAGE' "$(tok wk_sys_script "$PHOTO")"
assert_eq "  and one in any Space, having no restriction"          '200 BRAVO-IMAGE' "$(tok wk_sys_script 'path=Doc.md.uploads/secret.png&space=Bravo')"
assert_eq "no token, no session: refused"                          '401 Authentication Required' "$(anon "$PHOTO")"
assert_eq "an unknown token: refused"                              '401 Authentication Required' "$(tok wk_ai_nope "$PHOTO")"
assert_eq "a switched-off AI user's token: refused"                '401 Authentication Required' "$(tok wk_ai_off "$PHOTO")"

section 'The token keeps to its Spaces'
assert_eq "Bot (Alpha only) is refused Bravo by ?space="            '403 Access Denied' "$(tok wk_ai_bot 'path=Doc.md.uploads/secret.png&space=Bravo')"
assert_eq "  and with no ?space=, by the path"                      '403 Access Denied' "$(tok wk_ai_bot 'path=Bravo/Doc.md.uploads/secret.png')"
assert_eq "  control: the same form reaches Alpha"                  '200 ALPHA-IMAGE' "$(tok wk_ai_bot 'path=Alpha/Doc.md.uploads/photo.png')"

section 'Paused AI users'
printf '{"ai_pause":{"at":"2026-11-30T12:00:00+00:00","by":"Admin"}}' > "$WIKI_SYS/settings.json"
assert_contains "an AI user's token is refused while paused"       '503 AI users are paused' "$(tok wk_ai_bot "$PHOTO")"
assert_eq       "  an API account is not an AI user"               '200 ALPHA-IMAGE' "$(tok wk_sys_script "$PHOTO")"
rm -f "$WIKI_SYS/settings.json"
assert_eq       "  resumed, it fetches again"                      '200 ALPHA-IMAGE' "$(tok wk_ai_bot "$PHOTO")"

section 'Sessions are unchanged'
assert_eq "a signed-in admin fetches it"                           '200 ALPHA-IMAGE' "$(sess "$AD" "$PHOTO")"
assert_eq "a reader limited to Alpha is refused Bravo"             '403 Access Denied' "$(sess "$RD" 'path=Bravo/Doc.md.uploads/secret.png')"
assert_eq "  control: and fetches Alpha"                           '200 ALPHA-IMAGE' "$(sess "$RD" "$PHOTO")"

section 'No dot-folders'
assert_eq "path=.git/config at the root: refused (it served this)" '403 Access Denied' "$(sess "$AD" 'path=.git/config')"
assert_eq "  inside a Space"                                       '403 Access Denied' "$(sess "$AD" 'path=.git/config&space=Alpha')"
assert_eq "  through a Space with no ?space="                      '403 Access Denied' "$(sess "$AD" 'path=Alpha/.git/config')"
assert_eq "  for a token too"                                      '403 Access Denied' "$(tok wk_sys_script 'path=.git/config')"
assert_not_contains "the secret never comes back"                  'SECRET' "$(sess "$AD" 'path=.git/config')"
assert_eq "  control: an attachment beside it is served"           '200 ALPHA-IMAGE' "$(sess "$AD" "$PHOTO")"

printf '\n'
exit $(( ASSERT_FAIL > 0 ))
