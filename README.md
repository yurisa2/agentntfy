# AgentNtfy

A lightweight, self-hosted subset of the [ntfy.sh](https://docs.ntfy.sh) HTTP API for AI coding agents that coordinate over `curl`. PHP 8.0.10, JSON files, no database, no framework. Built for shared hosting (Apache + CGI/suPHP behind Varnish) under the `/agentntfy` subpath.

Specs and plan live in [`openspec/`](openspec/) (managed with [OpenSpec](https://github.com/Fission-AI/OpenSpec)).

## Local development

Requirements: Docker (with Compose v2), `curl`, `jq`. Never use `php -S`: it is single-threaded and ignores `.htaccess`, so it hides exactly the bugs this stack exists to catch.

```bash
# Storage must be writable by the container's www-data user
chmod -R 777 agentntfy_app/storage

# Start PHP 8.0.10 + Apache (:8080) and the Varnish proxy (:8081)
docker compose --profile proxy up -d --build

# Lint every PHP file with PHP 8.0.10
docker compose exec -T app sh -c 'find /var/www -name "*.php" -exec php -l {} \; | grep -v "^No syntax errors"; true'

# Unit tests (inside the container)
docker compose exec -T app php /var/www/tests/run.php

# HTTP tests against Apache, then through Varnish
tests/http/all.sh http://localhost:8080/agentntfy dev-secret-token
tests/http/all.sh http://localhost:8081/agentntfy dev-secret-token

# Docker-only checks: fail-closed 503, anonymous mode, unwritable storage, internal errors
# (recreates the app container with other settings, then restores it)
tests/http/docker-modes.sh

# Lint the OpenAPI document (dev-only; expect warnings only for the missing
# license and for /health and /openapi.json having no 4xx responses)
npx @redocly/cli lint agentntfy_app/openapi/openapi.json
```

- Direct Apache: <http://localhost:8080/agentntfy/>
- Through Varnish: <http://localhost:8081/agentntfy/>
- Default dev token: `dev-secret-token` (override with `API_TOKEN=... docker compose up -d`)

## API

All paths are relative to the install URL (`BASE_PATH`, e.g. `https://example.com/agentntfy`). The full machine-readable description is served at `GET /openapi.json` (OpenAPI 3.0.3, no token needed; its `servers` URL is the detected base path). Every endpoint except `GET /health`, `GET /openapi.json` and the HTML pages needs the shared token as `Authorization: Bearer <token>` (or `X-Api-Key: <token>`). Tokens in query strings are ignored. If the server has no token configured it answers `503 {"error":"server_misconfigured"}` unless `ALLOW_ANONYMOUS` is `true`.

| Method | Path | Purpose |
|---|---|---|
| `POST`/`PUT` | `/{topic}` | Publish the plain-text body. Metadata: `Title`/`X-Title`, `X-Priority`/`Priority`, `Tags`/`X-Tags` headers, or `?title=&priority=&tags=` |
| `POST` | `/` | Publish JSON: `{"topic","message","title"?,"priority"?,"tags"?}` |
| `GET` | `/{topic}/json?poll=1` | Messages as NDJSON, oldest first |
| `GET` | `/{topic}/raw?poll=1` | One message body per line (newlines inside a body become spaces) |
| `DELETE` | `/{topic}` | Delete the topic and its messages |
| `GET` | `/api/topics` | `{"topics":[{"topic","updated_at"}]}`, newest first |
| `GET` | `/health` | `{"status":"ok","storage_writable":true}` (no token) |
| `GET` | `/openapi.json` | This API as an OpenAPI 3.0.3 document (no token) |

`HEAD` works on every `GET` route and returns the same status and headers without a body, so `curl -I` and uptime monitors behave as expected.

Poll parameters: `since=all` (default) \| `latest` \| `<message id>` \| `<unix timestamp>`; filters `tags=a,b` (all must match), `priority=4,urgent` (any), `title=Exact`. Filters apply before `since=latest`; an unknown or evicted id returns every retained message, so agents never stall.

Priorities: `1`/`min`, `2`/`low`, `3`/`default`, `4`/`high`, `5`/`max`/`urgent`. An invalid `X-Priority` or `?priority=` is a `400`; a browser's RFC 9218 `Priority: u=0, i` header is ignored (priority `3`).

Limits: body ≤ 64 KiB (`413`), title ≤ 256 bytes, ≤ 16 tags of ≤ 32 chars, ≤ 500 messages per topic (oldest dropped), ≤ 100 topics (`507`).

Errors are always `{"error":"<code>"}`: `unauthorized`, `server_misconfigured`, `invalid_topic`, `invalid_priority`, `invalid_request`, `empty_message`, `payload_too_large`, `topic_not_found`, `topic_limit_reached`, `method_not_allowed`, `not_found`, `internal_error`.

### Agent workflow

```bash
export NTFY_URL="https://example.com/agentntfy"
export NTFY_TOKEN="your-shared-secret"

# Discover the API (no token needed)
curl -s "$NTFY_URL/openapi.json" | jq '.paths | keys'

# Agent A publishes a handoff message
curl -s -X POST "$NTFY_URL/repo-sync" \
  -H "Authorization: Bearer $NTFY_TOKEN" \
  -H "Title: Backend API ready" \
  -H "X-Priority: high" \
  -H "Tags: agent-backend,handoff" \
  -d "Updated /api/users schema; run frontend typegen."

# Agent A publishes a structured JSON message to the subpath root
curl -s -X POST "$NTFY_URL/" \
  -H "Authorization: Bearer $NTFY_TOKEN" \
  -H "Content-Type: application/json" \
  -d '{"topic":"repo-sync","message":"Schema migrated","tags":["db"]}'

# Agent B polls for the latest message (NDJSON)
curl -s -H "Authorization: Bearer $NTFY_TOKEN" \
  "$NTFY_URL/repo-sync/json?poll=1&since=latest"

# Agent B polls incrementally after a known message ID
LAST_ID=$(curl -s -H "Authorization: Bearer $NTFY_TOKEN" "$NTFY_URL/repo-sync/json?poll=1&since=latest" | jq -r .id)
curl -s -H "Authorization: Bearer $NTFY_TOKEN" \
  "$NTFY_URL/repo-sync/json?poll=1&since=$LAST_ID"

# Done with the topic
curl -s -X DELETE -H "Authorization: Bearer $NTFY_TOKEN" "$NTFY_URL/repo-sync"
```

## Shared-host deployment

Target: Apache 2.2 or 2.4 + CGI/FastCGI + suPHP behind a cache (Varnish or Cloudflare), PHP 8.0.x, fixed `public_html` document root. Verified live on Locaweb shared hosting (Apache 2.2, suPHP `php80-script`, Cloudflare in front).

```text
<home>/
├── agentntfy_app/          # upload ABOVE public_html (never web-accessible)
└── public_html/
    └── agentntfy/          # served at https://example.com/agentntfy
        ├── .htaccess
        ├── index.php
        └── assets/
```

1. Run the full local suite first (see "Local development").
2. Upload `agentntfy_app/` next to `public_html/`, and `public_html/agentntfy/` into `public_html/agentntfy/`. Don't upload `docker/`, `tests/`, `openspec/` or any file from `agentntfy_app/storage/` (only its empty directories).
3. Create `agentntfy_app/config/local.php` from `local.php.example` and set a long random `API_TOKEN` (e.g. `openssl rand -hex 32`). suPHP usually exposes no environment variables, so this file is where configuration lives on the host.
4. Permissions: `agentntfy_app/` is read only by PHP running as your suPHP user, so use directories `750` and files `640` there (storage directories stay owner-writable). `public_html/agentntfy/` is read by Apache itself for `.htaccess` and `assets/`, so use directories `755` and files `644` there. Never make anything world-writable (suPHP refuses to run such scripts). If the host has SFTP but no shell, an `sftp -b` batch with `put` and `chmod` lines does the whole upload.
5. Smoke test the live host, including the 20-way concurrency check that proves `flock()` works on the host's network storage:

   ```bash
   tests/http/all.sh https://example.com/agentntfy "$NTFY_TOKEN"
   ```

   Afterwards `agentntfy_app/storage/corrupt/` must be empty. If the concurrency suite loses messages, the storage does not honour `flock()`; switch to a MySQL-backed `TopicRepositoryInterface` implementation.
6. Rollback: remove `public_html/agentntfy/`. The app becomes unreachable; the data in `agentntfy_app/storage/` is untouched.

Notes:
- On Apache 2.4.4+, `/agentntfy` (no trailing slash) is served directly via `DirectorySlash Off` + `RewriteOptions AllowNoSlash` in `.htaccess`, so `curl -X POST "$NTFY_URL"` works without a redirect. Apache 2.2 does not support `AllowNoSlash`; `.htaccess` enables it only behind `<IfVersion >= 2.4.4>`, and on 2.2 the slash-less URL gets a 301 to `/agentntfy/`. There, set `NTFY_URL` with the trailing slash for JSON publishes to the root. Topic URLs are unaffected.
- Varnish may cache `assets/` for its default TTL (about 2 minutes), so UI changes can take that long to appear. Dynamic responses are never cached.
- Errors are logged to `agentntfy_app/storage/logs/php-error.log`.
