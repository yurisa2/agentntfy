#!/usr/bin/env bash
# Spec: messaging-api (poll NDJSON/raw, since cursor, filters)
source "$(dirname "$0")/lib.sh"
T="poll-$RUN_ID"

req GET "/never-used-$RUN_ID/json?poll=1" "${AUTH[@]}"
expect_status 200 "unknown topic poll is 200"; expect_header "Content-Type: application/x-ndjson" "NDJSON content type"; expect_body "" "unknown topic body empty"

M1="$(publish "$T" $'Line 1\nLine 2' -H 'Tags: blocker')"
sleep 1
M2="$(publish "$T" 'second' -H 'Tags: info' -H 'X-Priority: 2')"
M3="$(publish "$T" 'third' -H 'X-Priority: urgent' -H 'Title: Done')"

req GET "/$T/json?poll=1" "${AUTH[@]}"; [ "$(ndjson_count)" = 3 ] && pass "since=all default returns 3 lines" || die "expected 3 NDJSON lines" "$BODY"
[ "$(printf '%s\n' "$BODY" | head -1 | jq -r .message)" = $'Line 1\nLine 2' ] && pass "multiline message stays one NDJSON line, oldest first" || die "multiline NDJSON" "$BODY"
req GET "/$T/json" "${AUTH[@]}"; [ "$(ndjson_count)" = 3 ] && pass "poll=1 optional (always immediate)" || die "no-poll request" "$BODY"

req GET "/$T/raw?poll=1" "${AUTH[@]}"
expect_header "Content-Type: text/plain; charset=utf-8" "raw content type"
[ "$(curl -s "${AUTH[@]}" "$BASE_URL/$T/raw?poll=1&since=latest&tags=blocker")" = "Line 1 Line 2" ] && pass "raw sanitizes newlines to one line" || die "raw sanitize"
curl -s "${AUTH[@]}" "$BASE_URL/$T/raw?poll=1&tags=blocker" > "$_TMP/raw"
printf 'Line 1 Line 2\n' | cmp -s - "$_TMP/raw" && pass "raw body is exactly 'Line 1 Line 2\\n'" || die "raw exact body" "$(od -c "$_TMP/raw")"

req GET "/$T/json?poll=1&since=$M2" "${AUTH[@]}"; expect_json -s '[.[].id]' "[\"$M3\"]" "since=<id> returns later messages"
req GET "/$T/json?poll=1&since=zzzzzzzzzzzz" "${AUTH[@]}"; [ "$(ndjson_count)" = 3 ] && pass "unknown/evicted id returns all retained" || die "evicted id fallback" "$BODY"
req GET "/$T/json?poll=1&since=latest" "${AUTH[@]}"; expect_json -s '[.[].id]' "[\"$M3\"]" "since=latest"
T2="$(curl -s "${AUTH[@]}" "$BASE_URL/$T/json?poll=1&since=$M1" | head -1 | jq .time)"
req GET "/$T/json?poll=1&since=$T2" "${AUTH[@]}"; expect_json -s '[.[].id]' "[\"$M2\",\"$M3\"]" "since=<timestamp> inclusive"

req GET "/$T/json?poll=1&tags=blocker&since=latest" "${AUTH[@]}"; expect_json -s '[.[].id]' "[\"$M1\"]" "filter applied before since=latest"
req GET "/$T/json?poll=1&priority=high,urgent" "${AUTH[@]}"; expect_json -s '[.[].id]' "[\"$M3\"]" "priority filter matches any"
req GET "/$T/json?poll=1&priority=2,5" "${AUTH[@]}"; expect_json -s '[.[].id]' "[\"$M2\",\"$M3\"]" "numeric priority filter"
req GET "/$T/json?poll=1&title=Done" "${AUTH[@]}"; expect_json -s '[.[].id]' "[\"$M3\"]" "title exact filter"
req GET "/$T/json?poll=1&tags=BLOCKER" "${AUTH[@]}"; expect_json -s '[.[].id]' "[\"$M1\"]" "tag filter case-insensitive"

cleanup_topic "$T"
done_suite
