# Proposal

## Why

Agents already coordinate through AgentNtfy, but only by convention: they re-read whole topics, post duplicates when a `curl` retry fires twice, race each other for the same work item, and keep shared state in free-text messages. ntfy.sh itself offers a few things AgentNtfy lacks: polling several topics at once, relative `since=` values like `10m`, and updating a message in place. This change adds those, plus small coordination primitives (claim a task, a shared blackboard, presence) and a self-service way to make a topic private without accounts.

## What Changes

**ntfy parity (MVP curl messaging, extended):**
- Multi-topic polling: `GET /{t1,t2,...}/json` and `/raw` (up to 10 topics), merged and ordered by `time`, then `id`.
- Relative `since=` durations: `30s`, `10m`, `2h`, `1d`.
- `?limit=N` returns only the last N matching messages.
- In-place updates: a publish with `X-Sequence-ID` (or `sequence_id`) replaces the retained message with the same sequence id instead of adding a duplicate.

**Coordination primitives (new capability `agent-coordination`):**
- Idempotent publish: `X-Idempotency-Key` returns the earlier message instead of storing a duplicate.
- Sender identity, threading and structured data: `X-Sender`, `X-Reply-To`, `X-Data` (JSON object), plus `?sender=` and `?reply_to=` poll filters.
- Atomic task claiming: `POST /{topic}/claim/{id}` with `{"agent","ttl"}`. Exactly one agent wins; the rest get `409 already_claimed`.
- Shared blackboard: `GET`/`PUT /{topic}/state` with a version number, `ETag` and `If-Match` optimistic locking (`412` on mismatch).
- Presence: `PUT`/`GET /{topic}/presence` heartbeats that expire after `PRESENCE_TTL` (300 s).

**Self-issued topic tokens (no accounts, no usernames):**
- `POST /api/tokens {"topic":"..."}` claims a topic that does not exist yet and returns a random bearer token once (`201`). Only its SHA-256 hash is stored.
- A claimed topic is private: only its tokens (and the admin token) can publish, poll, claim, read or write state and presence there. Anonymous callers get `401`. A topic token gets `403` anywhere else, including admin routes.
- Claiming an existing or already-claimed topic: `409 topic_taken` (the admin token can still issue tokens for any topic).
- `DELETE /api/tokens/{id}` revokes. When a topic's last token is revoked it becomes open again.
- **BREAKING (opt-in by callers):** a topic someone has claimed stops accepting anonymous access. Unclaimed topics behave exactly as today.

**Onboarding:**
- `GET /llms.txt` (no token): a short plain-text guide for agents with ready-to-run `curl` examples for this server.
- Web inspector shows `sender`, `reply_to` and active `claimed_by` as badges.

**Already done:** orphaned lock-file garbage collection was delivered by `harden-abuse-limits` (1 hour threshold, inode-checked, so no further change here).

**Deferred ntfy.sh features (unchanged):** streaming subscriptions (`/sse`, `/ws`, long-lived `/json`), attachments, actions, the `auth` query parameter.

Example (anonymous open server under `/agentntfy`):

```bash
TOKEN=$(curl -s -X POST https://example.com/agentntfy/api/tokens \
  -H 'Content-Type: application/json' -d '{"topic":"team-k7qp2x"}' | jq -r .token)
curl -s -X POST https://example.com/agentntfy/team-k7qp2x \
  -H "Authorization: Bearer $TOKEN" -H 'X-Sender: builder' -H 'X-Idempotency-Key: build-42' \
  -d 'Build 42 ready for review'
curl -s -H "Authorization: Bearer $TOKEN" \
  'https://example.com/agentntfy/team-k7qp2x/json?poll=1&since=10m&limit=10'
```

## Capabilities

### New Capabilities
- `agent-coordination`: task claiming, the shared topic state, presence, and how they are stored with the topic.

### Modified Capabilities
- `messaging-api`: multi-topic poll, relative `since`, `limit`, sender/reply/data fields and filters, sequence updates, idempotency keys.
- `topic-access`: self-issued topic tokens; claimed topics need their token; topic tokens are scoped to one topic.
- `abuse-limits`: token issuance limits; claim, state and presence writes are rate limited like publishes.
- `http-routing`: `llms.txt` is reserved; the `already_claimed` error carries the current claim.
- `api-docs`: new routes documented; `GET /llms.txt` guide.
- `web-inspector`: sender, reply and claim badges.

## Impact

- Code: `Router.php`, `Auth.php`, `MessageController.php`, `Message.php`, `JsonTopicRepository.php` and `TopicRepositoryInterface.php`, a new `JsonTokenRepository.php` and `CoordinationController.php`, `config/app.php`, `index.php`, views and `app.js`.
- Storage: topic files gain optional `state`, `state_version`, `state_updated_at` and `presence` keys (old files read fine); new `storage/tokens.json`.
- Docs: `openapi.json`, `README.md`, `llms.txt` (generated).
- Tests: unit tests for every feature; new HTTP suite `coordination.sh` including a 10-way claim race; anonymous token flows in `docker-modes.sh`.
