#!/usr/bin/env bash
# Spec: messaging-api (publish, metadata, priority, JSON root, bounds)
source "$(dirname "$0")/lib.sh"
T="pub-$RUN_ID"

req POST "/$T" "${AUTH[@]}" -H "Title: Tests Passed" -H "X-Priority: high" -H "Tags: ci, agent-1" --data-binary "All 42 unit tests green"
expect_status 200 "basic curl publish"
expect_header "Content-Type: application/json" "JSON response"
expect_json '[.event,.topic,.title,.priority,.tags,.message]' "[\"message\",\"$T\",\"Tests Passed\",4,[\"ci\",\"agent-1\"],\"All 42 unit tests green\"]" "stored fields"
expect_json '(.id|test("^[0-9A-Za-z]{12}$")) and (.time|type=="number")' 'true' "12-char id and numeric time"

req PUT "/$T" "${AUTH[@]}" -d OK; expect_status 200 "PUT behaves like POST"
req POST "/$T" "${AUTH[@]}" --data-binary ""; expect_status 400 "empty body rejected"; expect_json . '{"error":"empty_message"}' "empty_message error"

req POST "/$T?title=Done&priority=4&tags=ci" "${AUTH[@]}" -d OK
expect_json '[.title,.priority,.tags]' '["Done",4,["ci"]]' "query-parameter metadata fallback"
req POST "/$T?title=Query" "${AUTH[@]}" -H "Title: Header" -d OK; expect_json .title '"Header"' "header wins over query parameter"
req POST "/$T" "${AUTH[@]}" -H "X-Title: Via X" -d OK; expect_json .title '"Via X"' "X-Title accepted"

req POST "/$T" "${AUTH[@]}" -H "X-Priority: urgent" -d down; expect_json .priority 5 "named priority mapped"
req POST "/$T" "${AUTH[@]}" -H "X-Priority: banana" -d down; expect_status 400 "invalid X-Priority rejected"; expect_json . '{"error":"invalid_priority"}' "invalid_priority error"
req POST "/$T?priority=9" "${AUTH[@]}" -d down; expect_status 400 "invalid ?priority= rejected"
req POST "/$T" "${AUTH[@]}" -H "Priority: u=0, i" -d "Human reply"; expect_status 200 "RFC 9218 Priority accepted"; expect_json .priority 3 "RFC 9218 Priority ignored"
req POST "/$T" "${AUTH[@]}" -H "Priority: u=0, i" -H "X-Priority: 4" -d "Human reply"; expect_json .priority 4 "X-Priority beats RFC 9218 Priority"

req POST "/" "${AUTH[@]}" -H 'Content-Type: application/json' --data-binary "{\"topic\":\"$T\",\"title\":\"PR Ready\",\"message\":\"Check #14\",\"priority\":4,\"tags\":[\"review\"]}"
expect_status 200 "JSON publish to root"; expect_json '[.topic,.title,.message,.priority,.tags]' "[\"$T\",\"PR Ready\",\"Check #14\",4,[\"review\"]]" "JSON fields stored"
req POST "/" "${AUTH[@]}" -H 'Content-Type: application/json' -d '{"message":"orphan"}'; expect_status 400 "JSON missing topic"; expect_json . '{"error":"invalid_request"}' "invalid_request error"
req POST "/" "${AUTH[@]}" -H 'Content-Type: application/json' -d "{\"topic\":\"$T\"}"; expect_status 400 "JSON missing message"
req POST "/" "${AUTH[@]}" -H 'Content-Type: application/json' -d '{"topic":'; expect_status 400 "malformed JSON"
req POST "/" "${AUTH[@]}" -H 'Content-Type: application/json' -d '{"topic":"health","message":"x"}'; expect_status 400 "JSON reserved topic"; expect_json .error '"invalid_topic"' "JSON topic validated like paths"
req POST "/" "${AUTH[@]}" -H 'Content-Type: application/json' -d "{\"topic\":\"$T\",\"message\":\"x\",\"priority\":\"nope\"}"; expect_status 400 "JSON invalid priority"

head -c 100000 /dev/zero | tr '\0' 'a' > "$_TMP/big"
req POST "/$T" "${AUTH[@]}" --data-binary @"$_TMP/big"; expect_status 413 "oversized declared body"; expect_json . '{"error":"payload_too_large"}' "413 body"
req POST "/$T" "${AUTH[@]}" -H "Transfer-Encoding: chunked" --data-binary @"$_TMP/big"; expect_status 413 "oversized chunked body (no Content-Length)"
head -c 65536 /dev/zero | tr '\0' 'b' > "$_TMP/max"
req POST "/$T" "${AUTH[@]}" --data-binary @"$_TMP/max"; expect_status 200 "body at exactly MAX_BODY_BYTES accepted"

TAGS=" CI "; for i in $(seq 2 20); do TAGS="$TAGS,t$i"; done
req POST "/$T" "${AUTH[@]}" -H "Tags: $TAGS" -d tagged; expect_json '[(.tags|length), .tags[0]]' '[16,"ci"]' "tags normalized and capped at 16"
LONG="$(head -c 400 /dev/zero | tr '\0' 'x')"
req POST "/$T" "${AUTH[@]}" -H "Title: $LONG" -d long; expect_json '.title|length' 256 "title truncated to 256 bytes"
printf 'a\xffb' > "$_TMP/bad"
req POST "/$T" "${AUTH[@]}" --data-binary @"$_TMP/bad"; expect_status 200 "invalid UTF-8 body accepted"; expect_json .message '"a�b"' "invalid byte replaced"

cleanup_topic "$T"
done_suite
