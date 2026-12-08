#!/usr/bin/env bash
# Spec: self-deploy (signed requests, body, rate limit, logging) through the real stack.
# Proves that scripts/deploy-request.sh (what GitHub Actions runs) signs exactly the
# way the server checks. Needs no GitHub: the live commit is set by hand, so an auto
# request for it answers "unchanged" right after the signature and body checks.
#
# Needs the app running with DEPLOY_SECRET set to $DEPLOY_SECRET and container access
# (docker-modes.sh starts it that way and runs this). Usage:
#   DEPLOY_SECRET=... tests/http/deploy-sign.sh [base-url]
set -euo pipefail
cd "$(dirname "$0")/../.."
source tests/http/lib.sh "${1:-http://localhost:${APP_PORT:-8080}/agentntfy}"
# An explicit exit: under macOS bash 3.2 a failed ${VAR:?} returns lib.sh's EXIT trap status (0).
[ -n "${DEPLOY_SECRET:-}" ] || die "set DEPLOY_SECRET to the secret the app was started with"

STATE=/var/www/agentntfy_app/storage/deploy
LIVE=1111111111111111111111111111111111111111
cleanup() { docker compose exec -T app sh -c "rm -f $STATE/current.json $STATE/seen.json /var/www/agentntfy_app/storage/ratelimit/*.json" >/dev/null 2>&1 || true; }
trap 'cleanup; rm -rf "$_TMP"' EXIT
send() { # mode [run-id] -> DSTATUS, DBODY (DEPLOY_TIMESTAMP may be set by the caller)
  local rc=0
  DBODY="$(scripts/deploy-request.sh "$BASE_URL" "$LIVE" "$@" 2>"$_TMP/err")" || rc=$?
  DSTATUS="$(sed -n 's/^HTTP //p' "$_TMP/err")"
  DRC=$rc
}

docker compose exec -T app sh -c "mkdir -p $STATE && rm -f $STATE/seen.json && printf '{\"sha\":\"$LIVE\"}' > $STATE/current.json && chown -R www-data $STATE && chmod 644 $STATE/current.json"
docker compose exec -T app sh -c "rm -f /var/www/agentntfy_app/storage/logs/deploy.log /var/www/agentntfy_app/storage/ratelimit/*.json"

req GET "/health"; expect_json .version "\"$LIVE\"" "health reports the live commit"
req GET "/api/deploy"; expect_status 405 "GET is 405 when deploys are on"; expect_json . '{"error":"method_not_allowed"}' "405 body"

send auto 4242
[ "$DSTATUS" = 200 ] && [ "$DRC" = 0 ] && pass "script-signed auto request accepted (exit 0)" || die "script request" "HTTP $DSTATUS, exit $DRC, body $DBODY"
[ "$DBODY" = "{\"status\":\"unchanged\",\"version\":\"$LIVE\"}" ] && pass "live commit answers unchanged" || die "unchanged body" "$DBODY"

TS="$(date +%s)"
DEPLOY_TIMESTAMP="$TS" send auto 4243
[ "$DSTATUS" = 200 ] && pass "first use of a signature" || die "first use" "HTTP $DSTATUS"
DEPLOY_TIMESTAMP="$TS" send auto 4243
[ "$DSTATUS" = 401 ] && [ "$DBODY" = '{"error":"unauthorized"}' ] && [ "$DRC" = 1 ] && pass "identical request replayed: 401" || die "replay" "HTTP $DSTATUS, $DBODY"
DEPLOY_TIMESTAMP="$((TS - 1))" send auto 4243
[ "$DSTATUS" = 200 ] && pass "same body signed afresh: accepted" || die "re-signed" "HTTP $DSTATUS"
DEPLOY_TIMESTAMP="$((TS - 301))" send auto
[ "$DSTATUS" = 401 ] && pass "timestamp 301 s old: 401" || die "stale" "HTTP $DSTATUS"

req POST "/api/deploy" -H "X-Deploy-Timestamp: $(date +%s)" -H "X-Deploy-Signature: sha256=$(printf '0%.0s' {1..64})" -d "{\"sha\":\"$LIVE\"}"
expect_status 401 "wrong signature: 401"
# Failed signatures so far: replay, stale, wrong. Two more fill the bucket of five.
for i in 1 2; do req POST "/api/deploy" -d '{}'; [ "$STATUS" = 401 ] || die "unsigned $i" "HTTP $STATUS"; done
pass "unsigned requests: 401"
req POST "/api/deploy" -d '{}'; expect_status 429 "sixth failed signature from one IP: 429"
expect_json . '{"error":"rate_limited"}' "429 body"; expect_header "Retry-After: [0-9]+" "Retry-After header"
send auto
[ "$DSTATUS" = 429 ] && pass "even a valid request waits while limited" || die "limited valid" "HTTP $DSTATUS"

LOG="$(docker compose exec -T app cat /var/www/agentntfy_app/storage/logs/deploy.log)"
printf '%s\n' "$LOG" | jq -e -s "map(select(.run_id == 4242 and .status == 200 and .mode == \"auto\" and .sha == \"$LIVE\")) | length == 1" >/dev/null \
  && pass "deploy log names the run" || die "deploy log" "$LOG"
[ "$(printf '%s\n' "$LOG" | grep -c .)" = 9 ] && pass "one line per request (9), 429s not logged" || die "log lines" "$LOG"
case "$LOG" in *"$DEPLOY_SECRET"*|*sha256=*) die "secret or signature in the deploy log";; *) pass "no secret or signature in the log";; esac

done_suite
