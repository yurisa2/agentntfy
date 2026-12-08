#!/usr/bin/env bash
# Runs every HTTP suite: tests/http/all.sh [BASE_URL] [TOKEN]
# docker-modes.sh restarts the container, and deploy-sign.sh needs one started with a
# DEPLOY_SECRET (docker-modes.sh runs it), so neither belongs to this run.
set -euo pipefail
DIR="$(cd "$(dirname "$0")" && pwd)"
for suite in "$DIR"/*.sh; do
  case "$(basename "$suite")" in lib.sh|all.sh|docker-modes.sh|deploy-sign.sh) continue;; esac
  echo "== $(basename "$suite")"
  bash "$suite" "$@"
done
echo "ALL HTTP SUITES PASSED"
