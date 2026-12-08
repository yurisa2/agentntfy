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

# Paging and order (add-poll-pagination-sorting)
P="$T-pg"
P1=$(publish "$P" p1); P2=$(publish "$P" p2); P3=$(publish "$P" p3); P4=$(publish "$P" p4); P5=$(publish "$P" p5)
req GET "/$P/json?poll=1&order=desc" "${AUTH[@]}"; expect_json -s '[.[].id]' "[\"$P5\",\"$P4\",\"$P3\",\"$P2\",\"$P1\"]" "order=desc newest first"
[ "$(curl -s "${AUTH[@]}" "$BASE_URL/$P/raw?poll=1&order=desc&limit=2")" = $'p5\np4' ] && pass "raw order=desc" || die "raw order=desc"
req GET "/$P/json?poll=1&limit=5" "${AUTH[@]}"; expect_no_header "X-Next-Before" "no X-Next-Before when nothing is left out"
req GET "/$P/json?poll=1&limit=2" "${AUTH[@]}"
expect_json -s '[.[].id]' "[\"$P4\",\"$P5\"]" "first page = newest two"
expect_header "X-Next-Before: $P4" "X-Next-Before = oldest returned"
P6=$(publish "$P" p6)
req GET "/$P/json?poll=1&limit=2&before=$P4" "${AUTH[@]}"
expect_json -s '[.[].id]' "[\"$P2\",\"$P3\"]" "next page unaffected by a new publish"
expect_header "X-Next-Before: $P2" "second page cursor"
req GET "/$P/json?poll=1&limit=2&before=$P2" "${AUTH[@]}"
expect_json -s '[.[].id]' "[\"$P1\"]" "last page"
expect_no_header "X-Next-Before" "no cursor on the last page"
req GET "/$P/json?poll=1&limit=2&order=desc" "${AUTH[@]}"; expect_header "X-Next-Before: $P5" "desc page cursor is its oldest (last) message"
req GET "/$P/json?poll=1&before=zzzzzzzzzzzz" "${AUTH[@]}"; expect_status 200 "unknown before id"; [ "$(ndjson_count)" = 0 ] && pass "unknown before id: empty page" || die "unknown before" "$BODY"
req GET "/$P/json?poll=1&since=$P1&before=$P5" "${AUTH[@]}"; expect_json -s '[.[].id]' "[\"$P2\",\"$P3\",\"$P4\"]" "since+before window"
for bad in "order=newest" "order=" "before=a%20b" "before=a.b"; do
  req GET "/$P/json?poll=1&$bad" "${AUTH[@]}"; expect_status 400 "$bad -> 400"; expect_json '.error' '"invalid_parameter"' "$bad -> invalid_parameter"
done
req GET "/$P/json?poll=1&limit=2" "${AUTH[@]}"; expect_header "Cache-Control: no-store, no-cache, must-revalidate, max-age=0, private" "paged poll is not cacheable"
cleanup_topic "$P"

cleanup_topic "$T"
done_suite
