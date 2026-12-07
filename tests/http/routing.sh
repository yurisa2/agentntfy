#!/usr/bin/env bash
# Spec: http-routing
source "$(dirname "$0")/lib.sh"
T="routing-$RUN_ID"

req GET ""; expect_status 200 "GET /agentntfy (no slash) serves the root, no redirect"
req GET "/"; expect_status 200 "GET /agentntfy/ serves the root"
req POST "" "${AUTH[@]}" -H 'Content-Type: application/json' --data-binary "{\"topic\":\"$T\",\"message\":\"root\"}"
expect_status 200 "POST /agentntfy (no slash) JSON publish works"
req GET "/assets/app.js"; expect_status 200 "static asset served under subpath"

req GET "/.htaccess"; expect_status_in "403 404" "dotfile not served"
req GET "/storage/topics/test.json"; expect_status_in "403 404" "storage path not served"
req GET "/assets/x.json"; expect_status_in "403 404" ".json file not served"

req POST "/..%2Fconfig" "${AUTH[@]}" --path-as-is -d x; expect_status_in "400 404" "encoded traversal rejected"
req POST "/a.b" "${AUTH[@]}" -d x; expect_status 400 "invalid character rejected"; expect_json . '{"error":"invalid_topic"}' "invalid topic error body"
req POST "/health" "${AUTH[@]}" -d hi; expect_status 400 "reserved name 'health' rejected"; expect_json .error '"invalid_topic"' "reserved name error code"
req POST "/api" "${AUTH[@]}" -d hi; expect_status 400 "reserved name 'api' rejected"

req POST "/$(printf %s "$T" | tr a-z A-Z)" "${AUTH[@]}" -d upper; expect_status 200 "mixed-case topic accepted"; expect_json .topic "\"$T\"" "topic normalized to lowercase"

req PATCH "/$T" "${AUTH[@]}"; expect_status 405 "unsupported method"; expect_json . '{"error":"method_not_allowed"}' "405 error body"

CC='Cache-Control: no-store, no-cache, must-revalidate, max-age=0, private'
for p in "/health" "/$T/json?poll=1" "/$T/raw?poll=1" "/" "/$T" "/a.b"; do
  if [[ "$p" == "/health" || "$p" == "/" || "$p" == "/$T" ]]; then req GET "$p"; else req GET "$p" "${AUTH[@]}"; fi
  expect_header "$CC" "cache-bypass Cache-Control on GET $p"
  expect_header "Pragma: no-cache" "Pragma on GET $p"
  expect_header "Expires: 0" "Expires on GET $p"
  expect_no_header "X-Powered-By" "no X-Powered-By on GET $p"
done
req POST "/$T" -d unauth; expect_header "$CC" "cache-bypass headers on 401 error"

cleanup_topic "$T"
done_suite
