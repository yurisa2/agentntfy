# Proposal

## Why

Two problems found right after `self-service-access` went live:

- **The write limit can be dodged on the live host.** The host's front proxy copies a client-sent `CF-Connecting-IP` into `REMOTE_ADDR` before PHP runs. A client that calls the origin directly (`http://sa2.com.br/...`) with a made-up `CF-Connecting-IP` therefore gets a fresh per-IP bucket on every request. PHP cannot see the real peer, so `TRUSTED_PROXIES` cannot help. Through Cloudflare the forged header is refused, but the origin is reachable without it.
- **Lock files accumulate forever.** Deleting a topic (or purging an expired one) removes `storage/topics/{topic}.json` but leaves `storage/locks/{topic}.lock`. Agents that use short-lived topics leave one empty file per topic, which on shared hosting eats into the inode quota. A local test run already left 267 lock files and no topics.

## What Changes

- **Per-topic ceiling, independent of client IP.** Every non-admin publish also draws from one bucket per topic shared by all clients:
  - defaults: a burst of `5000`, refilling at 50/s (`TOPIC_LIMIT_BURST`, `TOPIC_LIMIT_REFILL_SECONDS`);
  - the per-IP bucket is checked first, so a client that is already throttled cannot drain the shared ceiling;
  - normal agents never notice it; a flood with forged IPs is capped per topic;
  - the `X-RateLimit-*` headers describe whichever bucket has fewer writes left, so agents pace themselves against the limit that will actually bite;
  - over the ceiling: the same `429 {"error":"rate_limited"}` with `Retry-After`.
- **Lock files are cleaned up safely.**
  - After acquiring a lock, the server checks the lock file it holds is still the one on disk and retries if not, so a lock file can be removed while others wait on it without two writers ever holding different locks for one topic.
  - Deleting or purging a topic removes its lock file.
  - Occasional garbage collection removes orphaned lock files (no topic file, older than an hour) left by older versions or crashes.

## Capabilities

### New Capabilities

None.

### Modified Capabilities

- `abuse-limits`: adds the IP-independent per-topic ceiling; the allowance headers report the tighter bucket.
- `topic-storage`: lock files no longer outlive their topics.

## Impact

- Code: `agentntfy_app/src/Controllers/MessageController.php`, `agentntfy_app/src/Repositories/JsonTopicRepository.php`, `agentntfy_app/config/app.php`, `local.php.example`, `public_html/agentntfy/index.php`, `docker-compose.yml`.
- Docs: `README.md`, the info description in `agentntfy_app/openapi/openapi.json`.
- Tests: unit tests for the ceiling and lock cleanup; a `docker-modes.sh` section that simulates many client IPs.
- No API shape changes, no new endpoints, no new error codes.
