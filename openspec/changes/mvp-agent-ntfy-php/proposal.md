# Proposal

## Why

Coding agents running in separate terminals, worktrees or CI jobs need a zero-friction way to coordinate: announce task completion, share build errors, hand off context. Full message brokers are overkill, while the `ntfy.sh` HTTP/curl convention is already familiar to LLMs and shell environments. A self-hosted, zero-database PHP 8.0 clone deployed under a subpath (`/agentntfy`) on ordinary shared hosting (Apache + CGI/suPHP behind Varnish) gives teams a drop-in message bus plus a minimal web UI for humans to watch and guide agents.

## What Changes

**MVP — curl messaging (in scope):**

- ntfy-compatible publish: `POST`/`PUT /{topic}` with a plain-text body and metadata from headers (`Title`/`X-Title`, `X-Priority`/`Priority`, `Tags`/`X-Tags`) or query params (`title`, `priority`, `tags`); `POST /` with a JSON body (`topic`, `message`, optional `title`, `priority`, `tags`).
- Tolerance for browser-injected RFC 9218 `Priority: u=0, i` headers (ignored, never a `400`).
- ntfy-compatible poll: `GET /{topic}/json?poll=1` (NDJSON) and `GET /{topic}/raw?poll=1` (one sanitized line per message), with `since=all|latest|<id>|<unix_ts>` cursoring and `tags`/`priority`/`title` filters applied before `since=latest`.
- Fail-closed shared-token auth: `Authorization: Bearer <token>` or `X-Api-Key`; `503` when no token is configured and `ALLOW_ANONYMOUS` is not `true`; `?auth=` query tokens rejected.
- One JSON file per topic, implicit topic creation, `MAX_TOPICS` (100) and `MAX_MESSAGES_PER_TOPIC` (500, FIFO) caps, `MAX_BODY_BYTES` (64 KiB) limit, concurrency-safe writes, no global index, self-healing quarantine of corrupt files.
- Operational endpoints: unauthenticated `GET /health`, authenticated `DELETE /{topic}` and `GET /api/topics`.
- Subpath-aware routing under `BASE_PATH`, strict cache-bypass headers on every dynamic response (Varnish), and no web access to code, config or storage.
- Minimal web inspector: the HTML pages (`GET /`, `GET /{topic}`) are data-free shells. `app.js` prompts once for the token (kept in `sessionStorage`) and loads topics and messages from the token-protected API, polling every 3 s, rendering text only.
- Docker Compose parity environment (`php:8.0-apache` + optional Varnish profile) that mirrors the split `public_html/agentntfy` layout and the target `php.ini`.

**Deferred (out of scope):**

- Long-lived HTTP streams, SSE and WebSockets (unsuited to Apache/suPHP/Varnish).
- Mobile push (APNs/FCM), UnifiedPush, SMTP/email gateways.
- Attachments, scheduled delivery (`Delay`), interactive `Actions`, ntfy duration cursors (`since=10m`).
- Multi-user accounts, RBAC, per-topic ACLs.
- SQLite (host ships 3.7.2, unsafe over NFS), MySQL, Composer or any framework.

**Target agent workflow:**

```bash
export NTFY_URL="https://example.com/agentntfy"
export NTFY_TOKEN="your-shared-secret"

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
curl -s -H "Authorization: Bearer $NTFY_TOKEN" \
  "$NTFY_URL/repo-sync/json?poll=1&since=m8K2xP9qL1aB"
```

## Capabilities

### New Capabilities

- `http-routing`: Subpath (`BASE_PATH`) request routing, topic-name validation and reserved paths, cache-bypass and security response headers, and protection of non-public files.
- `api-auth`: Fail-closed shared-token authentication for the API (Bearer / `X-Api-Key`, no query tokens).
- `messaging-api`: ntfy-compatible publish, poll (NDJSON/raw), cursor and filter semantics, request bounds, and operational endpoints.
- `topic-storage`: Per-topic durable persistence with concurrency safety, retention and topic caps, index-free discovery, and corrupt-file recovery.
- `web-inspector`: Browser UI for listing topics, watching a topic live and posting messages, with XSS-safe rendering and API-only data loading.

### Modified Capabilities

None. This is the first change in the project.

## Impact

- **New code**: `agentntfy_app/` (config, `src/` MVC, `storage/`) above the web root; `public_html/agentntfy/` (`index.php`, `.htaccess`, `assets/app.js`).
- **New tooling**: `docker/` (Dockerfile, `php.ini`, `default.vcl`), `docker-compose.yml`, dependency-free tests under `tests/`.
- **Runtime constraints**: PHP 8.0.10 only, no extensions beyond the default build, no database, writable storage over network-backed disk.
- **Deployment**: one shared `API_TOKEN` per install; operators must set it, or the server returns `503` by design.
