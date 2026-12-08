#!/usr/bin/env bash
# Astucia Wiki — Copyright (C) 2026 Mads Rotwitt
# Free software under the GNU GPL v3 or later. See LICENSE for the full notice,
# or <https://www.gnu.org/licenses/>. Distributed WITHOUT ANY WARRANTY.
#
# Cancelling a request to an AI user takes it back (cancel_pending_chat_message,
# page_chat.php): the person's message and the placeholder leave the thread and the text
# comes back for the composer. And the run really stops — before this, a cancelled inline
# run went on calling the model and posted its answer as a new message when it finished.
#
# An inline run happens inside the post request under `php -S`, so the server is given
# workers and the post runs in the background while the test cancels it.

set -uo pipefail
cd "$(dirname "$0")"
. lib/assert.sh
. lib/fixture.sh

export PHP_CLI_SERVER_WORKERS=4
fixture_start otp || exit 1
trap fixture_stop EXIT
fixture_space Main

# The stub LLM: a slow first call that asks for a tool, then the answer. A run that is
# not stopped makes the second call and posts "Answered.".
LLM_DIR=$WIKI_ROOT/llm; mkdir -p "$LLM_DIR"
cat > "$LLM_DIR/router.php" <<'PHP'
<?php
$n = count(@file(__DIR__ . '/calls') ?: []) + 1;
file_put_contents(__DIR__ . '/calls', "call\n", FILE_APPEND);
header('Content-Type: application/json');
if ($n % 2 === 1) {
    sleep(3);
    echo json_encode(['choices' => [['finish_reason' => 'tool_calls', 'message' => [
        'role' => 'assistant', 'content' => null,
        'tool_calls' => [['id' => 'c1', 'type' => 'function',
                          'function' => ['name' => 'wiki_list_pages', 'arguments' => '{}']]]]]]]);
} else {
    echo json_encode(['choices' => [['finish_reason' => 'stop',
        'message' => ['role' => 'assistant', 'content' => 'Answered.']]]]);
}
return true;
PHP
LLM_PORT=$(python3 -c 'import socket;s=socket.socket();s.bind(("127.0.0.1",0));print(s.getsockname()[1]);s.close()')
( cd "$LLM_DIR" && PHP_CLI_SERVER_WORKERS=4 exec php -S "127.0.0.1:$LLM_PORT" router.php ) > "$LLM_DIR/log" 2>&1 &
LLM_PID=$!
trap 'kill "$LLM_PID" 2>/dev/null; fixture_stop' EXIT
until curl -sf --max-time 2 -X POST "http://127.0.0.1:$LLM_PORT/" -d x >/dev/null 2>&1; do sleep 0.1; done
: > "$LLM_DIR/calls"

CFG="\"ai_config\":{\"provider\":\"openai\",\"api_url\":\"http://127.0.0.1:$LLM_PORT/v1/chat/completions\",\"api_key\":\"k\",\"model\":\"m\"}"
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

calls() { local n; n=$(grep -c . "$LLM_DIR/calls" 2>/dev/null); echo "${n:-0}"; }
texts() { python3 -c 'import json,sys
print(" | ".join((m.get("text") or ("<pending>" if m.get("pending") else "<empty>")) for m in json.load(open(sys.argv[1]))["messages"]))' "$WIKI_PAGES/Main/$1"; }
# ask <chat> <ref> — Eddie asks the Bot, in the background (the run holds the request)
ask() {
    printf '{"messages":[{"id":1,"uid":3,"name":"Olga","text":"hello all","timestamp":"2026-01-01T00:00:00+00:00"}],"nextMessageId":2,"topic":"T"}' > "$WIKI_PAGES/Main/$1"
    : > "$LLM_DIR/calls"
    post_as "$EDIT" 'api.php?action=post_chat_message&space=Main' "file=$1&text=%23Bot+what+is+new&client_ref=$2" > "$WIKI_ROOT/post-$1.out" &
    ASK_PID=$!
    # Wait until the run is inside its first (slow) model call.
    for _ in $(seq 1 50); do [ "$(calls)" -ge 1 ] && break; sleep 0.1; done
}
json() { python3 -c 'import json,sys; d=json.loads(sys.argv[1]); print(eval(sys.argv[2]))' "$1" "$2" 2>/dev/null; }

section 'control: an uncancelled request is answered'
ask A.chat ref-aaaaaaaaaa
wait "$ASK_PID"
assert_contains "the answer is in the thread" 'Answered.' "$(texts A.chat)"
assert_eq       "two model calls"             "2"         "$(calls)"

section 'the asker cancels by the reference sent with the message'
ask B.chat ref-bbbbbbbbbb
r=$(post_as "$EDIT" 'api.php?action=cancel_pending_chat_message&space=Main' 'file=B.chat&ref=ref-bbbbbbbbbb')
assert_eq       "the text comes back"          "#Bot what is new" "$(json "$r" 'd["restore_text"]')"
assert_eq       "the thread is as before the question" "hello all" "$(texts B.chat)"
wait "$ASK_PID"
assert_eq       "the run stopped: one model call, not two" "1" "$(calls)"
assert_eq       "and posted nothing afterwards" "hello all"   "$(texts B.chat)"
assert_file_missing "its cancel marker is cleaned up" "$WIKI_PAGES/Main/B.chat.ai-cancel.3"
assert_file_missing "its status file too"            "$WIKI_PAGES/Main/B.chat.ai-status.3"

section 'someone else may not; an administrator may, but takes nothing back'
ask C.chat ref-cccccccccc
r=$(post_as "$OTHER" 'api.php?action=cancel_pending_chat_message&space=Main' 'file=C.chat&id=3')
assert_contains "another editor is refused"    'Only the person who asked' "$r"
r=$(post_as "$ADMIN" 'api.php?action=cancel_pending_chat_message&space=Main' 'file=C.chat&id=3')
assert_eq       "the administrator gets no text"  "None"  "$(json "$r" 'd["restore_text"]')"
wait "$ASK_PID"
assert_eq       "Eddie's message stays, with the notice — and no late answer" \
                "hello all | #Bot what is new | ⚠️ Request cancelled." "$(texts C.chat)"
assert_eq       "the run stopped there too"     "1" "$(calls)"

section 'nothing to cancel'
r=$(post_as "$EDIT" 'api.php?action=cancel_pending_chat_message&space=Main' 'file=A.chat&ref=ref-aaaaaaaaaa')
assert_contains "an answered request is not pending" 'No pending message' "$r"

section '/aiJob shows what was typed, and its cancel takes it back'
printf '{"messages":[{"id":1,"uid":3,"name":"Olga","text":"earlier words","timestamp":"2026-01-01T00:00:00+00:00"}],"nextMessageId":2,"topic":"T"}' > "$WIKI_PAGES/Main/J.chat"
printf '{"last_run":"%s","interval":2}' "$(date -Iseconds)" > "$WIKI_SYS/agent_jobs_heartbeat.json"
post_as "$EDIT" 'api.php?action=queue_agent_job&space=Main' 'file=J.chat&ai_user=Bot&prompt=sum+it+up' > /dev/null
assert_eq       "the thread shows the request, not the transcript" \
                "earlier words | /aiJob #Bot sum it up | <pending>" "$(texts J.chat)"
assert_contains "the job itself still gets the transcript" 'Earlier in this chat thread' "$(cat "$WIKI_SYS/agent_jobs_queue.json")"
r=$(post_as "$EDIT" 'api.php?action=cancel_agent_job&space=Main' 'file=J.chat&id=3')
assert_eq       "the text comes back"           "/aiJob #Bot sum it up" "$(json "$r" 'd["restore_text"]')"
assert_eq       "the thread is as before"       "earlier words" "$(texts J.chat)"

printf '\n'
exit $(( ASSERT_FAIL > 0 ))
