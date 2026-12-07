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

# Publish/delete churn on one topic: deletes remove the lock file while other
# writers wait on it, so they must retry onto the new one (harden-abuse-limits).
C="$T-churn"
for i in $(seq 1 "$N"); do
  curl -s -o /dev/null -w '%{http_code}\n' -X POST "${AUTH[@]}" -d "churn-$i" "$BASE_URL/$C" >> "$_TMP/churn-pub" &
  curl -s -o /dev/null -w '%{http_code}\n' -X DELETE "${AUTH[@]}" "$BASE_URL/$C" >> "$_TMP/churn-del" &
done
wait
grep -qv '^200$' "$_TMP/churn-pub" && die "publish failed during churn: $(sort "$_TMP/churn-pub" | uniq -c | tr '\n' ' ')" || pass "$N publishes interleaved with $N deletes all returned 200"
grep -qvE '^(200|404)$' "$_TMP/churn-del" && die "delete failed during churn: $(sort "$_TMP/churn-del" | uniq -c | tr '\n' ' ')" || pass "deletes during churn returned 200 or 404"
publish "$C" "after-churn" >/dev/null
req GET "/$C/json?poll=1" "${AUTH[@]}"
expect_status 200 "topic readable after churn"
expect_json -s '.[-1].message' '"after-churn"' "last message intact after churn"

cleanup_topic "$T"; for i in 1 2 3 4 5; do cleanup_topic "$T-$i"; done; cleanup_topic "$C"
done_suite
