#!/usr/bin/env bash
# Astucia Wiki — Copyright (C) 2026 Mads Rotwitt
# Free software under the GNU GPL v3 or later. See LICENSE for the full notice,
# or <https://www.gnu.org/licenses/>. Distributed WITHOUT ANY WARRANTY.
#
# Cancelling a queued AI job before the runner starts it (cancel_agent_job).
#
# The queue is the authority: the job flips to `cancelled` under the queue lock and only
# while it is still `queued`, so it cannot race a runner claiming it. Only the requester
# or an administrator may cancel, and the placeholder must be the one the job replies to.
# The requester gets the request back (it leaves the thread); an administrator cancelling
# somebody else's leaves a notice.

set -uo pipefail
cd "$(dirname "$0")"
. lib/assert.sh
. lib/fixture.sh

fixture_start otp || exit 1
trap fixture_stop EXIT
fixture_space Main

CFG='"ai_config":{"provider":"openai","api_url":"http://127.0.0.1:9/v1","api_key":"k","model":"m"}'
fixture_users "{\"users\":[
 {\"uid\":1,\"name\":\"Admin\",\"role\":\"admin\",\"auth\":\"otp\",\"email\":\"admin@example.com\"},
 {\"uid\":2,\"name\":\"Eddie\",\"role\":\"editor\",\"auth\":\"otp\",\"email\":\"eddie@example.com\"},
 {\"uid\":3,\"name\":\"Olga\",\"role\":\"editor\",\"auth\":\"otp\",\"email\":\"olga@example.com\"},
 {\"uid\":-7,\"name\":\"Bot\",\"role\":\"editor\",\"is_ai\":true,$CFG}]}"
ADMIN=$WIKI_ROOT/admin.jar; EDIT=$WIKI_ROOT/edit.jar; OTHER=$WIKI_ROOT/other.jar
fixture_login "$ADMIN" "uid=1&name=Admin&role=admin&auth=otp"
fixture_login "$EDIT"  "uid=2&name=Eddie&role=editor&auth=otp"
fixture_login "$OTHER" "uid=3&name=Olga&role=editor&auth=otp"
get_as "$ADMIN" 'api.php?action=list_spaces' > /dev/null

# A runner heartbeat, so the chat poll does not abandon the job as never-to-run.
printf '{"last_run":"%s","interval":2}' "$(date -Iseconds)" > "$WIKI_SYS/agent_jobs_heartbeat.json"

# queue <chat> — a fresh thread with Eddie's /aiJob in it; prints the placeholder's id.
queue() {
    printf '{"messages":[],"nextMessageId":1,"topic":"T"}' > "$WIKI_PAGES/Main/$1"
    post_as "$EDIT" 'api.php?action=queue_agent_job&space=Main' "file=$1&ai_user=Bot&prompt=go" \
    | python3 -c 'import json,sys
d=json.load(sys.stdin); print([m for m in d["data"]["messages"] if m.get("pending")][0]["id"])'
}
job_state() { python3 -c 'import json,sys
for j in json.load(open(sys.argv[1]))["jobs"]:
    if j["reply_to"]["chat"] == sys.argv[2]: print(j["state"])' "$WIKI_SYS/agent_jobs_queue.json" "$1"; }
cancel() { post_as "$1" 'api.php?action=cancel_agent_job&space=Main' "file=$2&id=$3"; }

section 'the placeholder names who asked'
id=$(queue A.chat)
assert_contains "job_by on the placeholder" '"job_by": 2' "$(python3 -m json.tool "$WIKI_PAGES/Main/A.chat")"
assert_eq       "job is queued"             "queued" "$(job_state A.chat)"

section 'someone else cannot cancel it'
r=$(cancel "$OTHER" A.chat "$id")
assert_contains "refused"                   'Only the person who asked' "$r"
assert_eq       "  …still queued"           "queued" "$(job_state A.chat)"
assert_contains "  …still pending"          '"pending"' "$(cat "$WIKI_PAGES/Main/A.chat")"

section 'the requester can'
r=$(cancel "$EDIT" A.chat "$id")
assert_contains "accepted"                  '"success":true' "$r"
assert_eq       "  …job is cancelled"       "cancelled" "$(job_state A.chat)"
assert_not_contains "  …no longer pending"  '"pending"' "$(cat "$WIKI_PAGES/Main/A.chat")"
assert_contains "  …the request comes back"  '"restore_text":"\/aiJob #Bot go"' "$r"
assert_eq       "  …and leaves the thread"  '[]' "$(python3 -c 'import json,sys;print(json.load(open(sys.argv[1]))["messages"])' "$WIKI_PAGES/Main/A.chat")"
r=$(cancel "$EDIT" A.chat "$id")
assert_contains "a second cancel is refused" 'no longer waiting' "$r"
r=$(get_as "$EDIT" 'api.php?action=list_my_jobs')
assert_contains "/jobs lists it as cancelled" '"state":"cancelled"' "$r"

section 'an administrator can'
id=$(queue B.chat)
r=$(cancel "$ADMIN" B.chat "$id")
assert_contains "accepted"                  '"success":true' "$r"
assert_eq       "  …job is cancelled"       "cancelled" "$(job_state B.chat)"
assert_contains "  …takes nothing back"     '"restore_text":null' "$r"
assert_contains "  …Eddie's request stays"  '/aiJob #Bot go' "$(cat "$WIKI_PAGES/Main/B.chat")"
assert_contains "  …the bubble says who cancelled" 'Job cancelled by Admin' "$(cat "$WIKI_PAGES/Main/B.chat")"
assert_contains "  …as a notice"            '"notice": "job_cancelled"' "$(python3 -m json.tool "$WIKI_PAGES/Main/B.chat")"

section 'a job the runner has started cannot be cancelled'
id=$(queue C.chat)
(cd "$WIKI_APP" && php -r 'require "config.php"; require_once "indexer.php"; require_once "agent_jobs.php";
agent_job_queue_mutate(function (array &$jobs) { foreach ($jobs as &$j)
    if ($j["reply_to"]["chat"] === "C.chat") $j["state"] = "running"; });')
r=$(cancel "$EDIT" C.chat "$id")
assert_contains "refused"                   'already started' "$r"
assert_eq       "  …still running"          "running" "$(job_state C.chat)"
assert_contains "  …placeholder untouched"  '"pending"' "$(cat "$WIKI_PAGES/Main/C.chat")"

section "another thread's job cannot be named"
id=$(queue D.chat)
# E.chat holds a placeholder that claims D's job — the job does not reply there.
jid=$(python3 -c 'import json,sys;print([m for m in json.load(open(sys.argv[1]))["messages"] if m.get("pending")][0]["job_id"])' "$WIKI_PAGES/Main/D.chat")
printf '{"messages":[{"id":1,"uid":-7,"name":"Bot","text":"","timestamp":"2026-01-01T00:00:00+00:00","pending":true,"job_id":"%s","job_by":2}],"nextMessageId":2}' "$jid" > "$WIKI_PAGES/Main/E.chat"
cancel "$EDIT" E.chat 1 > /dev/null
assert_eq       "D's job is still queued"   "queued" "$(job_state D.chat)"
r=$(cancel "$EDIT" D.chat "$id")
assert_contains "control: from its own thread it cancels" '"success":true' "$r"

section 'readers cannot'
fixture_login "$OTHER" "uid=3&name=Olga&role=reader&auth=otp"
id=$(queue F.chat)
r=$(cancel "$OTHER" F.chat "$id")
assert_not_contains "refused"               '"success":true' "$r"
assert_eq       "  …still queued"           "queued" "$(job_state F.chat)"

printf '\n'
exit $(( ASSERT_FAIL > 0 ))
