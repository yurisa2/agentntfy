#!/usr/bin/env bash
# Spec: http-routing (HEAD mirrors GET)
source "$(dirname "$0")/lib.sh"
T="head-$RUN_ID"

# head PATH [curl args...] -> sets STATUS, BODY, headers file (curl -I sends a real HEAD)
head_req() {
  local path="$1"; shift
  STATUS="$(curl -s -I -o "$_TMP/headers" -w '%{http_code}' "$@" "$BASE_URL$path")"
  BODY="$(sed -n '/^\r\{0,1\}$/,$p' "$_TMP/headers" | tr -d '\r\n')"
}

head_req "/health"
expect_status 200 "HEAD /health"
expect_header "Content-Type: application/json" "HEAD /health is JSON"
expect_body "" "HEAD /health has no body"

publish "$T" "seed" >/dev/null
head_req "/$T/json?poll=1" "${AUTH[@]}"
expect_status 200 "HEAD poll with token"
expect_header "Cache-Control: no-store, no-cache, must-revalidate, max-age=0, private" "HEAD poll carries no-store"
expect_body "" "HEAD poll has no body"

head_req "/$T/raw?poll=1" "${AUTH[@]}"
expect_status 200 "HEAD raw poll with token"

head_req "/$T/json?poll=1"
expect_status 401 "HEAD poll without token"

head_req "/"
expect_status 200 "HEAD / (dashboard)"
expect_header "Content-Type: text/html; charset=utf-8" "HEAD / is HTML"

head_req "/$T"
expect_status 200 "HEAD topic page"
expect_header "Content-Type: text/html; charset=utf-8" "HEAD topic page is HTML"

req GET "/api"; GET_STATUS="$STATUS"
head_req "/api"
expect_status "$GET_STATUS" "HEAD /api matches GET /api ($GET_STATUS)"

GHOST="ghost-$RUN_ID"
head_req "/$GHOST" "${AUTH[@]}"
head_req "/$GHOST/json?poll=1" "${AUTH[@]}"
req GET "/api/topics" "${AUTH[@]}"
expect_json "[.topics[].topic | select(. == \"$GHOST\")] | length" "0" "HEAD created no topic"

cleanup_topic "$T"
done_suite
