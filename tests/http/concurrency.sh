#!/usr/bin/env bash
# Spec: topic-storage (concurrency-safe persistence). Fires N parallel publishes
# at one topic and N at distinct topics; every message must survive.
source "$(dirname "$0")/lib.sh"
N="${CONCURRENCY:-20}"
T="conc-$RUN_ID"

for i in $(seq 1 "$N"); do
  curl -s -o "$_TMP/r$i" -w '%{http_code}' -X POST "${AUTH[@]}" -H "X-Priority: high" -d "msg-$i" "$BASE_URL/$T" > "$_TMP/s$i" &
done
wait
OK=0; for i in $(seq 1 "$N"); do [ "$(cat "$_TMP/s$i")" = 200 ] && OK=$((OK + 1)); done
[ "$OK" = "$N" ] && pass "$N parallel publishes to one topic all returned 200" || die "only $OK/$N publishes returned 200"
req GET "/$T/json?poll=1" "${AUTH[@]}"
[ "$(ndjson_count)" = "$N" ] && pass "all $N messages stored" || die "expected $N messages, got $(ndjson_count)"
expect_json -s '[.[].message] | unique | length' "$N" "no duplicate or lost bodies"

for i in 1 2 3 4 5; do curl -s -o /dev/null -X POST "${AUTH[@]}" -d "x" "$BASE_URL/$T-$i" & done
wait
req GET "/api/topics" "${AUTH[@]}"
expect_json "[.topics[].topic | select(startswith(\"$T-\"))] | length" 5 "parallel publishes to distinct topics all listed"

cleanup_topic "$T"; for i in 1 2 3 4 5; do cleanup_topic "$T-$i"; done
done_suite
