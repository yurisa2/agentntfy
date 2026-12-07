#!/usr/bin/env bash
# Runs every HTTP suite: tests/http/all.sh [BASE_URL] [TOKEN]
set -euo pipefail
DIR="$(cd "$(dirname "$0")" && pwd)"
for suite in "$DIR"/*.sh; do
  case "$(basename "$suite")" in lib.sh|all.sh|docker-modes.sh) continue;; esac
  echo "== $(basename "$suite")"
  bash "$suite" "$@"
done
echo "ALL HTTP SUITES PASSED"
