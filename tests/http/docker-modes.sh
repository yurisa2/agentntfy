#!/usr/bin/env bash
# Docker-only checks that need the app container restarted with other settings:
#   api-auth: fail-closed 503 and ALLOW_ANONYMOUS mode
#   http-routing: uncaught errors -> 500 {"error":"internal_error"} without paths
#   messaging-api: /health 503 when storage is not writable
# Restores the default container on exit. Usage: tests/http/docker-modes.sh
set -euo pipefail
cd "$(dirname "$0")/../.."
BASE_URL="http://localhost:${APP_PORT:-8080}/agentntfy"
source tests/http/lib.sh "$BASE_URL" "${TOKEN:-dev-secret-token}"

recreate() { # env assignments...
  env "$@" docker compose up -d --force-recreate app >/dev/null 2>&1
  for _ in $(seq 1 30); do curl -s -o /dev/null "$BASE_URL/health" && return; sleep 1; done
  die "app did not come back up"
}
restore() {
  recreate API_TOKEN="${TOKEN}"
  # Varnish resolves the app's IP at startup; restart it if the proxy profile is running
  if [ -n "$(docker compose --profile proxy ps -q varnish 2>/dev/null)" ]; then
    docker compose --profile proxy restart varnish >/dev/null 2>&1
  fi
}
trap 'restore; rm -rf "$_TMP"' EXIT

T="modes-$RUN_ID"

echo "-- API_TOKEN empty, ALLOW_ANONYMOUS=false"
recreate API_TOKEN= ALLOW_ANONYMOUS=false
req POST "/$T" -d hi; expect_status 503 "publish fails closed"; expect_json . '{"error":"server_misconfigured"}' "503 body"
req POST "/$T" "${AUTH[@]}" -d hi; expect_status 503 "any token still fails closed"
req GET "/$T/json?poll=1"; expect_status 503 "poll fails closed"
req GET "/health"; expect_status 200 "health still public"
req GET "/openapi.json"; expect_status 200 "OpenAPI document still public"

echo "-- API_TOKEN empty, ALLOW_ANONYMOUS=true"
recreate API_TOKEN= ALLOW_ANONYMOUS=true
req POST "/$T" -d hi; expect_status 200 "anonymous publish allowed"
req GET "/$T/json?poll=1"; expect_status 200 "anonymous poll allowed"; expect_json .message '"hi"' "message readable"
req DELETE "/$T"; expect_status 200 "anonymous delete allowed"

echo "-- storage path missing"
recreate API_TOKEN="$TOKEN" STORAGE_PATH=/nonexistent/storage
req GET "/health"; expect_status 503 "health reports unwritable storage"; expect_json . '{"status":"error","storage_writable":false}' "health error body"
req POST "/$T" "${AUTH[@]}" -d hi; expect_status 500 "storage failure becomes 500"
expect_json . '{"error":"internal_error"}' "500 body is generic"
expect_body_lacks "/var/www" "no filesystem path leaked"
expect_header "Cache-Control: no-store" "500 carries cache-bypass headers"

echo "-- MAX_TOPICS=2, MAX_MESSAGES_PER_TOPIC=3 on an empty storage dir"
recreate API_TOKEN="$TOKEN" STORAGE_PATH=/tmp/agentntfy-limits MAX_TOPICS=2 MAX_MESSAGES_PER_TOPIC=3
docker compose exec -T app sh -c 'mkdir -p /tmp/agentntfy-limits/topics /tmp/agentntfy-limits/locks /tmp/agentntfy-limits/corrupt /tmp/agentntfy-limits/logs && chown -R www-data /tmp/agentntfy-limits'
req POST "/topic-1" "${AUTH[@]}" -d a; expect_status 200 "topic 1 created"
req POST "/topic-2" "${AUTH[@]}" -d b; expect_status 200 "topic 2 created"
req POST "/topic-3" "${AUTH[@]}" -d c; expect_status 507 "new topic over the cap"; expect_json . '{"error":"topic_limit_reached"}' "507 body"
req POST "/topic-1" "${AUTH[@]}" -d again; expect_status 200 "existing topic still writable at the cap"
for m in m2 m3 m4; do publish topic-1 "$m" >/dev/null; done
req GET "/topic-1/json?poll=1" "${AUTH[@]}"; expect_json -s '[.[].message]' '["m2","m3","m4"]' "oldest messages evicted first"
docker compose exec -T app sh -c 'test ! -e /tmp/agentntfy-limits/locks/topic-3.lock' && pass "rejected topic left no lock file" || die "lock file for rejected topic"

echo "-- corrupt topic file self-heals"
recreate API_TOKEN="$TOKEN"
publish "$T" ok >/dev/null
docker compose exec -T app sh -c "printf '{\"topic\":' > /var/www/agentntfy_app/storage/topics/$T.json"
req POST "/$T" "${AUTH[@]}" -d "fresh start"; expect_status 200 "publish to corrupt topic succeeds"
req GET "/$T/json?poll=1" "${AUTH[@]}"; expect_json -s '[.[].message]' '["fresh start"]' "only the new message remains"
docker compose exec -T app sh -c "ls /var/www/agentntfy_app/storage/corrupt/ | grep -q '^$T\\.'" && pass "corrupt file quarantined" || die "quarantine file missing"
docker compose exec -T app sh -c "grep -q 'Quarantined corrupt topic file \"$T\"' /var/www/agentntfy_app/storage/logs/php-error.log" && pass "quarantine logged" || die "quarantine not logged"
docker compose exec -T app sh -c "rm -f /var/www/agentntfy_app/storage/corrupt/$T.*"
cleanup_topic "$T"

done_suite
