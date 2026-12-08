#!/usr/bin/env bash
# Sends one signed self-deploy request (self-deploy spec) and prints the server's JSON.
#
#   DEPLOY_SECRET=... scripts/deploy-request.sh <base-url> <sha> [auto|manual] [run-id]
#
# <base-url> is the app root, e.g. https://www.sa2.com.br/agentntfy
# The signature is HMAC-SHA256 over "<timestamp>.<raw body>" keyed with DEPLOY_SECRET.
# The secret is read from the environment only (never an argument, never printed).
# DEPLOY_TIMESTAMP overrides the timestamp (tests use it to resend an identical request).
#
# Exit status: 0 for HTTP 200, 2 for HTTP 502 (worth retrying, signed afresh), 1 otherwise.
# Used by .github/workflows/deploy.yml and tests/http/deploy-sign.sh.
set -euo pipefail

usage() { echo "usage: DEPLOY_SECRET=... $0 <base-url> <40-hex sha> [auto|manual] [run-id]" >&2; exit 1; }
[ $# -ge 2 ] || usage
base="${1%/}"
sha="$2"
mode="${3:-auto}"
run_id="${4:-}"

[ -n "${DEPLOY_SECRET:-}" ] || { echo "DEPLOY_SECRET is not set" >&2; exit 1; }
[[ "$sha" =~ ^[0-9a-f]{40}$ ]] || { echo "sha must be 40 lowercase hex characters" >&2; exit 1; }
[[ "$mode" == auto || "$mode" == manual ]] || { echo "mode must be auto or manual" >&2; exit 1; }
[[ -z "$run_id" || "$run_id" =~ ^[1-9][0-9]{0,18}$ ]] || { echo "run-id must be a positive integer" >&2; exit 1; }

body="{\"sha\":\"$sha\",\"mode\":\"$mode\""
[ -n "$run_id" ] && body="$body,\"run_id\":$run_id"
body="$body}"
ts="${DEPLOY_TIMESTAMP:-$(date +%s)}"

signature="sha256=$(DEPLOY_SIGN_INPUT="$ts.$body" python3 -I -c '
import hashlib, hmac, os
print(hmac.new(os.environ["DEPLOY_SECRET"].encode(), os.environ["DEPLOY_SIGN_INPUT"].encode(), hashlib.sha256).hexdigest())
')"

out="$(mktemp)"
trap 'rm -f "$out"' EXIT
status="$(curl -sS -o "$out" -w '%{http_code}' --max-time 150 -X POST \
  -H 'Content-Type: application/json' \
  -H 'User-Agent: agentntfy-deploy/1' \
  -H "X-Deploy-Timestamp: $ts" \
  -H "X-Deploy-Signature: $signature" \
  --data-binary "$body" "$base/api/deploy" || echo 000)"

cat "$out"
[ -s "$out" ] && [ "$(tail -c 1 "$out" | od -An -c | tr -d ' ')" != '\n' ] && echo
echo "HTTP $status" >&2
case "$status" in
  200) exit 0 ;;
  502) exit 2 ;;
  *) exit 1 ;;
esac
