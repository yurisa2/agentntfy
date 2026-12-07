#!/usr/bin/env bash
# Spec: http-routing (cache bypass). Most meaningful through Varnish (:8081) or the live host.
source "$(dirname "$0")/lib.sh"
T="cache-$RUN_ID"

publish "$T" first >/dev/null
for path in "/$T/json?poll=1&since=latest" "/health" "/"; do
  if [ "$path" = "/$T/json?poll=1&since=latest" ]; then req GET "$path" "${AUTH[@]}"; else req GET "$path"; fi
  req GET "$path" "${AUTH[@]}"
  AGE="$(grep -i '^Age:' "$_TMP/headers" | tr -dc '0-9' || true)"
  [ -z "$AGE" ] || [ "$AGE" = 0 ] && pass "repeat GET $path not served from cache (Age: ${AGE:-absent})" || die "GET $path cached" "Age: $AGE"
done

req GET "/$T/json?poll=1&since=latest" "${AUTH[@]}"; expect_json .message '"first"' "first poll sees first message"
publish "$T" second >/dev/null
req GET "/$T/json?poll=1&since=latest" "${AUTH[@]}"; expect_json .message '"second"' "second poll immediately sees the new message"
expect_header "Cache-Control: no-store, no-cache, must-revalidate, max-age=0, private" "poll carries cache-bypass headers"

cleanup_topic "$T"
done_suite
