#!/usr/bin/env bash
# Docker-only checks that need the app container restarted with other settings:
#   api-auth/topic-access: fail-closed 503, ALLOW_ANONYMOUS with and without a token
#   http-routing: uncaught errors -> 500 {"error":"internal_error"} without paths
#   messaging-api: /health 503 when storage is not writable
#   abuse-limits: write limits, per-topic ceiling with forged client IPs, token issuance
#   topic-access: self-issued topic tokens, claimed topics, revocation
#   self-deploy: off by default, the swap marker, signed requests (tests/http/deploy-sign.sh)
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
  docker compose exec -T app rm -f /var/www/agentntfy_app/storage/deploy/swapping >/dev/null 2>&1 || true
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
req DELETE "/$T"; expect_status 503 "delete needs an admin token; none configured"
req GET "/api/topics"; expect_status 503 "listing needs an admin token; none configured"

echo "-- API_TOKEN set, ALLOW_ANONYMOUS=true (open topics, ntfy-style)"
recreate API_TOKEN="$TOKEN" ALLOW_ANONYMOUS=true
req POST "/$T" -d "open"; expect_status 200 "anonymous publish with a token configured"
req GET "/$T/json?poll=1&since=latest"; expect_status 200 "anonymous poll with a token configured"; expect_json .message '"open"' "anonymous sees the message"
req GET "/api/topics"; expect_status 401 "anonymous listing refused"; expect_body_lacks "$T" "listing leaks no topic name"
req DELETE "/$T"; expect_status 401 "anonymous delete refused"
req POST "/$T" -H "Authorization: Bearer ${TOKEN}x" -d nope; expect_status 401 "wrong token never falls back to anonymous"
req GET "/api/topics" "${AUTH[@]}"; expect_status 200 "admin lists topics"
req DELETE "/$T" "${AUTH[@]}"; expect_status 200 "admin deletes the topic"
req GET "/openapi.json"; expect_json '.paths["/{topic}"].post.security | index({}) != null' 'true' "served OpenAPI marks publish credentials optional"
expect_json '.paths["/{topic}"].delete.security | index({}) == null' 'true' "served OpenAPI keeps delete admin-only"

echo "-- self-issued topic tokens (ALLOW_ANONYMOUS=true, TOKEN_ISSUE_BURST=4, refill 600 s)"
# A per-run client IP (via a trusted header) keeps earlier runs' issuance buckets out of the way.
recreate API_TOKEN="$TOKEN" ALLOW_ANONYMOUS=true TOKEN_ISSUE_BURST=4 TOKEN_ISSUE_REFILL_SECONDS=600 \
  TRUSTED_PROXIES=0.0.0.0/0 CLIENT_IP_HEADER=X-Client-IP
IP=(-H "X-Client-IP: 10.$((RANDOM % 250)).$((RANDOM % 250)).$((RANDOM % 250))")
TK="tok-$RUN_ID"; TK2="tok2-$RUN_ID"
req POST "/api/tokens" "${IP[@]}" -d "{\"topic\":\"$TK\"}"; expect_status 201 "anonymous caller claims a new topic"
OWN="$(printf '%s' "$BODY" | jq -r .token)"; OWN_ID="$(printf '%s' "$BODY" | jq -r .id)"
expect_json '.topic' "\"$TK\"" "token names its topic"
expect_header "Cache-Control: no-store, no-cache, must-revalidate, max-age=0, private" "token response is never cached"
docker compose exec -T app sh -c "grep -c '$OWN' /var/www/agentntfy_app/storage/tokens.json" >/dev/null 2>&1 \
  && die "plaintext token found in tokens.json" || pass "no plaintext token on disk"
req POST "/$TK" -d "anon"; expect_status 401 "claimed topic refuses anonymous publish"
req GET "/$TK/json?poll=1"; expect_status 401 "claimed topic refuses anonymous poll"
req GET "/$TK/state"; expect_status 401 "claimed topic refuses anonymous state reads"
req POST "/$TK" -H "Authorization: Bearer $OWN" -d "mine"; expect_status 200 "token publishes to its topic"
req GET "/$TK/json?poll=1" -H "X-Api-Key: $OWN"; expect_status 200 "token polls its topic"; expect_json .message '"mine"' "token reads its message"
req POST "/$T" -H "Authorization: Bearer $OWN" -d "x"; expect_status 403 "token refused on an open topic it does not own"
req GET "/api/topics" -H "Authorization: Bearer $OWN"; expect_status 403 "token refused on admin routes"
req POST "/api/tokens" "${IP[@]}" -d "{\"topic\":\"$TK\"}"; expect_status 409 "second anonymous claim refused"; expect_json .error '"topic_taken"' "topic_taken code"
req POST "/api/tokens" "${IP[@]}" -H "Authorization: Bearer $OWN" -d "{\"topic\":\"$TK\"}"; expect_status 201 "token holder issues another token"
SECOND_ID="$(printf '%s' "$BODY" | jq -r .id)"
req POST "/api/tokens" "${IP[@]}" -d "{\"topic\":\"$TK2\"}"; expect_status 201 "fourth issue from this IP (burst 4, the 409 counted)"
OTHER_ID="$(printf '%s' "$BODY" | jq -r .id)"
req POST "/api/tokens" "${IP[@]}" -H "Authorization: Bearer $OWN" -d "{\"topic\":\"$TK\"}"; expect_status 429 "fifth issue is rate limited"
expect_header "Retry-After: [0-9]+" "Retry-After on token 429"
req GET "/openapi.json"; expect_json '.paths["/api/tokens"].post.security | index({}) != null' 'true' "served OpenAPI marks token issuance credentials optional"
req DELETE "/api/tokens/$OTHER_ID" -H "Authorization: Bearer $OWN"; expect_status 403 "cannot revoke another topic's token"
req DELETE "/api/tokens/$OWN_ID" -H "Authorization: Bearer $OWN"; expect_status 200 "token revokes itself"
req POST "/$TK" -d "anon"; expect_status 401 "topic stays claimed while a token is left"
req DELETE "/api/tokens/$SECOND_ID" "${AUTH[@]}"; expect_status 200 "admin revokes the last token"
req POST "/$TK" -d "open again"; expect_status 200 "topic reopens after the last revoke"
req DELETE "/api/tokens/$OTHER_ID" "${AUTH[@]}"; expect_status 200 "admin revokes any token"
cleanup_topic "$TK"; cleanup_topic "$TK2"

echo "-- topic tokens without ALLOW_ANONYMOUS"
recreate API_TOKEN="$TOKEN" ALLOW_ANONYMOUS=false
req POST "/api/tokens" -d "{\"topic\":\"$TK\"}"; expect_status 401 "anonymous issuance needs ALLOW_ANONYMOUS"
req POST "/api/tokens" "${AUTH[@]}" -d "{\"topic\":\"$TK\"}"; expect_status 201 "admin issues a token on a private relay"
PRIV="$(printf '%s' "$BODY" | jq -r .token)"; PRIV_ID="$(printf '%s' "$BODY" | jq -r .id)"
req POST "/$TK" -H "Authorization: Bearer $PRIV" -d "private"; expect_status 200 "topic token works on a private relay"
req POST "/$T" -H "Authorization: Bearer $PRIV" -d "x"; expect_status 403 "but only on its topic"
req DELETE "/api/tokens/$PRIV_ID" "${AUTH[@]}"; expect_status 200 "cleanup revoke"
cleanup_topic "$TK"

echo "-- write rate limit (WRITE_LIMIT_BURST=3, refill 30 s, ALLOW_ANONYMOUS=true)"
recreate API_TOKEN="$TOKEN" ALLOW_ANONYMOUS=true WRITE_LIMIT_BURST=3 WRITE_LIMIT_REFILL_SECONDS=30
RL="ratelimit-$RUN_ID"; RL2="ratelimit2-$RUN_ID"
req POST "/$RL" -d "ok1"; expect_status 200 "anonymous publish 1"
expect_header "X-RateLimit-Limit: 3" "limit header"; expect_header "X-RateLimit-Remaining: 2" "remaining 2 after first"
req POST "/$RL" -d "ok2"; expect_header "X-RateLimit-Remaining: 1" "remaining counts down"
req POST "/$RL" -d "ok3"; expect_status 200 "anonymous publish 3"; expect_header "X-RateLimit-Remaining: 0" "remaining 0"
expect_header "X-RateLimit-Reset: [0-9]+" "reset header"
req POST "/$RL" -d "over"; expect_status 429 "4th anonymous publish to the same topic rate limited"
expect_json . '{"error":"rate_limited"}' "429 body"; expect_header "Retry-After: [0-9]+" "Retry-After header"
req GET "/$RL/raw?poll=1"; expect_body_lacks "over" "rate-limited message not stored"
req POST "/$RL2" -d "other topic"; expect_status 200 "another topic has its own bucket"
req GET "/$RL/json?poll=1"; expect_status 200 "polls are not rate limited"; expect_no_header "X-RateLimit-Limit" "polls carry no limit headers"
for i in 1 2 3 4 5; do req POST "/$RL" "${AUTH[@]}" -d "admin$i"; [ "$STATUS" = "200" ] || die "admin publish $i limited ($STATUS)"; done; pass "admin token never rate limited"
expect_no_header "X-RateLimit-Limit" "admin responses carry no limit headers"
req POST "/" -H 'Content-Type: application/json' -d "{\"topic\":\"$RL\",\"message\":\"json-over\"}"; expect_status 429 "JSON root publish shares the topic bucket"
req DELETE "/$RL" "${AUTH[@]}"; req DELETE "/$RL2" "${AUTH[@]}"

echo "-- default limits are generous (burst 1000, 10/s, no daily cap)"
recreate API_TOKEN="$TOKEN" ALLOW_ANONYMOUS=true
BIG="burst-$RUN_ID"; LIMITED=0
for i in $(seq 1 500); do
  code=$(curl -s -o /dev/null -w '%{http_code}' --data-binary "m$i" "$BASE_URL/$BIG"); [ "$code" = "200" ] || LIMITED=$((LIMITED + 1))
done
[ "$LIMITED" = "0" ] && pass "500 rapid anonymous publishes to one topic all accepted" || die "500 rapid publishes" "$LIMITED were refused"
req DELETE "/$BIG" "${AUTH[@]}"

echo "-- per-topic ceiling with forged client IPs (TOPIC_LIMIT_BURST=5, refill 30 s)"
# TRUSTED_PROXIES=0.0.0.0/0 makes every peer "trusted", so X-Client-IP picks the
# client IP: the same position as the live host, where the front proxy copies a
# client-sent CF-Connecting-IP into REMOTE_ADDR.
recreate API_TOKEN="$TOKEN" ALLOW_ANONYMOUS=true TRUSTED_PROXIES=0.0.0.0/0 CLIENT_IP_HEADER=X-Client-IP TOPIC_LIMIT_BURST=5 TOPIC_LIMIT_REFILL_SECONDS=30
TC="ceiling-$RUN_ID"
req POST "/$TC" -H "X-Client-IP: 198.51.100.1" -d "ip1"; expect_status 200 "forged IP 1 accepted"
expect_header "X-RateLimit-Limit: 5" "headers follow the tighter (topic) bucket"; expect_header "X-RateLimit-Remaining: 4" "topic remaining 4"
for i in 2 3 4 5; do req POST "/$TC" -H "X-Client-IP: 198.51.100.$i" -d "ip$i"; [ "$STATUS" = "200" ] || die "forged IP $i refused early ($STATUS)"; done; pass "five distinct forged IPs accepted"
req POST "/$TC" -H "X-Client-IP: 198.51.100.6" -d "ip6"; expect_status 429 "6th forged IP capped by the topic ceiling"
expect_json . '{"error":"rate_limited"}' "429 body"; expect_header "Retry-After: [0-9]+" "Retry-After header"
req GET "/$TC/raw?poll=1"; expect_body_lacks "ip6" "capped message not stored"
req POST "/$TC-other" -H "X-Client-IP: 198.51.100.6" -d "elsewhere"; expect_status 200 "other topic has its own ceiling"
req POST "/$TC" "${AUTH[@]}" -d "admin"; expect_status 200 "admin token bypasses the ceiling"
req DELETE "/$TC" "${AUTH[@]}"; expect_status 200 "delete capped topic"
docker compose exec -T app test ! -e "/var/www/agentntfy_app/storage/locks/$TC.lock" && pass "deleting a topic removed its lock file" || die "lock file left behind for $TC"
req DELETE "/$TC-other" "${AUTH[@]}"

echo "-- storage path missing"
recreate API_TOKEN="$TOKEN" STORAGE_PATH=/nonexistent/storage
req GET "/health"; expect_status 503 "health reports unwritable storage"; expect_json . '{"status":"error","storage_writable":false,"version":"unknown"}' "health error body"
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

echo "-- MESSAGE_TTL=2, MAX_TOPICS=1 on an empty storage dir"
recreate API_TOKEN="$TOKEN" STORAGE_PATH=/tmp/agentntfy-ttl MAX_TOPICS=1 MESSAGE_TTL=2
docker compose exec -T app sh -c 'rm -rf /tmp/agentntfy-ttl && mkdir -p /tmp/agentntfy-ttl/topics /tmp/agentntfy-ttl/locks /tmp/agentntfy-ttl/corrupt /tmp/agentntfy-ttl/logs /tmp/agentntfy-ttl/ratelimit && chown -R www-data /tmp/agentntfy-ttl'
req POST "/ttl-old" "${AUTH[@]}" -d "soon gone"; expect_status 200 "message stored"
req GET "/ttl-old/raw?poll=1" "${AUTH[@]}"; expect_body "soon gone" "fresh message readable"
req POST "/ttl-new" "${AUTH[@]}" -d "x"; expect_status 507 "second topic over MAX_TOPICS=1 while the first is live"
sleep 4
req GET "/ttl-old/raw?poll=1" "${AUTH[@]}"; expect_body "" "expired message no longer returned"
req GET "/api/topics" "${AUTH[@]}"; expect_json '[.topics[].topic]' '[]' "fully expired topic hidden from the list"
req POST "/ttl-new" "${AUTH[@]}" -d "fresh"; expect_status 200 "expired topic freed its slot for a new topic"
docker compose exec -T app sh -c 'test ! -e /tmp/agentntfy-ttl/topics/ttl-old.json' && pass "expired topic file purged" || die "expired topic file still on disk"

echo "-- self-deploy off by default; the swap marker holds requests back"
recreate API_TOKEN="$TOKEN"
req POST "/api/deploy" -d '{}'; expect_status 404 "no DEPLOY_SECRET: deploy route is unknown"; expect_json . '{"error":"not_found"}' "404 body"
req GET "/health"; expect_json .version '"unknown"' "never self-deployed: version unknown"
MARKER=/var/www/agentntfy_app/storage/deploy/swapping
docker compose exec -T app sh -c "mkdir -p \$(dirname $MARKER) && chown www-data \$(dirname $MARKER) && touch $MARKER"
req GET "/$T/json?poll=1" "${AUTH[@]}"; expect_status 503 "poll during a swap: 503"
expect_json . '{"error":"deploying"}' "503 body"; expect_header "Retry-After: 2" "Retry-After: 2"; expect_header "Cache-Control: no-store" "503 not cacheable"
docker compose exec -T app touch -d '61 seconds ago' "$MARKER"
req GET "/$T/json?poll=1" "${AUTH[@]}"; expect_status 200 "marker older than 60 s ignored"
docker compose exec -T app rm -f "$MARKER"

echo "-- self-deploy on: signatures from scripts/deploy-request.sh"
DEPLOY_SECRET="$(openssl rand -hex 32)"
recreate API_TOKEN="$TOKEN" DEPLOY_SECRET="$DEPLOY_SECRET"
DEPLOY_SECRET="$DEPLOY_SECRET" bash tests/http/deploy-sign.sh "$BASE_URL" | sed 's/^/  /'
pass "deploy-sign.sh passed"
recreate API_TOKEN="$TOKEN" DEPLOY_SECRET=short-secret-under-32
req POST "/api/deploy" -d '{}'; expect_status 404 "secret under 32 characters: still 404"
docker compose exec -T app sh -c 'tail -1 /var/www/agentntfy_app/storage/logs/deploy.log' | grep -q '"error":"deploy_secret_too_short"' && pass "short secret logged" || die "short secret not logged"
docker compose exec -T app rm -f /var/www/agentntfy_app/storage/logs/deploy.log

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
