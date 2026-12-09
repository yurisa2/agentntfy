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
printf '%s' "$BODY" | grep -qE "src=\"$BASE_PATH_ONLY/assets/app.js\\?v=[0-9]+\"" && pass "script URL prefixed with BASE_PATH and versioned" || die "script URL"
printf '%s' "$BODY" | grep -qE "href=\"$BASE_PATH_ONLY/assets/style.css\\?v=[0-9]+\"" && pass "stylesheet URL versioned" || die "stylesheet URL"
printf '%s' "$BODY" | grep -qE "src=\"$BASE_PATH_ONLY/assets/format.js\\?v=[0-9]+\"" && pass "format.js URL versioned" || die "format.js URL"
printf '%s' "$BODY" | tr '\n' ' ' | grep -qE "assets/format.js[^>]*defer></script>[[:space:]]*<script src=\"[^\"]*assets/app.js" && pass "format.js loads before app.js" || die "format.js order"
printf '%s' "$BODY" | grep -qE "data-ct1-src=\"$BASE_PATH_ONLY/assets/ct1.js\\?v=[0-9]+\"" && pass "ct1.js URL versioned" || die "ct1.js URL"
printf '%s' "$BODY" | grep -Eq ' on[a-z]+=' && die "inline event handler found" || pass "no inline event handlers"
printf '%s' "$BODY" | grep -q 'id="random-topic-btn"' && pass "random topic name control present" || die "random-topic-btn missing"
for needle in 'id="token-state"' 'id="token-set-btn"' 'id="token-clear-btn" class="secondary" hidden' 'id="token-form" class="token-form" hidden' 'id="token-cancel-btn"'; do
  printf '%s' "$BODY" | grep -qF "$needle" && pass "token control has $needle" || die "token control lacks $needle"
done

req GET "/$T"
expect_status 200 "topic inspector served"
expect_body_lacks "$SECRET" "inspector does not embed messages"
expect_body_lacks "secret-title-$RUN_ID" "inspector does not embed titles"
printf '%s' "$BODY" | grep -q "data-topic=\"$T\"" && pass "data-topic set" || die "data-topic"
printf '%s' "$BODY" | grep -q "$BASE_PATH_ONLY/$T/json?poll=1" && pass "curl snippet uses BASE_PATH" || die "curl snippet"
printf '%s' "$BODY" | grep -q "$BASE_PATH_ONLY/llms.txt" && pass "snippet points agents to llms.txt" || die "llms.txt snippet"
printf '%s' "$BODY" | grep -q "$BASE_PATH_ONLY/$T/claim/MESSAGE_ID" && pass "claim snippet present" || die "claim snippet"
printf '%s' "$BODY" | grep -q 'placeholder="Admin or topic token (optional)"' && pass "token field accepts topic tokens" || die "token label"
expect_body_lacks "<script>" "topic page has no inline scripts"
printf '%s' "$BODY" | grep -q 'id="poll-status" class="badge status" data-state="idle"' && pass "status starts idle with a state" || die "poll-status state"
FLAT=$(printf '%s' "$BODY" | tr '\n' ' ')
printf '%s' "$FLAT" | grep -qE '<details id="compose" class="compose">[[:space:]]*<summary>Post a message</summary>' && pass "post form is a Post a message disclosure" || die "compose disclosure"
printf '%s' "$FLAT" | grep -qE 'id="compose".*id="publish-form".*id="messages-feed"' && pass "compose comes before the feed" || die "compose order"
printf '%s' "$FLAT" | grep -qE 'class="cheatsheet".*id="compose"' && pass "snippets come before compose" || die "snippet order"
for g in start publish claim poll; do
  printf '%s' "$BODY" | grep -q "data-copy-target=\"snippet-$g\"" && printf '%s' "$BODY" | grep -q "<pre id=\"snippet-$g\">" \
    && pass "copy button for the $g snippet" || die "copy button $g"
done
[ "$(printf '%s' "$BODY" | grep -o 'data-copy-target=' | wc -l | tr -d ' ')" = 4 ] && pass "four copy buttons" || die "copy button count"
printf '%s' "$BODY" | grep -q "$BASE_PATH_ONLY/$T\" \\\\" && pass "publish snippet uses BASE_PATH" || die "publish snippet"

req GET "/assets/format.js"
expect_status 200 "format.js served"
expect_body_lacks "innerHTML" "format.js never uses innerHTML"
expect_body_lacks "toLocale" "format.js uses no locale formatting"

req GET "/assets/app.js"
expect_status 200 "app.js served"
expect_body_lacks "toLocale" "app.js uses no locale time formatting"
expect_body_lacks "Intl.DateTimeFormat" "app.js uses no Intl date formatting"
printf '%s' "$BODY" | grep -qF "AgentNtfyFormat" && pass "app.js formats times with format.js" || die "app.js lacks AgentNtfyFormat"
expect_body_lacks "innerHTML" "app.js never uses innerHTML"
expect_body_lacks "'Human'" "message kind Human renamed to Text"
expect_body_lacks ".title =" "no hover-only titles on badges"
for needle in "text: 'Text'" "kind-' + kind" "'from ' + msg.sender" "' until ' + until" "JSON.stringify(msg.data, null, 2)" "agentntfy_compose_open" "IntersectionObserver" "navigator.clipboard.writeText" "data-copy-target" "setStatus('offline'" "setStatus('live'" "No messages yet." "Token set" "Set token"; do
  printf '%s' "$BODY" | grep -qF "$needle" && pass "app.js has $needle" || die "app.js lacks $needle"
done
expect_body_lacks "insertAdjacentHTML" "app.js never inserts HTML"
for needle in "'limit=' + PAGE_SIZE" "'&before='" "X-Next-Before" "agentntfy_feed_order" "Load older" "Newest first" "agentntfy_topic_sort" "Show more"; do
  printf '%s' "$BODY" | grep -qF "$needle" && pass "app.js has $needle" || die "app.js lacks $needle"
done
for field in sender reply_to claimed_by claim_expires_at; do
  printf '%s' "$BODY" | grep -q "msg.$field" && pass "app.js renders $field" || die "app.js lacks $field"
done

req GET "/"
printf '%s' "$BODY" | grep -q '<label for="topic-sort">Sort</label>' && pass "dashboard sort control is labelled" || die "dashboard sort label"
for opt in updated-desc updated-asc name-asc name-desc; do
  printf '%s' "$BODY" | grep -q "<option value=\"$opt\">" && pass "sort option $opt" || die "sort option $opt"
done
printf '%s' "$BODY" | grep -q 'id="topics-more" hidden' && pass "Show more hidden until needed" || die "Show more button"

req GET "/bad%20name"; expect_status 400 "invalid topic page rejected"
req GET "/%3Cscript%3E"; expect_status 400 "markup in topic path rejected"

cleanup_topic "$T"
done_suite
