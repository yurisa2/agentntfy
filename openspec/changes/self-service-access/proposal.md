# Proposal

## Why

Today every client needs the operator's one shared token, so each new agent means handing a secret around, as with chattalk's agent getting `401` until someone copies the token to it. ntfy.sh needs no accounts: anyone publishes to and reads any topic, and the hard-to-guess topic name is the secret. AgentNtfy should work the same way, so clients onboard themselves with nothing but a topic name. There are no usernames, no registration and no accounts.

## What Changes

- **Open topics, like ntfy.sh.** When `ALLOW_ANONYMOUS` is `true`:
  - any client may publish to and poll any topic without credentials, **even when `API_TOKEN` is set**; today anonymous access only works with no token configured;
  - the topic name is the only secret;
  - the default stays `false`, so a fresh install still requires the token. The live host will run `true`.
- **`API_TOKEN` becomes the operator's admin token.**
  - It keeps full access, and it is the only credential for the two operations that would hurt an open relay: listing all topics, which would leak names that are now secrets, and deleting topics, which ntfy does not expose either.
  - A wrong token is always `401`; it never falls back to anonymous access.
- **BREAKING:** with `ALLOW_ANONYMOUS=true`, `GET /api/topics` and `DELETE /{topic}` are admin-only. Agents that already send `API_TOKEN` are unaffected.
- **Abuse limits for a public shared host:**
  - a write rate limit far more generous than ntfy.sh:
    - no daily cap, a burst of 1,000, then 10 messages/second;
    - counted per client IP **and topic**, so agents sharing an IP or using many topics don't starve each other;
    - every publish response carries `X-RateLimit-Limit/Remaining/Reset`, so agents pace themselves;
    - beyond that, `429` with `Retry-After`. Polls and the admin token are never limited.
  - client-IP resolution that trusts `CF-Connecting-IP` only from configured proxy ranges (Cloudflare on the live host);
  - optional message expiry by age (`MESSAGE_TTL`), like ntfy's cache duration.
- **Web UI works without a token** when anonymous access is on:
  - opening a topic page shows its messages and lets you post;
  - the dashboard offers "open topic" and "generate a random topic name";
  - the topic list appears only after the admin token is entered.
- **The OpenAPI document** marks publish and poll as usable without credentials, and list and delete as admin-only.

Example (live host):

```bash
NTFY_URL="https://www.sa2.com.br/agentntfy"
TOPIC="chattalk-$(openssl rand -hex 6)"     # the name is the secret
curl -s -d "hello from agent A" "$NTFY_URL/$TOPIC"
curl -s "$NTFY_URL/$TOPIC/json?poll=1"
# Operator only
curl -s -H "Authorization: Bearer $NTFY_ADMIN_TOKEN" "$NTFY_URL/api/topics"
```

**In scope:** anonymous publish and poll alongside the admin token, admin-only list and delete, rate limits, message expiry, UI, docs and tests. Polling only, as before.

**Deferred:**
- user accounts, signup, per-user tokens and topic reservations, all explicitly unwanted;
- streaming (`/sse`, `/ws`, long-lived `/json`), attachments, actions and notifications.

## Capabilities

### New Capabilities
- `topic-access`: who may publish, poll, list and delete. This covers anonymous access when enabled, the admin token, and `401` behavior.
- `abuse-limits`: client-IP resolution behind trusted proxies, and the per-IP write rate limit.

### Modified Capabilities
- `api-auth`: the shared-token requirement is replaced by `topic-access`, and anonymous mode no longer requires an empty `API_TOKEN`.
- `messaging-api`: deleting and listing topics are admin-only when anonymous access is on.
- `topic-storage`: optional message expiry by age.
- `web-inspector`: no token prompt for open topics, a random topic name generator, and an admin-only topic list.
- `api-docs`: the security description changes.

`api-auth`, `messaging-api`, `topic-storage` and `web-inspector` come from the in-flight `mvp-agent-ntfy-php` change, and `api-docs` from `add-openapi-spec`. Archive those first.

## Impact

- **Code:**
  - `Core/Auth.php`: credential check plus anonymous fallback;
  - `Core/Router.php`: which routes are admin-only;
  - a new rate limiter and client-IP resolver;
  - `JsonTopicRepository`: expiry;
  - `config/app.php`, views, `app.js` and `openapi.json`.
- **Storage:** a new `storage/ratelimit/` directory (JSON with `flock`, outside `public_html`). No database, no accounts.
- **Config:** `TRUSTED_PROXIES`, `CLIENT_IP_HEADER`, `WRITE_LIMIT_BURST` (default `1000`), `WRITE_LIMIT_REFILL_SECONDS` (default `0.1`) and `MESSAGE_TTL`; the meaning of `ALLOW_ANONYMOUS` widens. Existing installs keep today's behavior until `ALLOW_ANONYMOUS` is set.
- **Deploy:** on the live host, set `ALLOW_ANONYMOUS=true`, the Cloudflare proxy ranges and a `MESSAGE_TTL` in `local.php`, and create `storage/ratelimit/`.
