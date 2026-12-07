#!/usr/bin/env bash
# Spec: web-inspector (server side; the browser behavior is checked in task 5.4)
source "$(dirname "$0")/lib.sh"
T="ui-$RUN_ID"
SECRET="deploy-key-rotated-$RUN_ID"
BASE_PATH_ONLY="/${BASE_URL#*://*/}"; [ "$BASE_PATH_ONLY" = "/$BASE_URL" ] && BASE_PATH_ONLY=""

publish "$T" "$SECRET" -H "Title: secret-title-$RUN_ID" >/dev/null

req GET "/"
expect_status 200 "dashboard served"
expect_header "Content-Type: text/html; charset=utf-8" "HTML content type"
expect_header "Content-Security-Policy: default-src 'self'; script-src 'self'" "strict CSP"
expect_header "X-Content-Type-Options: nosniff" "nosniff"
expect_header "Cache-Control: no-store" "cache bypass on HTML"
expect_no_header "X-Powered-By" "no X-Powered-By"
expect_body_lacks "$T" "dashboard does not embed topic names"
expect_body_lacks "<script>" "no inline scripts"
expect_body_lacks "<?xml" "no <?xml"
printf '%s' "$BODY" | grep -q "data-base-path=\"$BASE_PATH_ONLY\"" && pass "data-base-path carries BASE_PATH" || die "data-base-path" "${BODY:0:400}"
printf '%s' "$BODY" | grep -q "src=\"$BASE_PATH_ONLY/assets/app.js\"" && pass "script URL prefixed with BASE_PATH" || die "script URL"
printf '%s' "$BODY" | grep -Eq ' on[a-z]+=' && die "inline event handler found" || pass "no inline event handlers"
printf '%s' "$BODY" | grep -q 'id="random-topic-btn"' && pass "random topic name control present" || die "random-topic-btn missing"

req GET "/$T"
expect_status 200 "topic inspector served"
expect_body_lacks "$SECRET" "inspector does not embed messages"
expect_body_lacks "secret-title-$RUN_ID" "inspector does not embed titles"
printf '%s' "$BODY" | grep -q "data-topic=\"$T\"" && pass "data-topic set" || die "data-topic"
printf '%s' "$BODY" | grep -q "$BASE_PATH_ONLY/$T/json?poll=1" && pass "curl snippet uses BASE_PATH" || die "curl snippet"

req GET "/bad%20name"; expect_status 400 "invalid topic page rejected"
req GET "/%3Cscript%3E"; expect_status 400 "markup in topic path rejected"

cleanup_topic "$T"
done_suite
