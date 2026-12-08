#!/usr/bin/env bash
# Astucia Wiki — Copyright (C) 2026 Mads Rotwitt
# Free software under the GNU GPL v3 or later. See LICENSE for the full notice,
# or <https://www.gnu.org/licenses/>. Distributed WITHOUT ANY WARRANTY.
#
# "Pause all AI users" (US-0027). One administrator switch that stops every AI run:
#
#   admin-only, recorded, audited · a chat mention gets a notice · /aiJob and Run now are
#   refused · a hand-off-style start check and the job backstop refuse · an AI token is
#   refused on REST and per tool on MCP, an API account is not · a run in progress stops at
#   its next model call (inline and job) · queued one-off jobs stay queued and run on resume
#   · a scheduled job does not catch up on a time missed during the pause · a workflow AI
#   action is skipped · each AI user's own switch is untouched.
# Every refusal has a control beside it, run with the pause lifted.

set -uo pipefail
cd "$(dirname "$0")"
. lib/assert.sh
. lib/fixture.sh

fixture_start otp || exit 1
fixture_space Main

LLM_DIR=$WIKI_ROOT/llm; mkdir -p "$LLM_DIR"
printf '%s' "$WIKI_SYS/settings.json" > "$LLM_DIR/settings_path"
cat > "$LLM_DIR/router.php" <<'PHP'
<?php
$in = json_decode(file_get_contents('php://input'), true) ?: [];
$model = $in['model'] ?? '';
file_put_contents(__DIR__ . '/calls', $model . "\n", FILE_APPEND);
header('Content-Type: application/json');
// "pauser": an administrator pauses AI while this call is in flight, and the model asks
// for a tool — so the run has a next step for the pause to stop.
if ($model === 'pauser') {
    $f = file_get_contents(__DIR__ . '/settings_path');
    $s = json_decode((string)@file_get_contents($f), true) ?: [];
    $s['ai_pause'] = ['at' => date('c'), 'by' => 'Admin', 'by_uid' => 1];
    file_put_contents($f, json_encode($s));
    echo json_encode(['choices' => [['finish_reason' => 'tool_calls', 'message' => [
        'role' => 'assistant', 'content' => null,
        'tool_calls' => [['id' => 'c1', 'type' => 'function', 'function' => ['name' => 'wiki_list_pages', 'arguments' => '{}']]]]]]]);
    return true;
}
echo json_encode(['choices' => [['finish_reason' => 'stop', 'message' => ['role' => 'assistant', 'content' => 'Answered.']]]]);
return true;
PHP
LLM_PORT=$(python3 -c 'import socket;s=socket.socket();s.bind(("127.0.0.1",0));print(s.getsockname()[1]);s.close()')
( cd "$LLM_DIR" && exec php -S "127.0.0.1:$LLM_PORT" router.php ) > "$LLM_DIR/log" 2>&1 &
LLM_PID=$!
trap 'kill "$LLM_PID" 2>/dev/null; fixture_stop' EXIT
until curl -sf --max-time 2 -X POST "http://127.0.0.1:$LLM_PORT/" -d '{}' >/dev/null 2>&1; do sleep 0.1; done
: > "$LLM_DIR/calls"

printf '[{"id":"c1","name":"Stub","provider":"openai","api_url":"http://127.0.0.1:%s/v1/chat/completions","api_key":"k","extra_headers":[]}]' "$LLM_PORT" > "$WIKI_SYS/llm_connections.json"
ai() { printf '{"uid":%s,"name":"%s","role":"editor","is_ai":true%s,"ai_config":{"connection_id":"c1","model":"%s","max_tokens":200,"rest_api":true}}' "$1" "$2" "${4:-}" "$3"; }
fixture_users "{\"schema\":3,\"users\":[
 {\"uid\":1,\"name\":\"Admin\",\"role\":\"admin\",\"auth\":\"otp\",\"email\":\"admin@example.com\"},
 {\"uid\":2,\"name\":\"Eddie\",\"role\":\"editor\",\"auth\":\"otp\",\"email\":\"eddie@example.com\"},
 $(ai -11 Bot plain ',"service_token":"wk_ai_bot"'),
 $(ai -12 Pauser pauser),
 $(ai -13 Sleepy plain ',"disabled":true'),
 {\"uid\":-20,\"name\":\"Script\",\"role\":\"editor\",\"is_system\":true,\"service_token\":\"wk_sys_script\"}]}"
printf '%s\n' '{"audit_log":true}' > "$WIKI_SYS/settings.json"
ADMIN=$WIKI_ROOT/admin.jar; EDIT=$WIKI_ROOT/edit.jar
fixture_login "$ADMIN" "uid=1&name=Admin&role=admin&auth=otp"
fixture_login "$EDIT"  "uid=2&name=Eddie&role=editor&auth=otp"
get_as "$ADMIN" 'api.php?action=list_spaces' > /dev/null
fixture_page 'Main/Doc.md' '# Doc'
get_as "$ADMIN" 'api.php?action=indexfiles&space=Main' > /dev/null

pause()  { post_as "$ADMIN" 'api.php?action=admin_ai_pause' "paused=$1"; }
calls()  { local n; n=$(grep -c . "$LLM_DIR/calls" 2>/dev/null); echo "${n:-0}"; }
CHAT=$WIKI_PAGES/Main/T.chat
say() {
    printf '{"messages":[],"nextMessageId":1,"topic":"T"}' > "$CHAT"
    post_as "$EDIT" 'api.php?action=post_chat_message&space=Main' \
        "file=T.chat&text=$(python3 -c 'import urllib.parse,sys;print(urllib.parse.quote(sys.argv[1]))' "$1")" > /dev/null
}
last() { python3 -c 'import json,sys; m=json.load(open(sys.argv[1]))["messages"][-1]; print(json.dumps({k:m.get(k) for k in ("name","text","notice","notice_scope","pending")}, ensure_ascii=False))' "$CHAT"; }
job() {   # job <uid> — run_agent_job for that AI user, as the runner calls it
    (cd "$WIKI_APP" && php -r '
require_once "config.php"; require_once "indexer.php"; require_once "ai_core.php";
$users = json_decode(file_get_contents(WIKI_SYSTEM_DATA . "users.json"), true)["users"];
$ai = current(array_filter($users, fn($u) => ($u["uid"] ?? 0) == $argv[1]));
$sd = rtrim(PAGES_DIR, "/") . "/Main";
$r = run_agent_job(["id" => "t", "prompt" => "go", "space" => "Main"], $ai, new PageIndexer($sd), $sd);
echo $r["error"] ? "ERROR: " . $r["error"] . " LIMITED: " . json_encode($r["limited"] ?? null) : "REPLY: " . $r["reply"];' -- "$1" 2>&1)
}
rest() { curl -s -o /dev/null -w '%{http_code}' -H "Authorization: Bearer $1" "$WIKI_URL/api.php?action=list_spaces"; }
mcp_tool() { curl -s -X POST -H "Authorization: Bearer $1" -H 'Content-Type: application/json' \
    -d '{"jsonrpc":"2.0","id":1,"method":"tools/call","params":{"name":"wiki_list_pages","arguments":{}}}' "$WIKI_URL/mcp.php?space=Main"; }
qstate() { python3 -c 'import json,sys;j=[j for j in json.load(open(sys.argv[1]))["jobs"] if j["id"]==sys.argv[2]][0];print(j["state"])' "$WIKI_SYS/agent_jobs_queue.json" "$1"; }

section 'The switch'
assert_contains 'not paused to begin with'             '"paused":null' "$(get_as "$ADMIN" 'api.php?action=admin_ai_pause')"
assert_contains 'an editor cannot pause'               '"success":false' "$(post_as "$EDIT" 'api.php?action=admin_ai_pause' 'paused=1')"
assert_contains '  control: still not paused'          '"paused":null' "$(get_as "$ADMIN" 'api.php?action=admin_ai_pause')"
R=$(pause 1)
assert_contains 'an administrator pauses'              '"by":"Admin"' "$R"
assert_contains '  …with the time'                     '"at":"' "$R"
assert_contains '  …audited'                           '"detail":"paused"' "$(cat "$WIKI_ROOT"/logs/audit/*.log)"

section 'Nothing starts'
before=$(calls)
say '#Bot hello'
assert_eq 'a mention gets a notice, not a placeholder' \
  '{"name": "Bot", "text": "AI users are paused by an administrator. No AI run starts until an administrator resumes them.", "notice": "ai_limit", "notice_scope": "paused", "pending": null}' "$(last)"
printf '{"messages":[],"nextMessageId":1,"topic":"J"}' > "$WIKI_PAGES/Main/J.chat"
assert_contains '/aiJob is refused, saying why'         'paused by an administrator' \
  "$(post_as "$EDIT" 'api.php?action=queue_agent_job&space=Main' 'file=J.chat&ai_user=Bot&prompt=go')"
R=$(job -11)
assert_contains 'the job backstop refuses'              'ERROR: AI users are paused' "$R"
assert_contains '  …marked as not started'              'LIMITED: {"scope":"paused","limit":0,"used":0}' "$R"
assert_eq       'no model was called'                   "0" "$(( $(calls) - before ))"
printf '%s' '{"jobs":[{"id":"s1","name":"Nightly","enabled":true,"ai_user_uid":-11,"space":"Main","prompt":"x","schedule":{"type":"minutes","interval":5}}]}' \
    > "$WIKI_SYS/agent_jobs.json"
assert_contains 'Run now is refused'                    'paused by an administrator' "$(post_as "$ADMIN" 'api.php?action=admin_run_agent_job' 'id=s1')"

section 'Tokens'
assert_eq       "REST with an AI user's token is refused" "503" "$(rest wk_ai_bot)"
assert_contains '  …saying why'                         'paused by an administrator' \
  "$(curl -s -H 'Authorization: Bearer wk_ai_bot' "$WIKI_URL/api.php?action=list_spaces")"
assert_contains "MCP: an AI user's tool call is refused" 'AI users are paused' "$(mcp_tool wk_ai_bot)"
assert_eq       'an API account is not an AI user (REST)' "200" "$(rest wk_sys_script)"
assert_not_contains '  …nor on MCP'                     'AI users are paused' "$(mcp_tool wk_sys_script)"

section 'Lifting it'
R=$(pause 0)
assert_contains 'an administrator resumes'              '"paused":null' "$R"
assert_contains '  …audited'                            '"detail":"resumed"' "$(cat "$WIKI_ROOT"/logs/audit/*.log)"
say '#Bot hello'
assert_contains 'a mention is answered again'           '"text": "Answered."' "$(last)"
assert_eq       'REST works again'                      "200" "$(rest wk_ai_bot)"
assert_not_contains 'MCP works again'                   'AI users are paused' "$(mcp_tool wk_ai_bot)"
assert_contains 'the AI user that was switched off is still off' '"disabled":true' \
  "$(python3 -c 'import json,sys; print(json.dumps(next(u for u in json.load(open(sys.argv[1]))["users"] if u["uid"]==-13)).replace(" ",""))' "$WIKI_SYS/users.json")"
assert_not_contains '  …and the others still on'        '"disabled"' \
  "$(python3 -c 'import json,sys; print(json.dumps(next(u for u in json.load(open(sys.argv[1]))["users"] if u["uid"]==-11)))' "$WIKI_SYS/users.json")"

section 'A run in progress stops at its next step'
before=$(calls)
say '#Pauser go'
assert_contains 'inline: the reply says it was stopped'  'Stopped: AI users were paused' "$(last)"
assert_eq       '  …after one model call, not two'      "1" "$(( $(calls) - before ))"
pause 0 > /dev/null
before=$(calls)
R=$(job -12)
assert_contains 'a job is stopped too'                  'ERROR: Stopped: AI users were paused' "$R"
assert_contains '  …marked as stopped part-way'         '"stopped":true' "$R"
assert_eq       '  …after one model call'               "1" "$(( $(calls) - before ))"
pause 0 > /dev/null

section 'Queued jobs wait'
R=$(post_as "$EDIT" 'api.php?action=queue_agent_job&space=Main' 'file=J.chat&ai_user=Bot&prompt=go')
JID=$(printf '%s' "$R" | python3 -c 'import json,sys;print(json.load(sys.stdin).get("job_id",""))')
assert_contains 'a job is queued (control)'             '"success":true' "$R"
echo '{"jobs":[]}' > "$WIKI_SYS/agent_jobs.json"
pause 1 > /dev/null
before=$(calls)
out=$(cd "$WIKI_APP" && php run_ai_agent_jobs.php 2>&1)
assert_contains 'the runner leaves the queue alone'     'AI users are paused; leaving the one-off queue' "$out"
assert_eq       '  …the job is still queued'            "queued" "$(qstate "$JID")"
assert_eq       '  …and no model was called'            "0" "$(( $(calls) - before ))"
pause 0 > /dev/null
(cd "$WIKI_APP" && php run_ai_agent_jobs.php > /dev/null 2>&1)
assert_eq       'resumed, the runner runs it'           "ok" "$(qstate "$JID")"
assert_contains '  …and the answer reaches the thread'  'Answered.' "$(cat "$WIKI_PAGES/Main/J.chat")"

section 'Scheduled jobs do not catch up'
# A daily job due at 00:00 that has not run today is due now (control) — until a pause is
# lifted after that time, which raises its floor like switching the job back on does.
SCHED='{"jobs":[{"id":"d1","name":"Daily","enabled":true,"ai_user_uid":-11,"space":"Main","prompt":"x","since":"2001-01-01T00:00:00+00:00","schedule":{"type":"daily","time":"00:00"}}]}'
printf '%s' "$SCHED" > "$WIKI_SYS/agent_jobs.json"
# The resumes above stamped ai_resumed_at after midnight; start this section without one.
python3 -c 'import json,sys; p=sys.argv[1]; s=json.load(open(p)); s.pop("ai_resumed_at",None); json.dump(s,open(p,"w"))' "$WIKI_SYS/settings.json"
due=$(cd "$WIKI_APP" && php -r 'require "config.php"; require_once "schedule.php";
$j = json_decode(file_get_contents(WIKI_SYSTEM_DATA . "agent_jobs.json"), true)["jobs"][0];
echo schedule_job_is_due($j, time()) ? "due" : "not due";')
assert_eq       'the daily job is due (control)'        "due" "$due"
pause 1 > /dev/null
out=$(cd "$WIKI_APP" && php run_ai_agent_jobs.php 2>&1)
assert_contains 'while paused it is skipped'            "Skipping job 'Daily': AI users are paused" "$out"
pause 0 > /dev/null
out=$(cd "$WIKI_APP" && php run_ai_agent_jobs.php 2>&1)
assert_contains 'resumed, the missed time is not run'   "Skipping 'Daily' (not due)" "$out"

section 'A workflow AI action is skipped, not failed'
WF=$(post_as "$ADMIN" 'api.php?action=admin_save_workflow' "workflow=$(python3 -c 'import urllib.parse;print(urllib.parse.quote("""{"name":"Review","enabled":true,"space":"Main","debounce":0,"trigger":{"types":["page_updated"]},"actions":[{"type":"ai","ai_uid":-11,"prompt":"review"}]}"""))')" \
    | python3 -c 'import json,sys;print(json.load(sys.stdin)["workflow"]["id"])')
pause 1 > /dev/null
curl -s -b "$EDIT" -X POST --data-binary 'edited' "$WIKI_URL/api.php?action=save&space=Main&file=Doc.md" > /dev/null
(cd "$WIKI_APP" && php run_ai_agent_jobs.php > /dev/null 2>&1)
st=$(python3 -c 'import json,sys
runs=[r for r in json.load(open(sys.argv[1]))["runs"] if r["workflow_id"]==sys.argv[2] and r.get("finished_at")]
r=runs[-1]; print(r["state"], (r.get("results") or [{}])[0].get("detail") or r.get("error"))' "$WIKI_SYS/workflow_queue.json" "$WF")
assert_contains 'the run is skipped'                    'skipped' "$st"
assert_contains '  …saying why'                         'paused by an administrator' "$st"
pause 0 > /dev/null

printf '\n'
exit $(( ASSERT_FAIL > 0 ))
