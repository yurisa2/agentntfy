#!/usr/bin/env bash
# Spec: messaging-api (multi-topic, durations, limit, sender/reply/data, sequence,
# idempotency), agent-coordination (claims, state, presence), topic-access (admin-
# issued token scope) and api-docs (llms.txt). Works on open and private servers.
source "$(dirname "$0")/lib.sh"
A="coord-a-$RUN_ID"
B="coord-b-$RUN_ID"
J="application/json"

echo "-- messaging extras"
publish "$A" "a1" >/dev/null
publish "$B" "b1" >/dev/null
publish "$A" "a2" >/dev/null
req GET "/$A,$B/json?poll=1" "${AUTH[@]}"
expect_status 200 "multi-topic poll"
expect_json -s '[.[].message] | sort' '["a1","a2","b1"]' "all messages of both topics"
expect_json -s '[.[].time] == ([.[].time] | sort)' 'true' "merged in time order"
expect_json -s '[.[] | select(.topic=="'"$A"'") | .message]' '["a1","a2"]' "each topic keeps its publish order"
req GET "/$A,$B/raw?poll=1" "${AUTH[@]}"
[ "$(printf '%s\n' "$BODY" | sort | tr '\n' ' ')" = "a1 a2 b1 " ] && pass "multi-topic raw poll" || die "multi-topic raw poll" "$BODY"
topic_list() { local out="" i; for i in $(seq 1 "$1"); do out="$out${out:+,}x$i"; done; printf '%s' "$out"; }
req GET "/$(topic_list 11)/json?poll=1" "${AUTH[@]}"
expect_status 400 "11 topics refused"
expect_json '.error' '"too_many_topics"' "too_many_topics code"
req GET "/$(topic_list 10),x1/json?poll=1" "${AUTH[@]}"
expect_status 200 "duplicates do not count toward the 10"
req GET "/$(printf "longtopicname-%02d-$RUN_ID," $(seq 1 10) | sed 's/,$//')/json?poll=1" "${AUTH[@]}"
expect_status 403 "a topic list over 255 bytes is refused by Apache (documented limit)"

req GET "/$A/json?poll=1&since=10m" "${AUTH[@]}"
expect_json -s '[.[].message]' '["a1","a2"]' "since=10m"
req GET "/$A/json?poll=1&limit=1" "${AUTH[@]}"
expect_json -s '[.[].message]' '["a2"]' "limit=1 keeps the newest"
req GET "/$A/json?poll=1&limit=0" "${AUTH[@]}"
expect_status 400 "limit=0 refused"

req POST "/$A" "${AUTH[@]}" -H "X-Sender: builder" -H 'X-Data: {"pr":42}' --data-binary "built"
expect_status 200 "publish with sender and data"
expect_json '[.sender,.data.pr]' '["builder",42]' "sender and data echoed"
BUILT="$(printf '%s' "$BODY" | jq -r .id)"
req POST "/$A?sender=tester&reply_to=$BUILT" "${AUTH[@]}" --data-binary "tested"
expect_json '[.sender,.reply_to]' "[\"tester\",\"$BUILT\"]" "reply_to via query"
req GET "/$A/json?poll=1&sender=builder" "${AUTH[@]}"
expect_json -s '[.[].message]' '["built"]' "sender filter"
req GET "/$A/json?poll=1&reply_to=$BUILT" "${AUTH[@]}"
expect_json -s '[.[].message]' '["tested"]' "reply_to filter"
req POST "/$A" "${AUTH[@]}" -H 'X-Data: [1]' --data-binary "x"
expect_status 400 "X-Data must be an object"
expect_json '.error' '"invalid_parameter"' "invalid_parameter code"

req POST "/$A" "${AUTH[@]}" -H "X-Sequence-ID: deploy" --data-binary "deploying"
SEQ_ID="$(printf '%s' "$BODY" | jq -r .id)"
publish "$A" "between" >/dev/null
req POST "/$A" "${AUTH[@]}" -H "X-Sequence-ID: deploy" --data-binary "deployed"
expect_json '[.id,.message]' "[\"$SEQ_ID\",\"deployed\"]" "sequence update keeps the id"
req GET "/$A/json?poll=1&since=10m" "${AUTH[@]}"
expect_json -s "[.[] | select(.sequence_id==\"deploy\") | .message]" '["deployed"]' "one copy of the sequence"
expect_json -s '.[-1].id' "\"$SEQ_ID\"" "updated message moved to the end"

req POST "/$A" "${AUTH[@]}" -H "X-Idempotency-Key: once-$RUN_ID" --data-binary "first"
FIRST="$(printf '%s' "$BODY" | jq -r .id)"
req POST "/$A" "${AUTH[@]}" -H "X-Idempotency-Key: once-$RUN_ID" --data-binary "retry"
expect_status 200 "idempotent retry accepted"
expect_json '[.id,.message]' "[\"$FIRST\",\"first\"]" "retry returns the first message"
req GET "/$A/json?poll=1" "${AUTH[@]}"
expect_json -s "[.[] | select(.idempotency_key==\"once-$RUN_ID\")] | length" '1' "stored once"

echo "-- claims: 10 agents race for one task"
TASK="$(publish "$B" "task: write the release notes")"
for i in $(seq 1 10); do
  curl -s -o "$_TMP/claim-$i.body" -w '%{http_code}' -X POST "${AUTH[@]}" -H "Content-Type: $J" \
    --data-binary "{\"agent\":\"agent-$i\",\"ttl\":120}" "$BASE_URL/$B/claim/$TASK" > "$_TMP/claim-$i.status" &
done
wait
STATUSES="$(for f in "$_TMP"/claim-*.status; do cat "$f"; echo; done)"
WINS=$(printf '%s\n' "$STATUSES" | grep -c '^200$' || true)
LOSSES=$(printf '%s\n' "$STATUSES" | grep -c '^409$' || true)
[ "$WINS" = 1 ] && [ "$LOSSES" = 9 ] && pass "exactly one 200 and nine 409" || die "claim race" "200s=$WINS 409s=$LOSSES: $(printf '%s ' $STATUSES)"
WINNER="$(cat "$_TMP"/claim-*.body | jq -r 'select(.error==null) | .claimed_by')"
HOLDERS="$(cat "$_TMP"/claim-*.body | jq -r 'select(.error=="already_claimed") | .claimed_by' | sort -u)"
[ "$HOLDERS" = "$WINNER" ] && pass "every loser is told the winner ($WINNER)" || die "409 bodies name the winner" "$HOLDERS vs $WINNER"
req POST "/$B/claim/$TASK" "${AUTH[@]}" --data-binary "{\"agent\":\"$WINNER\",\"ttl\":120}"
expect_status 200 "winner renews"
req POST "/$B/claim/NOSUCHMSG" "${AUTH[@]}" --data-binary '{"agent":"x"}'
expect_status 404 "claim on unknown message"
expect_json '.error' '"message_not_found"' "message_not_found code"
req GET "/$B/json?poll=1&since=latest" "${AUTH[@]}"
expect_json '.claimed_by' "\"$WINNER\"" "claim visible to pollers"

echo "-- shared state"
req GET "/$B/state" "${AUTH[@]}"
expect_status 200 "empty state"
expect_json '[.version,.state]' '[0,{}]' "version 0"
expect_header 'ETag: "0"' "ETag on read"
expect_header "Cache-Control: no-store, no-cache, must-revalidate, max-age=0, private" "state is never cached"
req PUT "/$B/state" "${AUTH[@]}" -H 'If-Match: "0"' --data-binary '{"step":1}'
expect_status 200 "write with the current version"
expect_header 'ETag: "1"' "ETag advances"
req PUT "/$B/state" "${AUTH[@]}" -H 'If-Match: "0"' --data-binary '{"step":"stale"}'
expect_status 412 "stale If-Match refused"
expect_json '.error' '"version_mismatch"' "version_mismatch code"
req GET "/$B/state" "${AUTH[@]}"
expect_json '[.version,.state.step]' '[1,1]' "stale write changed nothing (and no cached read)"
req PUT "/$B/state" "${AUTH[@]}" --data-binary '[1]'
expect_status 400 "state must be an object"

echo "-- presence"
req PUT "/$B/presence" "${AUTH[@]}" --data-binary '{"agent":"builder","status":"working","task":"PR 42"}'
expect_status 200 "heartbeat"
req PUT "/$B/presence" "${AUTH[@]}" --data-binary '{"agent":"tester","status":"idle"}'
req GET "/$B/presence" "${AUTH[@]}"
expect_json '[(.agents | keys[]), .agents.builder.task]' '["builder","tester","PR 42"]' "both agents listed"
req PUT "/$B/presence" "${AUTH[@]}" --data-binary '{"agent":"x","status":"asleep"}'
expect_status 400 "unknown status refused"

echo "-- admin-issued topic token"
req POST "/api/tokens" "${AUTH[@]}" --data-binary "{\"topic\":\"$A\"}"
expect_status 201 "admin issues a token for an existing topic"
TOK="$(printf '%s' "$BODY" | jq -r .token)"; TOK_ID="$(printf '%s' "$BODY" | jq -r .id)"
req GET "/$A/json?poll=1&limit=1" -H "Authorization: Bearer $TOK"
expect_status 200 "token reads its topic"
req GET "/$A/state" -H "X-Api-Key: $TOK"
expect_status 200 "token via X-Api-Key"
req GET "/$B/json?poll=1" -H "Authorization: Bearer $TOK"
expect_status 403 "token refused on another topic"
req GET "/$A,$B/json?poll=1" -H "Authorization: Bearer $TOK"
expect_status 403 "token refused when any listed topic is foreign"
req GET "/api/topics" -H "Authorization: Bearer $TOK"
expect_status 403 "token refused on admin routes"
req GET "/$A/json?poll=1"
expect_status 401 "claimed topic refuses anonymous callers"
req DELETE "/api/tokens/$TOK_ID" -H "Authorization: Bearer $TOK"
expect_status 200 "token revokes itself"
req GET "/$A/json?poll=1" -H "Authorization: Bearer $TOK"
expect_status 401 "revoked token stops working"
req DELETE "/api/tokens/$TOK_ID" "${AUTH[@]}"
expect_status 404 "already revoked"

echo "-- llms.txt"
req GET "/llms.txt"
expect_status 200 "llms.txt without a token"
expect_header "Content-Type: text/plain" "plain text"
printf '%s' "$BODY" | grep -q "$BASE_URL/api/tokens" && pass "guide uses this server's URL" || die "llms.txt URL" "${BODY:0:300}"
req POST "/llms.txt" "${AUTH[@]}" --data-binary "x"
expect_status 400 "llms.txt is not a topic"

cleanup_topic "$A"
cleanup_topic "$B"
done_suite
