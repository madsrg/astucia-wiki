#!/usr/bin/env bash
# Astucia Wiki — Copyright (C) 2026 Mads Rotwitt
# Free software under the GNU GPL v3 or later. See LICENSE for the full notice,
# or <https://www.gnu.org/licenses/>. Distributed WITHOUT ANY WARRANTY.
#
# The browser's half of "which AI user does this message address": the first one mentioned.
#
# Both chat composers (modules/chat, modules/page_chat) used to take the mentioned AI user in
# users.json order, and the server the one with the longest name — so with two AI users in a
# message the browser could focus on and wait for one while the server started the other.
# Both now follow one rule, the first mention; the server's half is in
# ai_mention_routing.test.sh. This runs firstMentionedAi() itself under Node, and checks both
# composers call it rather than a copy of their own.
#
# Node is not a test dependency — no node means skip, not fail.

set -uo pipefail
cd "$(dirname "$0")"
. lib/assert.sh

if ! command -v node >/dev/null 2>&1; then
    printf '  %s\n' "$(_dim 'skipped — no node on PATH')"
    exit 0
fi

R=$(cd .. && node --input-type=module -e "
globalThis.localStorage = { getItem() { return null; }, setItem() {}, removeItem() {} };
const { firstMentionedAi } = await import('./modules/core/chat_focus.js');
const ais = [{ name: 'Reviewer' }, { name: 'Writer' }, { name: 'gpt120' }, { name: 'gpt120-think' }];
const t = (s) => (firstMentionedAi(s, ais) || { name: '(none)' }).name;
console.log([
  t('#Writer draft it, then #Reviewer check it'), t('#Reviewer check it, then #Writer fix it'),
  t('thanks #gpt120 and #gpt120-think'), t('#gpt120-think go'), t('#gpt120x go'),
  t('@Writer, over to you'), t('no mention here'), t('#writer in lower case'),
].join(' '));
" 2>&1)

section 'firstMentionedAi'
assert_eq "the first mention wins, whatever the names' lengths or the list order" \
          'Writer Reviewer gpt120 gpt120-think (none) Writer (none) Writer' "$R"

section 'both composers use it'
for f in chat page_chat; do
    assert_eq "modules/$f calls firstMentionedAi" 1 "$(grep -c 'firstMentionedAi(text, aiUsers)' "../modules/$f/index.js")"
    assert_eq "  and has no list-order lookup of its own" 0 "$(grep -c 'mentions.includes(u.name' "../modules/$f/index.js")"
done

printf '\n'
exit $(( ASSERT_FAIL > 0 ))
