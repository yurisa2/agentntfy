#!/usr/bin/env bash
# Spec: api-auth (token-configured mode). See docker-modes.sh for 503/anonymous modes.
source "$(dirname "$0")/lib.sh"
T="auth-$RUN_ID"

req POST "/$T" -d nope; expect_status 401 "publish without token"; expect_json . '{"error":"unauthorized"}' "401 body"
expect_header "WWW-Authenticate: Bearer" "401 advertises Bearer"
req GET "/$T/json?poll=1" -H "Authorization: Bearer wrong"; expect_status 401 "poll with wrong token"
req GET "/$T/raw?poll=1"; expect_status 401 "raw poll without token"
req DELETE "/$T"; expect_status 401 "delete without token"
req GET "/api/topics"; expect_status 401 "topic list without token"
req POST "/" -H 'Content-Type: application/json' -d "{\"topic\":\"$T\",\"message\":\"x\"}"; expect_status 401 "JSON publish without token"
req GET "/$T/json?poll=1&auth=$TOKEN"; expect_status 401 "?auth= query token ignored"
req GET "/$T/json?poll=1" -H "Authorization: Basic $(printf 'x:%s' "$TOKEN" | base64)"; expect_status 401 "Basic auth not accepted"

req POST "/$T" "${AUTH[@]}" -d hi; expect_status 200 "publish with Bearer token"
req GET "/$T/json?poll=1" -H "X-Api-Key: $TOKEN"; expect_status 200 "poll with X-Api-Key"
req GET "/$T/json?poll=1" -H "authorization: bearer $TOKEN"; expect_status 200 "scheme and header name are case-insensitive"

req GET "/health"; expect_status 200 "health is public"
req GET "/"; expect_status 200 "dashboard shell is public"
req GET "/$T"; expect_status 200 "topic shell is public"; expect_body_lacks ">hi<" "topic shell carries no message content"
req GET "/assets/app.js"; expect_status 200 "assets are public"

cleanup_topic "$T"
done_suite
