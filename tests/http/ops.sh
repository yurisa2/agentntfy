#!/usr/bin/env bash
# Spec: messaging-api (health, delete, topic list), topic-storage (implicit creation)
source "$(dirname "$0")/lib.sh"
A="ops-a-$RUN_ID"; B="ops-b-$RUN_ID"

req GET "/health"; expect_status 200 "health ok"; expect_json '{status,storage_writable}' '{"status":"ok","storage_writable":true}' "health body"
expect_json '.version | test("^([0-9a-f]{40}|unknown)$")' 'true' "health version is a commit id or unknown"

publish "$A" first >/dev/null
sleep 1
publish "$B" second >/dev/null
req GET "/api/topics" "${AUTH[@]}"; expect_status 200 "topic list"
expect_json "[.topics[] | select(.topic==\"$A\" or .topic==\"$B\") | .topic]" "[\"$B\",\"$A\"]" "implicitly created topics listed newest first"
expect_json "[.topics[0] | keys[]]" '["topic","updated_at"]' "topic entries are {topic, updated_at}"

req DELETE "/$A" "${AUTH[@]}"; expect_status 200 "delete existing topic"; expect_json . "{\"deleted\":\"$A\"}" "delete body"
req GET "/$A/json?poll=1" "${AUTH[@]}"; expect_body "" "deleted topic polls empty"
req GET "/api/topics" "${AUTH[@]}"; expect_json "[.topics[] | select(.topic==\"$A\")] | length" 0 "deleted topic no longer listed"
req DELETE "/ghost-$RUN_ID" "${AUTH[@]}"; expect_status 404 "delete missing topic"; expect_json . '{"error":"topic_not_found"}' "404 body"
publish "$A" again >/dev/null; req GET "/$A/json?poll=1" "${AUTH[@]}"; [ "$(ndjson_count)" = 1 ] && pass "republish after delete" || die "republish" "$BODY"

cleanup_topic "$A"; cleanup_topic "$B"
done_suite
