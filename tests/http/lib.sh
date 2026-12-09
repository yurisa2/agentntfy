#!/usr/bin/env bash
# Shared helpers for HTTP tests. Source from a test script:
#   source "$(dirname "$0")/lib.sh"
# Requires curl and jq. Never use `php -S` for these tests: run them against
# the Docker php:8.0.10-apache stack (:8080), the Varnish proxy (:8081) or the live host.
set -euo pipefail

BASE_URL="${1:-${BASE_URL:-http://localhost:8080/agentntfy}}"
TOKEN="${2:-${TOKEN:-dev-secret-token}}"
BASE_URL="${BASE_URL%/}"
RUN_ID="$(date +%s)$RANDOM"
AUTH=(-H "Authorization: Bearer $TOKEN")
_TMP="$(mktemp -d)"
trap 'rm -rf "$_TMP"' EXIT

CHECKS=0

pass() { CHECKS=$((CHECKS + 1)); printf '  ok   %s\n' "$1"; }
die() { printf '  FAIL %s\n' "$1" >&2; [ -n "${2:-}" ] && printf '       %s\n' "$2" >&2; exit 1; }

# req METHOD PATH [curl args...] -> sets STATUS, BODY, HEADERS (files)
req() {
  local method="$1" path="$2"; shift 2
  STATUS="$(curl -s -o "$_TMP/body" -D "$_TMP/headers" -w '%{http_code}' -X "$method" "$@" "$BASE_URL$path")"
  BODY="$(cat "$_TMP/body")"
}

expect_status() { # expected description
  [ "$STATUS" = "$1" ] && pass "$2" || die "$2" "expected HTTP $1, got $STATUS; body: ${BODY:0:300}"
}

expect_status_in() { # "403 404" description
  for s in $1; do [ "$STATUS" = "$s" ] && { pass "$2"; return; }; done
  die "$2" "expected HTTP one of [$1], got $STATUS"
}

expect_header() { # header-regex description  (case-insensitive, whole header line)
  grep -iqE "^$1" "$_TMP/headers" && pass "$2" || die "$2" "header /$1/ missing; got: $(tr -d '\r' < "$_TMP/headers" | tr '\n' '|')"
}

expect_no_header() { # header-name description
  grep -iqE "^$1:" "$_TMP/headers" && die "$2" "unexpected header $1" || pass "$2"
}

expect_json() { # [-s] jq-filter expected description  (compares jq -c output; -s slurps NDJSON)
  local got slurp=()
  if [ "$1" = "-s" ]; then slurp=(-s); shift; fi
  got="$(printf '%s' "$BODY" | jq -c ${slurp[@]+"${slurp[@]}"} "$1" 2>/dev/null || echo '<invalid json>')"
  [ "$got" = "$2" ] && pass "$3" || die "$3" "jq '$1' expected $2, got $got; body: ${BODY:0:300}"
}

expect_body() { # exact-body description
  [ "$BODY" = "$1" ] && pass "$2" || die "$2" "expected body $(printf '%q' "$1"), got $(printf '%q' "$BODY")"
}

# grep in a value without a pipe: under pipefail, `printf | grep -q` fails at random when grep
# exits at the first match and printf gets SIGPIPE (seen on CI with the larger app.js).
has() { local hay="$1"; shift; grep "$@" <<<"$hay"; }

expect_body_lacks() { # substring description
  case "$BODY" in *"$1"*) die "$2" "body unexpectedly contains '$1'";; *) pass "$2";; esac
}

ndjson_count() { [ -z "$BODY" ] && echo 0 || printf '%s\n' "$BODY" | grep -c .; }

publish() { # topic body [curl args...] -> echoes message id
  local topic="$1" body="$2"; shift 2
  curl -fsS -X POST "${AUTH[@]}" "$@" --data-binary "$body" "$BASE_URL/$topic" | jq -r .id
}

cleanup_topic() { curl -s -o /dev/null -X DELETE "${AUTH[@]}" "$BASE_URL/$1" || true; }

done_suite() { printf '%s: %d checks passed\n' "$(basename "$0")" "$CHECKS"; }
