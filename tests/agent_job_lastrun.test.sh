#!/usr/bin/env bash
# Astucia Wiki — Copyright (C) 2026 Mads Rotwitt
# Free software under the GNU GPL v3 or later. See LICENSE for the full notice,
# or <https://www.gnu.org/licenses/>. Distributed WITHOUT ANY WARRANTY.
#
# Scheduled jobs' "Last run" survives what happens during a tick (scheduled_jobs_mutate in
# agent_jobs.php). The runner read agent_jobs.json when a tick began, ran the due jobs — each a
# slow LLM call — and wrote its copy back whole at the end, so anything written meanwhile was
# lost: a Run now's Last run, a switch on the list. Here a slow stand-in LLM keeps the runner on
# job A while an administrator switches job B off and runs job C with Run now; afterwards A and
# C both have their Last run, C's survives the runner's write, B stayed off and did not run.

set -uo pipefail
cd "$(dirname "$0")"
. lib/assert.sh
. lib/fixture.sh

fixture_start otp || exit 1
fixture_space Main

LLM_DIR=$WIKI_ROOT/llm; mkdir -p "$LLM_DIR"
cat > "$LLM_DIR/router.php" <<'PHP'
<?php
$in = json_decode(file_get_contents('php://input'), true) ?: [];
$prompt = json_encode($in['messages'] ?? []);
file_put_contents(__DIR__ . '/calls', (strpos($prompt, 'JOB-A') !== false ? 'A' : (strpos($prompt, 'JOB-B') !== false ? 'B' : (strpos($prompt, 'JOB-C') !== false ? 'C' : '?'))) . "\n", FILE_APPEND);
if (strpos($prompt, 'JOB-A') !== false) sleep(6);      // the slow one: the runner is busy here
header('Content-Type: application/json');
echo json_encode(['choices' => [['finish_reason' => 'stop', 'message' => ['role' => 'assistant', 'content' => 'Done.']]]]);
return true;
PHP
LLM_PORT=$(python3 -c 'import socket;s=socket.socket();s.bind(("127.0.0.1",0));print(s.getsockname()[1]);s.close()')
( cd "$LLM_DIR" && PHP_CLI_SERVER_WORKERS=4 exec php -S "127.0.0.1:$LLM_PORT" router.php ) > "$LLM_DIR/log" 2>&1 &
LLM_PID=$!
trap 'kill "$LLM_PID" 2>/dev/null; fixture_stop' EXIT
until curl -sf --max-time 2 -X POST "http://127.0.0.1:$LLM_PORT/" -d '{}' >/dev/null 2>&1; do sleep 0.1; done
: > "$LLM_DIR/calls"

printf '[{"id":"c1","name":"Stub","provider":"openai","api_url":"http://127.0.0.1:%s/v1/chat/completions","api_key":"k","extra_headers":[]}]' "$LLM_PORT" > "$WIKI_SYS/llm_connections.json"
fixture_users '{"schema":3,"users":[
 {"uid":1,"name":"Admin","role":"admin","auth":"otp","email":"admin@example.com"},
 {"uid":-11,"name":"Bot","role":"editor","is_ai":true,"ai_config":{"connection_id":"c1","model":"m","max_tokens":100}}]}'
AD=$WIKI_ROOT/admin.jar
fixture_login "$AD" "uid=1&name=Admin&role=admin&auth=otp"
get_as "$AD" 'api.php?action=list_spaces' > /dev/null

# A and B due now (every 5 minutes, counting since long ago); C is only run by hand.
job() { printf '{"id":"%s","name":"%s","enabled":%s,"ai_user_uid":-11,"space":"Main","prompt":"%s","since":"2001-01-01T00:00:00+00:00","schedule":%s}' "$1" "$1" "$2" "JOB-$1" "$3"; }
EVERY='{"type":"minutes","interval":5}'
printf '{"jobs":[%s,%s,%s]}' "$(job A true "$EVERY")" "$(job B true "$EVERY")" "$(job C false '{"type":"daily","time":"03:00"}')" > "$WIKI_SYS/agent_jobs.json"
field() { python3 -c 'import json,sys; j=next(j for j in json.load(open(sys.argv[1]))["jobs"] if j["id"]==sys.argv[2]); print(j.get(sys.argv[3]))' "$WIKI_SYS/agent_jobs.json" "$1" "$2"; }

# The tick, in the background: B is listed after A, so it is reached only after A's 6 s.
(cd "$WIKI_APP" && php run_ai_agent_jobs.php > "$WIKI_ROOT/runner.log" 2>&1) &
RUNNER=$!
i=0; until grep -q '^A$' "$LLM_DIR/calls" 2>/dev/null; do i=$((i+1)); [ $i -gt 100 ] && break; sleep 0.1; done

section 'Meanwhile, an administrator'
r=$(post_as "$AD" 'api.php?action=admin_toggle_agent_job' 'id=B&enabled=0')
assert_contains "switches job B off"                    '"enabled":false' "$r"
r=$(post_as "$AD" 'api.php?action=admin_run_agent_job' 'id=C')
assert_contains "and runs job C with Run now"           '"success":true' "$r"
assert_contains "  which records its Last run"          '20' "$(field C last_run)"
wait "$RUNNER"

section 'After the tick'
assert_contains "job A has its Last run"                '20' "$(field A last_run)"
assert_eq       "  and its status"                      'ok' "$(field A last_status)"
assert_contains "job C keeps the Last run Run now gave it" '20' "$(field C last_run)"
assert_eq       "job B is still switched off"           'False' "$(field B enabled)"
assert_eq       "  and did not run"                     'None' "$(field B last_run)"
assert_eq       "the model was called for A and C, not B" 'A C' "$(grep -v '?' "$LLM_DIR/calls" | tr '\n' ' ' | sed 's/ $//')"
assert_file_missing "no temp file is left behind"       "$(ls "$WIKI_SYS"/agent_jobs.json.tmp* 2>/dev/null | head -1)"

section 'A daily job runs once, not on every tick'
# Due: 00:00 today has passed and it has never run. The loop that burned a live wiki's tokens:
# a run whose Last run was not saved is due again on the next tick, every 2 minutes, all day.
printf '{"jobs":[%s]}' "$(job D true '{"type":"daily","time":"00:00"}')" > "$WIKI_SYS/agent_jobs.json"
: > "$LLM_DIR/calls"
(cd "$WIKI_APP" && php run_ai_agent_jobs.php > /dev/null 2>&1)
(cd "$WIKI_APP" && php run_ai_agent_jobs.php > "$WIKI_ROOT/tick2.log" 2>&1)
assert_eq       "two ticks, one run"                    '1' "$(grep -c . "$LLM_DIR/calls")"
assert_contains "  the second tick finds it not due"    "Skipping 'D' (not due)" "$(cat "$WIKI_ROOT/tick2.log")"

section 'A run that could not be recorded is not started'
printf '{"jobs":[%s]}' "$(job E true '{"type":"daily","time":"00:00"}')" > "$WIKI_SYS/agent_jobs.json"
chmod 444 "$WIKI_SYS/agent_jobs.json"
: > "$LLM_DIR/calls"
out=$(cd "$WIKI_APP" && php run_ai_agent_jobs.php 2>&1)
assert_contains "the runner says why, naming the file"  'agent_jobs.json is not writable by user' "$out"
assert_contains "  and what to do"                      'Run this script as the web-server user' "$out"
assert_eq       "  and runs nothing"                    '0' "$(grep -c . "$LLM_DIR/calls")"
chmod 644 "$WIKI_SYS/agent_jobs.json"
(cd "$WIKI_APP" && php run_ai_agent_jobs.php > /dev/null 2>&1)
assert_eq       "writable again, it runs (control)"     '1' "$(grep -c . "$LLM_DIR/calls")"
assert_contains "  and records it"                      '20' "$(field E last_run)"

printf '\n'
exit $(( ASSERT_FAIL > 0 ))
