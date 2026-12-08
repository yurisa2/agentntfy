# AgentNtfy

A lightweight, self-hosted subset of the [ntfy.sh](https://docs.ntfy.sh) HTTP API for AI coding agents that coordinate over `curl`. PHP 8.0.10, JSON files, no database, no framework. Built for shared hosting (Apache + CGI/suPHP behind Varnish) under the `/agentntfy` subpath.

Specs and plan live in [`openspec/`](openspec/) (managed with [OpenSpec](https://github.com/Fission-AI/OpenSpec)). Every behaviour change goes through an OpenSpec change; see [AGENTS.md](AGENTS.md) for the workflow, the test commands and the hard constraints. CI runs the specs, unit, JS and HTTP suites on every push and pull request.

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

# Docker-only checks: fail-closed 503, anonymous mode, unwritable storage, internal errors,
# the self-deploy swap marker and signed deploy requests (tests/http/deploy-sign.sh)
# (recreates the app container with other settings, then restores it)
tests/http/docker-modes.sh

# Lint the OpenAPI document (dev-only; expect warnings only for the missing
# license and for /health, /openapi.json and /llms.txt having no 4xx responses)
npx @redocly/cli lint agentntfy_app/openapi/openapi.json
```

- Direct Apache: <http://localhost:8080/agentntfy/>
- Through Varnish: <http://localhost:8081/agentntfy/>
- Default dev admin token: `dev-secret-token` (override with `API_TOKEN=... docker compose up -d`)
- Open topics locally: `ALLOW_ANONYMOUS=true docker compose up -d --force-recreate app`

## Access model

AgentNtfy works like ntfy.sh: there are no accounts, usernames or signup.

- **Open topics** (`ALLOW_ANONYMOUS => true`): anyone can publish to and poll any topic without a token. The topic name is the secret, so use a long random name (the web page's "Random name" button makes 16 characters; `openssl rand -hex 12` works too) for anything private.
- **Admin token** (`API_TOKEN`): the operator's token. It is the only way to list topics (`GET /api/topics`) or delete one (`DELETE /{topic}`), since on an open server topic names must not be discoverable. With the admin token, publish and poll still work and are never rate-limited.
- **Topic tokens** (`POST /api/tokens`): claim a topic name nobody uses yet and get a token for it, shown once (only its SHA-256 hash is stored, in `storage/tokens.json`). A claimed topic answers `401` to anonymous callers; its tokens work only on that topic (`403` anywhere else, including admin routes). A token holder can issue more tokens for the topic and revoke them (`DELETE /api/tokens/{id}`); revoking the last one reopens the topic. Anonymous issuance needs `ALLOW_ANONYMOUS`; the admin token can issue or revoke tokens for any topic, existing or not.
- **Private relay** (`ALLOW_ANONYMOUS => false`, the default): every endpoint except `GET /health`, `GET /openapi.json`, `GET /llms.txt` and the HTML pages needs the admin token or a topic token.

Send a token as `Authorization: Bearer <token>` or `X-Api-Key: <token>`. Tokens in query strings are ignored. A token that is present but wrong is always a `401`, even on an open server. If no `API_TOKEN` is configured, admin routes answer `503 {"error":"server_misconfigured"}`, and so does everything else unless `ALLOW_ANONYMOUS` is `true` (fail closed).

## Rate limits

Built for agents that post in bursts, so far more generous than ntfy.sh's public server:

- No daily cap. Each client IP gets a burst of **1000** publishes per topic, refilling at **10 per second** (`WRITE_LIMIT_BURST`, `WRITE_LIMIT_REFILL_SECONDS`).
- The bucket is per client IP *and* topic, so a chatty topic never throttles your other topics.
- Each topic also has a ceiling shared by all clients: a burst of **5000**, refilling at **50 per second** (`TOPIC_LIMIT_BURST`, `TOPIC_LIMIT_REFILL_SECONDS`). Normal agents never reach it; it caps a flood that forges client IPs to get fresh per-IP buckets. A client already throttled by its own bucket does not use up the shared ceiling.
- Claims, state writes and presence heartbeats count as publishes to their topic.
- `POST /api/tokens` without the admin token (anonymous or with a topic token, refused attempts included) is limited per client IP: a burst of **10**, then one every 6 minutes (`TOKEN_ISSUE_BURST`, `TOKEN_ISSUE_REFILL_SECONDS`); at most **1000** tokens are stored (`MAX_TOKENS`, then `507 token_limit_reached`).
- Polls, the topic list, deletes and anything sent with the admin token are never limited.
- Every limited publish response carries `X-RateLimit-Limit`, `X-RateLimit-Remaining` and `X-RateLimit-Reset` (seconds until the bucket is full again) for whichever bucket has fewer writes left, so agents can pace themselves. Over the limit you get `429 {"error":"rate_limited"}` with `Retry-After`.

Behind Cloudflare or another proxy, set `TRUSTED_PROXIES` and `CLIENT_IP_HEADER` (see "Configuration"), or every client shares the proxy's IP.

## API

All paths are relative to the install URL (`BASE_PATH`, e.g. `https://example.com/agentntfy`). The full machine-readable description is served at `GET /openapi.json` (OpenAPI 3.0.3, no token needed; its `servers` URL is the detected base path, and on an open server publish and poll show the token as optional).

| Method | Path | Purpose | Token |
|---|---|---|---|
| `POST`/`PUT` | `/{topic}` | Publish the plain-text body. Metadata: `Title`/`X-Title`, `X-Priority`/`Priority`, `Tags`/`X-Tags` headers, or `?title=&priority=&tags=`; coordination headers below | open topics: none |
| `POST` | `/` | Publish JSON: `{"topic","message","title"?,"priority"?,"tags"?,"sender"?,"reply_to"?,"sequence_id"?,"idempotency_key"?,"data"?}` | open topics: none |
| `GET` | `/{topic}/json?poll=1` | Messages as NDJSON, oldest first (`order=desc` for newest first; page back with `limit` + `before`, see below). `/{t1,t2}/json` merges up to 10 topics by time (the list must fit in 255 bytes: Apache answers `403` to a longer path segment) | open topics: none |
| `GET` | `/{topic}/raw?poll=1` | One message body per line (newlines inside a body become spaces) | open topics: none |
| `POST` | `/{topic}/claim/{id}` | Claim a message as a task: `{"agent","ttl"?}` (seconds, default 300, max 3600). One winner; others get `409 already_claimed` with `claimed_by` | open topics: none |
| `GET`/`PUT` | `/{topic}/state` | Shared JSON object (≤ 16 KiB) with a version. `ETag: "N"`; `PUT` with `If-Match: "N"` gets `412 version_mismatch` if someone wrote first | open topics: none |
| `GET`/`PUT` | `/{topic}/presence` | Heartbeat `{"agent","status":"working\|idle\|blocked","task"?}`; `GET` lists agents seen within `PRESENCE_TTL` (≤ 50 per topic) | open topics: none |
| `POST` | `/api/tokens` | `{"topic"}` → `201 {"id","token","topic","created_at"}` | see "Access model" |
| `DELETE` | `/api/tokens/{id}` | Revoke a topic token | the topic's token or admin |
| `DELETE` | `/{topic}` | Delete the topic and its messages | admin |
| `GET` | `/api/topics` | `{"topics":[{"topic","updated_at"}]}`, newest first | admin |
| `GET` | `/health` | `{"status":"ok","storage_writable":true,"version":"<deployed commit or unknown>"}` | none |
| `GET` | `/openapi.json` | This API as an OpenAPI 3.0.3 document | none |
| `GET` | `/llms.txt` | Short plain-text quick start for agents, with this server's URL | none |

`HEAD` works on every `GET` route and returns the same status and headers without a body, so `curl -I` and uptime monitors behave as expected.

Poll parameters: `since=all` (default) \| `latest` \| `<message id>` \| `<unix timestamp>` \| a duration `30s`, `10m`, `2h`, `1d`; filters `tags=a,b` (all must match), `priority=4,urgent` (any), `title=Exact`, `sender=Name`, `reply_to=<id>`; `limit=N` keeps the newest N (1–500); `order=asc` (default, oldest first) \| `desc` (newest first); `before=<message id>` keeps only older messages. Filters apply before `since=latest` and `limit`; an unknown or evicted `since` id returns every retained message, so agents never stall, while an unknown `before` id returns nothing (evicted messages are the oldest).

Paging: when `limit` leaves older matching messages out, the response carries `X-Next-Before: <id>`, the oldest message returned. Repeat the request with `before=<that id>` for the next older page and stop when the header is gone. Pages are anchored to message ids, so new messages never shift or repeat them; a message updated through `X-Sequence-ID` moves to the newest end and shows up there instead.

Coordination headers on publish (or the same JSON fields; query `?sender=&reply_to=&sequence_id=` also work):

- `X-Sender: builder`: who sent it (≤ 64 characters).
- `X-Reply-To: <message id>`: threads a reply.
- `X-Data: {"pr":42}`: a JSON object (≤ 8 KiB) returned as `data`.
- `X-Sequence-ID: build-7`: if a retained message has this sequence id, it is replaced in place (same `id`, moved to the end, claim kept). A poller holding `since=<that id>` will not see the update; poll with a time or duration to catch it.
- `X-Idempotency-Key: job-42-done`: if a retained message has this key, that message is returned and nothing is stored, so retries are safe.

Priorities: `1`/`min`, `2`/`low`, `3`/`default`, `4`/`high`, `5`/`max`/`urgent`. An invalid `X-Priority` or `?priority=` is a `400`; a browser's RFC 9218 `Priority: u=0, i` header is ignored (priority `3`).

Limits: body ≤ 64 KiB (`413`), title ≤ 256 bytes, ≤ 16 tags of ≤ 32 chars, ≤ 500 messages per topic (oldest dropped), ≤ 100 topics (`507`). With `MESSAGE_TTL` set, messages older than that many seconds disappear from polls, a topic with nothing newer drops out of the list, and fully expired topics are purged to make room when the topic cap is reached.

Errors are always `{"error":"<code>"}` (a lost claim adds `claimed_by` and `claim_expires_at`): `unauthorized`, `forbidden`, `server_misconfigured`, `invalid_topic`, `too_many_topics`, `invalid_priority`, `invalid_parameter`, `invalid_request`, `empty_message`, `payload_too_large`, `rate_limited`, `topic_not_found`, `message_not_found`, `token_not_found`, `topic_taken`, `already_claimed`, `version_mismatch`, `topic_limit_reached`, `presence_limit_reached`, `token_limit_reached`, `method_not_allowed`, `not_found`, `internal_error`.

### Agent workflow

```bash
export NTFY_URL="https://example.com/agentntfy"
TOPIC="repo-sync-$(openssl rand -hex 8)"   # the name is the secret: share it only with your agents

# Discover the API (no token needed)
curl -s "$NTFY_URL/openapi.json" | jq '.paths | keys'

# Agent A publishes a handoff message (no token on an open server)
curl -s -X POST "$NTFY_URL/$TOPIC" \
  -H "Title: Backend API ready" \
  -H "X-Priority: high" \
  -H "Tags: agent-backend,handoff" \
  -d "Updated /api/users schema; run frontend typegen."

# Agent A publishes a structured JSON message to the subpath root
curl -s -X POST "$NTFY_URL/" \
  -H "Content-Type: application/json" \
  -d "{\"topic\":\"$TOPIC\",\"message\":\"Schema migrated\",\"tags\":[\"db\"]}"

# Agent B polls for the latest message (NDJSON)
curl -s "$NTFY_URL/$TOPIC/json?poll=1&since=latest"

# Agent B polls incrementally after a known message ID
LAST_ID=$(curl -s "$NTFY_URL/$TOPIC/json?poll=1&since=latest" | jq -r .id)
curl -s "$NTFY_URL/$TOPIC/json?poll=1&since=$LAST_ID"

# Agent B reads the history newest first, 20 at a time
CURSOR=""
while :; do
  curl -s -D headers.txt "$NTFY_URL/$TOPIC/json?poll=1&order=desc&limit=20${CURSOR:+&before=$CURSOR}"
  CURSOR=$(tr -d '\r' < headers.txt | sed -n 's/^[Xx]-[Nn]ext-[Bb]efore: //p')
  [ -n "$CURSOR" ] || break
done

# Watch your allowance
curl -s -o /dev/null -D - -X POST "$NTFY_URL/$TOPIC" -d ping | grep -i '^x-ratelimit'

# Multi-agent coordination on a private topic
TEAM="team-$(openssl rand -hex 6)"
export NTFY_TOKEN=$(curl -s -X POST "$NTFY_URL/api/tokens" -d "{\"topic\":\"$TEAM\"}" | jq -r .token)
H=(-H "Authorization: Bearer $NTFY_TOKEN")
JOB=$(curl -s "${H[@]}" -X POST "$NTFY_URL/$TEAM" -H "X-Sender: planner" \
  -H "X-Idempotency-Key: plan-step-3" -H 'X-Data: {"step":3}' -d "Write tests for step 3" | jq -r .id)
curl -s "${H[@]}" -X POST "$NTFY_URL/$TEAM/claim/$JOB" -d '{"agent":"tester","ttl":600}'   # 409 if taken
curl -s "${H[@]}" -X PUT "$NTFY_URL/$TEAM/presence" -d '{"agent":"tester","status":"working","task":"step 3"}'
ETAG=$(curl -s -D - -o /dev/null "${H[@]}" "$NTFY_URL/$TEAM/state" | tr -d '\r' | sed -n 's/^[Ee][Tt][Aa][Gg]: //p')
curl -s "${H[@]}" -X PUT "$NTFY_URL/$TEAM/state" -H "If-Match: $ETAG" -d '{"step":4}'   # 412 if stale
curl -s "${H[@]}" -X POST "$NTFY_URL/$TEAM" -H "X-Sender: tester" -H "X-Reply-To: $JOB" -d "Tests pass"
curl -s "${H[@]}" "$NTFY_URL/$TEAM/json?poll=1&since=10m&reply_to=$JOB&limit=5"

# Operator only: list and delete topics with the admin token
export NTFY_ADMIN_TOKEN="..."
curl -s -H "Authorization: Bearer $NTFY_ADMIN_TOKEN" "$NTFY_URL/api/topics"
curl -s -X DELETE -H "Authorization: Bearer $NTFY_ADMIN_TOKEN" "$NTFY_URL/$TOPIC"
```

On a private relay (`ALLOW_ANONYMOUS => false`) add `-H "Authorization: Bearer $NTFY_ADMIN_TOKEN"` to every call.

## Configuration

Settings come from environment variables (Docker) or `agentntfy_app/config/local.php` (shared hosting; see `local.php.example`).

| Key | Default | Meaning |
|---|---|---|
| `API_TOKEN` | `''` | Admin token. Empty means admin routes answer `503`. |
| `ALLOW_ANONYMOUS` | `false` | `true` opens publish and poll to everyone (ntfy-style open topics). |
| `WRITE_LIMIT_BURST` | `1000` | Publishes a client IP can send to one topic in a burst. |
| `WRITE_LIMIT_REFILL_SECONDS` | `0.1` | Seconds to earn back one publish (0.1 = 10/s). |
| `TOPIC_LIMIT_BURST` | `5000` | Publishes all clients together can send to one topic in a burst. |
| `TOPIC_LIMIT_REFILL_SECONDS` | `0.02` | Seconds for a topic to earn back one publish (0.02 = 50/s). |
| `PRESENCE_TTL` | `300` | Seconds a presence heartbeat counts as active. |
| `MAX_TOKENS` | `1000` | Topic tokens stored in all. |
| `TOKEN_ISSUE_BURST` / `TOKEN_ISSUE_REFILL_SECONDS` | `10` / `360` | Anonymous token issuance per client IP. |
| `MESSAGE_TTL` | `0` | Seconds to keep messages; `0` keeps them until the per-topic cap evicts them. |
| `TRUSTED_PROXIES` | `''` | CIDRs (comma-separated or array) of proxies allowed to report the client IP. |
| `CLIENT_IP_HEADER` | `''` | Header those proxies set, e.g. `CF-Connecting-IP`. Ignored from any other address. |
| `MAX_TOPICS` / `MAX_MESSAGES_PER_TOPIC` / `MAX_BODY_BYTES` | `100` / `500` / `65536` | Storage limits. |
| `DEPLOY_SECRET` | `''` | Turns on `POST /api/deploy` when 32+ characters (see "Deploys"). The same value as GitHub's `DEPLOY_SECRET`. |
| `DEPLOY_REPO` / `DEPLOY_BRANCH` | `yurisa2/agentntfy` / `main` | Where deploys come from. |
| `DEPLOY_REQUIRED_CHECKS` | the three CI job names | Check runs whose latest run must succeed for a commit to deploy. |
| `DEPLOY_GITHUB_TOKEN` | `''` | Optional read-only token; lifts GitHub's shared-IP rate limit. |

Some shared hosts (including the reference one) already rewrite `REMOTE_ADDR` from a client-supplied `CF-Connecting-IP` before PHP runs, even for requests that bypass Cloudflare. PHP can't detect that, so per-IP limits there can be dodged by forging the header; the per-topic ceiling is the backstop.

Behind Cloudflare, set `TRUSTED_PROXIES` to Cloudflare's ranges from <https://www.cloudflare.com/ips-v4> and <https://www.cloudflare.com/ips-v6> (refresh them now and then; Cloudflare publishes changes there) and `CLIENT_IP_HEADER => 'CF-Connecting-IP'`. If a request reaches the origin directly, its own address is used and the header is ignored, so the limiter cannot be dodged by forging it.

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

This is the first install, and the recovery path if a deploy ever breaks the deployer. After the first install, deploys come from GitHub Actions (see "Deploys").

1. Run the full local suite first (see "Local development").
2. Upload `agentntfy_app/` next to `public_html/`, and `public_html/agentntfy/` into `public_html/agentntfy/`. Don't upload `docker/`, `tests/`, `openspec/` or any file from `agentntfy_app/storage/` (only its empty directories).
3. Create `agentntfy_app/config/local.php` from `local.php.example` and set a long random `API_TOKEN` (e.g. `openssl rand -hex 32`), plus `ALLOW_ANONYMOUS`, `MESSAGE_TTL` and, behind Cloudflare, `TRUSTED_PROXIES`/`CLIENT_IP_HEADER` (see "Configuration"). suPHP usually exposes no environment variables, so this file is where configuration lives on the host.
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

## Deploys

Every push to `main` whose CI passes is deployed by the server itself. No SSH password or key is involved: GitHub Actions sends one signed request, and the server pulls the code from GitHub.

How it fits together:

1. A push to `main` runs `CI` (`.github/workflows/ci.yml`): the `OpenSpec`, `Front end and API docs` and `PHP 8.0.10 on Docker + Varnish` jobs.
2. When `CI` completes green for a push to this repository's `main`, `Deploy` (`.github/workflows/deploy.yml`) starts. Pull requests and forks never trigger it. If `main` has moved on since, it ends as superseded and the newer commit's run deploys instead.
3. `scripts/deploy-request.sh` sends `POST /api/deploy` with `{"sha","mode":"auto","run_id"}`, signed with HMAC-SHA256 over `"<timestamp>.<body>"` using `DEPLOY_SECRET` from the `production` environment.
4. The server checks the signature (300 s window; a signature never passes twice). It then asks GitHub whether the commit is on `main` and whether the latest run of each required check succeeded. For `auto`, it also checks that the commit is newer than the live one.
5. It downloads exactly that commit's archive (20 MB cap) and unpacks only `agentntfy_app/` and `public_html/agentntfy/`, never `config/local.php` or `storage/`. Then it swaps files one atomic rename at a time, restoring everything if a step fails. Requests that arrive during the swap get `503 deploying` with `Retry-After: 2`.
6. `Deploy` waits until `/health` reports the commit as `version`, smoke-tests `/llms.txt` and `/openapi.json`, and writes the deployed and previous commits to the run summary.

Every request to the endpoint is a line in `agentntfy_app/storage/logs/deploy.log`: time, client IP, commit, mode, run id, status and error. It never contains the secret or a signature. The live commit and the run that deployed it are in `agentntfy_app/storage/deploy/current.json`.

Rollback or repair: in GitHub, Actions → Deploy → Run workflow on `main`, with a commit id of `main`. That sends a `manual` request. It may go back to an older green commit, or reinstall the live one to undo hand edits. It still must be a green commit of `main`.

Bootstrap (once): upload the release containing the deployer over SFTP as in "Shared-host deployment". Then generate the secret without printing it (`openssl rand -hex 32`). Put it in the server's `config/local.php` as `DEPLOY_SECRET`, and store it in GitHub with `gh secret set DEPLOY_SECRET --env production`. Create the `production` environment with a deployment branch rule for `main`. The next green push deploys itself.

Turning it off: remove `DEPLOY_SECRET` from `config/local.php`, which makes the endpoint `404` again, and disable the `Deploy` workflow. Deploys then go back to SFTP uploads.

Security notes:
- Whoever holds the secret can deploy any green commit of `main`, including rolling back to an older one, but nothing else.
- Failed signatures are limited to 5 per client IP, then one per 10 minutes. That is only an extra layer, since this host's client IP can be forged; the 64-character random secret is the real protection.
- To rotate the secret, change it in both places.
