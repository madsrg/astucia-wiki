#!/usr/bin/env bash
# Astucia Wiki — Copyright (C) 2026 Mads Rotwitt
# Free software under the GNU GPL v3 or later. See LICENSE for the full notice,
# or <https://www.gnu.org/licenses/>. Distributed WITHOUT ANY WARRANTY.
#
# AI token usage and daily limits (ai_usage.php). Every LLM call adds input + output tokens
# to the AI user's count for today; a wiki-wide and a per-AI-user daily limit stop a run
# from *starting* — a run that has started finishes (decided 2026-11-25). Driven against a
# stand-in LLM that reports 100 input + 50 output tokens per call:
#
#   recording on the inline chat path and the job path · a run that crosses its limit
#   finishes · the next start is refused, in each route's own way (a chat notice, a refused
#   /aiJob, a job error, a skipped workflow action) · the wiki-wide limit · the admin
#   settings and the per-AI field · /aiTokenUsage's data and who may see it · one
#   notification record per limit per day.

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
file_put_contents(__DIR__ . '/calls', ($in['model'] ?? '') . "\n", FILE_APPEND);
header('Content-Type: application/json');
// "twostep": a tool call first, then the answer — so one run makes two calls.
$n = substr_count((string)@file_get_contents(__DIR__ . '/calls'), "twostep\n");
$usage = ['prompt_tokens' => 100, 'completion_tokens' => 50];
if (($in['model'] ?? '') === 'twostep' && $n % 2 === 1) {
    echo json_encode(['usage' => $usage, 'choices' => [['finish_reason' => 'tool_calls', 'message' => [
        'role' => 'assistant', 'content' => null,
        'tool_calls' => [['id' => 'c1', 'type' => 'function', 'function' => ['name' => 'wiki_list_pages', 'arguments' => '{}']]]]]]]);
} else {
    echo json_encode(['usage' => $usage, 'choices' => [['finish_reason' => 'stop', 'message' => ['role' => 'assistant', 'content' => 'Done.']]]]);
}
return true;
PHP
LLM_PORT=$(python3 -c 'import socket;s=socket.socket();s.bind(("127.0.0.1",0));print(s.getsockname()[1]);s.close()')
( cd "$LLM_DIR" && exec php -S "127.0.0.1:$LLM_PORT" router.php ) > "$LLM_DIR/log" 2>&1 &
LLM_PID=$!
trap 'kill "$LLM_PID" 2>/dev/null; fixture_stop' EXIT
until curl -sf --max-time 2 -X POST "http://127.0.0.1:$LLM_PORT/" -d '{}' >/dev/null 2>&1; do sleep 0.1; done
: > "$LLM_DIR/calls"

printf '[{"id":"c1","name":"Stub","provider":"openai","api_url":"http://127.0.0.1:%s/v1/chat/completions","api_key":"k","extra_headers":[]}]' "$LLM_PORT" > "$WIKI_SYS/llm_connections.json"
ai() { printf '{"uid":%s,"name":"%s","role":"editor","is_ai":true,"ai_config":{"connection_id":"c1","model":"%s","max_tokens":200%s}}' "$1" "$2" "$3" "${4:-}"; }
users() { fixture_users "{\"schema\":3,\"users\":[
 {\"uid\":1,\"name\":\"Admin\",\"role\":\"admin\",\"auth\":\"otp\",\"email\":\"admin@example.com\"},
 {\"uid\":2,\"name\":\"Eddie\",\"role\":\"editor\",\"auth\":\"otp\",\"email\":\"eddie@example.com\"},
 {\"uid\":3,\"name\":\"Rita\",\"role\":\"reader\",\"auth\":\"otp\",\"email\":\"rita@example.com\"},
 $(ai -11 Alpha plain),
 $(ai -12 Capped twostep "$1"),
 $(ai -13 Beta plain)]}"; }
users ',"daily_token_limit":200'
ADMIN=$WIKI_ROOT/admin.jar; EDIT=$WIKI_ROOT/edit.jar; READ=$WIKI_ROOT/read.jar
fixture_login "$ADMIN" "uid=1&name=Admin&role=admin&auth=otp"
fixture_login "$EDIT"  "uid=2&name=Eddie&role=editor&auth=otp"
fixture_login "$READ"  "uid=3&name=Rita&role=reader&auth=otp"
get_as "$ADMIN" 'api.php?action=list_spaces' > /dev/null

CHAT=$WIKI_PAGES/Main/T.chat
say() {   # say <text> — Eddie posts in a fresh thread; inline replies are in the file on return
    printf '{"messages":[],"nextMessageId":1,"topic":"T"}' > "$CHAT"
    post_as "$EDIT" 'api.php?action=post_chat_message&space=Main' \
        "file=T.chat&text=$(python3 -c 'import urllib.parse,sys;print(urllib.parse.quote(sys.argv[1]))' "$1")"
}
last() { python3 -c 'import json,sys; m=json.load(open(sys.argv[1]))["messages"][-1]; print(json.dumps({k:m.get(k) for k in ("name","text","notice","notice_scope","pending")}, ensure_ascii=False))' "$CHAT"; }
used() { python3 -c '
import json,sys,datetime
d=json.load(open(sys.argv[1]))["days"].get(datetime.date.today().isoformat(),{})
r=d.get(sys.argv[2],{}); print(r.get("in",0), r.get("out",0), r.get("calls",0))' "$WIKI_SYS/ai_usage.json" "$1"; }
job() {   # job <uid> — run_agent_job for that AI user, as the runner calls it
    (cd "$WIKI_APP" && php -r '
require_once "config.php"; require_once "indexer.php"; require_once "ai_core.php";
$users = json_decode(file_get_contents(WIKI_SYSTEM_DATA . "users.json"), true)["users"];
$ai = current(array_filter($users, fn($u) => ($u["uid"] ?? 0) == $argv[1]));
$sd = rtrim(PAGES_DIR, "/") . "/Main";
$r = run_agent_job(["id" => "t", "prompt" => "go", "space" => "Main"], $ai, new PageIndexer($sd), $sd);
echo $r["error"] ? "ERROR: " . $r["error"] : "REPLY: " . $r["reply"];' -- "$1" 2>&1)
}

section 'Usage is recorded'
say '#Alpha hello' > /dev/null
assert_contains 'the inline reply ran'                '"text": "Done."' "$(last)"
assert_eq 'one call, its input and output'            '100 50 1' "$(used -11)"
R=$(job -11)
assert_contains 'a job runs'                          'REPLY: Done.' "$R"
assert_eq '  and adds to the same day'                '200 100 2' "$(used -11)"

section 'A run that has started finishes'
# Capped has a limit of 200 and its runs take two calls of 150 tokens: the first run starts
# at 0, crosses the limit on its first call, and still makes its second.
R=$(job -12)
assert_contains 'the run that crossed its limit finished' 'REPLY: Done.' "$R"
assert_eq '  both calls counted (300 > 200)'          '200 100 2' "$(used -12)"
R=$(job -12)
assert_contains 'the next start is refused'           'ERROR: AI User Capped has reached its daily token limit (300 of 200 tokens)' "$R"
assert_eq '  without calling the LLM'                 '200 100 2' "$(used -12)"

section 'Each start route says so'
R=$(say '#Capped are you there?')
assert_eq 'a mention gets a notice, not a placeholder' \
  '{"name": "Capped", "text": "AI User Capped has reached its daily token limit (300 of 200 tokens). It can run again tomorrow, or when an administrator raises the limit.", "notice": "ai_limit", "notice_scope": "user", "pending": null}' "$(last)"
R=$(post_as "$EDIT" 'api.php?action=queue_agent_job&space=Main' 'file=T.chat&ai_user=Capped&prompt=go')
assert_contains '/aiJob is refused with the reason'   'has reached its daily token limit' "$R"
assert_eq '  and nothing is queued'                   '0' "$(python3 -c 'import json,sys;print(len(json.load(open(sys.argv[1])).get("jobs",[])))' "$WIKI_SYS/agent_jobs_queue.json" 2>/dev/null || echo 0)"
say '#Beta hello' > /dev/null
assert_contains 'another AI user is not affected'     '"text": "Done."' "$(last)"
R=$(cd "$WIKI_APP" && php -r '
require_once "config.php"; require_once "workflow_runner.php";
$users = json_decode(file_get_contents(WIKI_SYSTEM_DATA . "users.json"), true)["users"];
$ai = current(array_filter($users, fn($u) => ($u["uid"] ?? 0) == -12));
echo json_encode(wiki_ai_limit_block($ai));')
assert_eq 'the block names the scope'                 '{"scope":"user","limit":200,"used":300}' "$R"

section 'The wiki-wide limit'
R=$(post_as "$ADMIN" 'api.php?action=admin_ai_usage_settings' 'limit=1000')
assert_contains 'an admin sets it'                    '"limit":1000' "$R"
assert_contains '  and sees today'"'"'s total'        '"used_today":' "$R"
R=$(post_as "$EDIT" 'api.php?action=admin_ai_usage_settings' 'limit=0')
assert_contains 'an editor cannot'                    '"success":false' "$R"
assert_contains '  control: still 1000'               '"limit":1000' "$(get_as "$ADMIN" 'api.php?action=admin_ai_usage_settings')"
# Today so far: Alpha 300, Capped 300, Beta 150 = 750. Two more Beta replies cross 1000.
say '#Beta one' > /dev/null; say '#Beta two' > /dev/null
say '#Alpha and now?' > /dev/null
assert_eq 'over the wiki limit, every AI user is stopped' 'ai_limit wiki' \
  "$(python3 -c 'import json,sys; m=json.load(open(sys.argv[1]))["messages"][-1]; print(m.get("notice"), m.get("notice_scope"))' "$CHAT")"
assert_contains '  with the wiki-wide wording'        'The wiki has reached its daily AI token limit' "$(last)"
assert_eq 'one notification record per limit per day' '["user:-12", "wiki"]' \
  "$(python3 -c 'import json,sys,datetime; print(json.dumps(sorted(json.load(open(sys.argv[1]))["notified"][datetime.date.today().isoformat()])))' "$WIKI_SYS/ai_usage.json")"
post_as "$ADMIN" 'api.php?action=admin_ai_usage_settings' 'limit=0' > /dev/null
say '#Alpha back?' > /dev/null
assert_contains 'removing the limit lets it run again' '"text": "Done."' "$(last)"

section 'The per-AI-user limit on the form'
R=$(get_as "$ADMIN" 'api.php?action=admin_get_ai_users')
assert_contains 'the list shows usage today'          '"usage_today":' "$R"
post_as "$ADMIN" 'api.php?action=admin_save_ai_user' \
  'uid=-13&name=Beta&role=editor&ai_config=%7B%22connection_id%22%3A%22c1%22%2C%22model%22%3A%22plain%22%2C%22daily_token_limit%22%3A5000%7D' > /dev/null
assert_eq 'saved on the AI user'                      '5000' \
  "$(python3 -c 'import json,sys; print(next(u for u in json.load(open(sys.argv[1]))["users"] if u["uid"]==-13)["ai_config"].get("daily_token_limit"))' "$WIKI_SYS/users.json")"
post_as "$ADMIN" 'api.php?action=admin_save_ai_user' \
  'uid=-13&name=Beta&role=editor&ai_config=%7B%22connection_id%22%3A%22c1%22%2C%22model%22%3A%22plain%22%2C%22daily_token_limit%22%3A-7%7D' > /dev/null
assert_eq 'a negative limit is no limit'              '0' \
  "$(python3 -c 'import json,sys; print(next(u for u in json.load(open(sys.argv[1]))["users"] if u["uid"]==-13)["ai_config"].get("daily_token_limit"))' "$WIKI_SYS/users.json")"

section '/aiTokenUsage'
R=$(get_as "$EDIT" 'api.php?action=ai_token_usage')
assert_contains 'an editor gets the report'           '"success":true' "$R"
rep() { python3 -c '
import json,sys
d=json.loads(sys.argv[1])["data"]
rows={r["name"]:r for r in d["rows"]}
print(len(d["dates"]), d["dates"][-1], rows["Capped"]["days"][-1], rows["Capped"]["limit"], rows["Alpha"]["days"][:6], d["totals"][-1]==sum(r["days"][-1] for r in d["rows"]), d["wiki_limit"])' "$R"; }
assert_eq 'seven days, today last; usage, limits and totals' \
  "7 $(date +%F) 300 200 [0, 0, 0, 0, 0, 0] True 0" "$(rep)"
R=$(get_as "$ADMIN" 'api.php?action=ai_token_usage')
assert_contains 'an admin too'                        '"success":true' "$R"
R=$(get_as "$READ" 'api.php?action=ai_token_usage')
assert_contains 'a reader is refused'                 'Only editors and administrators' "$R"

section 'Older days are dropped'
python3 - "$WIKI_SYS/ai_usage.json" <<'PY'
import json,sys
p=sys.argv[1]; d=json.load(open(p)); d["days"]["2001-01-01"]={"-11":{"in":1,"out":1,"calls":1}}; json.dump(d,open(p,"w"))
PY
say '#Alpha again' > /dev/null
assert_eq 'a day older than 31 days is gone after the next write' 'gone' \
  "$(python3 -c 'import json,sys; print("kept" if "2001-01-01" in json.load(open(sys.argv[1]))["days"] else "gone")' "$WIKI_SYS/ai_usage.json")"

printf '\n'
exit $(( ASSERT_FAIL > 0 ))
