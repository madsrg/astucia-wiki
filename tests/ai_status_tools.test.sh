#!/usr/bin/env bash
# Astucia Wiki — Copyright (C) 2026 Mads Rotwitt
# Free software under the GNU GPL v3 or later. See LICENSE for the full notice,
# or <https://www.gnu.org/licenses/>. Distributed WITHOUT ANY WARRANTY.
#
# wiki_ai_usage and wiki_ai_jobs — what /aiTokenUsage and the jobs list show, as tools, so an
# AI user can write a scheduled report. Over MCP with real tokens: the report's numbers, the
# day range, the jobs with their last and next run, the queue counts and the runner; editors
# only; jobs only from the Spaces the AI user may reach; never a prompt.

set -uo pipefail
cd "$(dirname "$0")"
. lib/assert.sh
. lib/fixture.sh

fixture_start otp || exit 1
trap fixture_stop EXIT
fixture_space Alpha
fixture_space Bravo
fixture_users '{"schema":3,"users":[
 {"uid":1,"name":"Admin","role":"admin","auth":"otp","email":"admin@example.com"},
 {"uid":-11,"name":"Reporter","role":"editor","is_ai":true,"service_token":"wk_ai_rep","ai_config":{"daily_token_limit":5000}},
 {"uid":-12,"name":"Scoped","role":"editor","is_ai":true,"service_token":"wk_ai_scoped","spaces":["Alpha"],"ai_config":{}},
 {"uid":-13,"name":"Looker","role":"reader","is_ai":true,"service_token":"wk_ai_look","ai_config":{}}]}'
printf '{"ai_daily_token_limit":100000}' > "$WIKI_SYS/settings.json"
TODAY=$(date +%F); YDAY=$(date -d yesterday +%F)
printf '{"days":{"%s":{"-11":{"in":1000,"out":234,"calls":3}},"%s":{"-11":{"in":400,"out":100,"calls":1},"-12":{"in":50,"out":50,"calls":1}}},"notified":{}}' \
    "$YDAY" "$TODAY" > "$WIKI_SYS/ai_usage.json"
printf '{"jobs":[
 {"id":"j1","name":"Weekly report","enabled":true,"ai_user_uid":-11,"space":"Alpha","prompt":"SECRET-PROMPT-ALPHA","schedule":{"type":"daily","time":"07:00"},"last_run":"2026-11-30T07:00:00+00:00","last_status":"ok"},
 {"id":"j2","name":"Bravo digest","enabled":false,"ai_user_uid":-11,"space":"Bravo","prompt":"SECRET-PROMPT-BRAVO","schedule":{"type":"daily","time":"08:00"}}]}' > "$WIKI_SYS/agent_jobs.json"
printf '{"jobs":[{"id":"q1","state":"queued","prompt":"QUEUED-SECRET"},{"id":"q2","state":"error","finished_at":"%s"},{"id":"q3","state":"ok","finished_at":"2001-01-01T00:00:00+00:00"}]}' "$(date -Iseconds)" > "$WIKI_SYS/agent_jobs_queue.json"
printf '{"last_run":"%s"}' "$(date -Iseconds)" > "$WIKI_SYS/agent_jobs_heartbeat.json"
curl -s -H 'Authorization: Bearer wk_ai_rep' "$WIKI_URL/api.php?action=list_spaces" > /dev/null

call() {  # call <token> <tool> [args-json] → the tool's text
    curl -s -X POST -H "Authorization: Bearer $1" -H 'Content-Type: application/json' \
        -d "{\"jsonrpc\":\"2.0\",\"id\":1,\"method\":\"tools/call\",\"params\":{\"name\":\"$2\",\"arguments\":${3:-{\}}}}" \
        "$WIKI_URL/mcp.php?space=Alpha" | python3 -c 'import json,sys; r=json.load(sys.stdin); print("".join(c.get("text","") for c in r.get("result",{}).get("content",[])) or json.dumps(r.get("error")))'
}
q() { python3 -c 'import json,sys; d=json.loads(sys.argv[1]); v=eval(sys.argv[2]); print(" ".join(map(str, v)) if isinstance(v, tuple) else v)' "$1" "$2"; }

section 'Offered'
names=$(curl -s -X POST -H 'Authorization: Bearer wk_ai_rep' -H 'Content-Type: application/json' -d '{"jsonrpc":"2.0","id":1,"method":"tools/list"}' "$WIKI_URL/mcp.php?space=Alpha")
assert_contains "wiki_ai_usage is listed"   '"wiki_ai_usage"' "$names"
assert_contains "wiki_ai_jobs is listed"    '"wiki_ai_jobs"' "$names"

section 'wiki_ai_usage'
U=$(call wk_ai_rep wiki_ai_usage)
assert_eq "seven days, today last"                    "7 $TODAY" "$(q "$U" 'len(d["dates"]), d["dates"][-1]')"
assert_eq "Reporter: yesterday 1234, today 500, total 1734, its limit" "[0, 0, 0, 0, 0, 1234, 500] 1734 5000" \
  "$(q "$U" '[r for r in d["ai_users"] if r["name"]=="Reporter"][0]["tokens_per_day"], [r for r in d["ai_users"] if r["name"]=="Reporter"][0]["total"], [r for r in d["ai_users"] if r["name"]=="Reporter"][0]["daily_limit"]')"
assert_eq "today: 600 of the wiki-wide 100000"        '600 100000' "$(q "$U" 'd["today"]["used"], d["today"]["wiki_limit"]')"
assert_eq "not paused"                                'False' "$(q "$U" 'd["paused"]')"
assert_eq "days=3 gives three"                        '3' "$(q "$(call wk_ai_rep wiki_ai_usage '{"days":3}')" 'len(d["dates"])')"
assert_eq "days=99 is capped at 31"                   '31' "$(q "$(call wk_ai_rep wiki_ai_usage '{"days":99}')" 'len(d["dates"])')"

section 'wiki_ai_jobs'
J=$(call wk_ai_rep wiki_ai_jobs)
assert_eq "both jobs, with AI user, last run and status" "Weekly report Reporter 2026-11-30T07:00:00+00:00 ok" \
  "$(q "$J" 'd["scheduled_jobs"][0]["name"], d["scheduled_jobs"][0]["ai_user"], d["scheduled_jobs"][0]["last_run"], d["scheduled_jobs"][0]["last_status"]')"
assert_contains "the enabled one has a next run"      '07:00:00' "$(q "$J" 'd["scheduled_jobs"][0]["next_run"]')"
assert_eq "the switched-off one has none"             'Bravo digest False None' "$(q "$J" 'd["scheduled_jobs"][1]["name"], d["scheduled_jobs"][1]["enabled"], d["scheduled_jobs"][1]["next_run"]')"
assert_eq "the queue as counts (an old finish is not counted)" "{'waiting': 1, 'running': 0, 'finished_24h': 0, 'failed_24h': 1}" "$(q "$J" 'd["one_off_queue"]')"
assert_eq "the runner is alive"                       'False' "$(q "$J" 'd["runner"]["stalled"]')"
assert_not_contains "no prompt, scheduled or queued"  'SECRET' "$J"

section 'Limits'
S=$(call wk_ai_scoped wiki_ai_jobs)
assert_eq "an AI user limited to Alpha sees only Alpha's job" "['Weekly report']" "$(q "$S" '[j["name"] for j in d["scheduled_jobs"]]')"
assert_contains "a reader AI user is refused usage"   'only available to AI users with the editor role' "$(call wk_ai_look wiki_ai_usage)"
assert_contains "  and jobs"                          'only available to AI users with the editor role' "$(call wk_ai_look wiki_ai_jobs)"

printf '\n'
exit $(( ASSERT_FAIL > 0 ))
