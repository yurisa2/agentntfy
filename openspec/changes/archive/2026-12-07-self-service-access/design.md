# Design

## Context

`Core/Auth.php` has one method, `enforce()`. It returns 503 when `API_TOKEN` is empty (unless `ALLOW_ANONYMOUS`), and otherwise requires the token on every protected route. `Router` calls `enforce()` before publish, poll, delete and topic listing. There are no accounts and nothing to migrate.

The live host is Apache 2.2 + suPHP behind Cloudflare. `REMOTE_ADDR` is therefore a Cloudflare edge address for normal traffic, and the visitor's address arrives in `CF-Connecting-IP`. Direct-to-origin requests (`http://sa2.com.br`) bypass Cloudflare and can set that header themselves. Storage is JSON files with `flock`, outside `public_html`. See proposal.md for motivation; requirements are in `specs/`.

## Goals / Non-Goals

**Goals:**
- ntfy-style open topics alongside an admin token, with one code path deciding access.
- Rate limiting that counts real visitors behind Cloudflare and can't be dodged by spoofing a header.
- Bounded disk use on shared hosting through `MESSAGE_TTL`.

**Non-Goals:**
- Accounts, per-user tokens, reservations or read-only/write-only access levels.
- Global request limits on polls: polls are cheap reads, and the UI polls every 3 s.

## Decisions

1. **Auth resolves a caller, the router decides.**
   - `Auth::resolve(Request): string` returns `'admin'` (token matches, compared with `hash_equals`), `'anonymous'` (no credentials) or `'invalid'` (credentials present but wrong).
   - Two router guards build on it:
     - `allowPublishPoll()`: admin → allowed; invalid → 401; anonymous → allowed if `ALLOW_ANONYMOUS`, else 401, or 503 when no token is configured.
     - `allowAdmin()`: admin → allowed; no token configured → 503; otherwise 401.
   - 401 keeps the `WWW-Authenticate: Bearer realm="AgentNtfy"` header.
   - *Alternative:* a per-route permission table. That's more structure than two guards need.

2. **Write rate limit: a generous, file-backed token bucket per client IP and topic.**
   - Stored as `storage/ratelimit/<sha256("write:" ip ":" topic)>.json` holding `{tokens, updated}`, updated under `flock` on its own file.
   - Defaults are burst `1000`, refill `0.1` s (10/s) and no daily cap. Compare ntfy.sh's 60 burst, 1 per 5 s and 250/day for free users: agents doing CI fan-out or chat bursts never notice the limit, but a runaway loop is stopped within seconds.
   - Keying by topic as well as IP means a fleet of agents behind one NAT, or one agent juggling many topics, doesn't share one bucket.
   - The check runs in `MessageController` for non-admin publishes, consuming one token per attempt. For `POST /` it runs once the JSON topic is known.
   - `consume()` returns `{retry, limit, remaining, reset}`:
     - every limited publish response carries `X-RateLimit-Limit`, `X-RateLimit-Remaining` and `X-RateLimit-Reset`, where reset is the seconds until the bucket is full;
     - an empty bucket gets 429 with `Retry-After = ceil(missing fraction × refill)`.
   - Hashing keeps raw IPs off disk. On roughly 1% of writes, files untouched for over a day are deleted, since a bucket refills completely in under two minutes.
   - *Alternatives:*
     - APCu is not reliably available under CGI, and its memory is per process.
     - A global counter file would serialize every publish on one lock.
     - A per-IP-only key would starve parallel agents behind one address.

3. **Client IP from trusted proxies only.**
   - `TRUSTED_PROXIES` is a comma-separated CIDR list (IPv4 and IPv6). It's matched with `inet_pton` and a bitmask compare, which needs no extensions beyond PHP 8.0 core.
   - Only when `REMOTE_ADDR` matches is the first entry of `CLIENT_IP_HEADER` used, after validation with `filter_var(FILTER_VALIDATE_IP)`; otherwise `REMOTE_ADDR` is used.
   - Defaults are empty, so the header is ignored. The live `local.php` gets Cloudflare's published ranges plus `CF-Connecting-IP`.

4. **`MESSAGE_TTL` in the repository.**
   - `JsonTopicRepository` takes `messageTtl` (seconds, 0 = off). A message is expired when `time < now - ttl`.
   - Read path: expired messages are filtered out before cursor and filters run, so `since` semantics stay unchanged over the live window.
   - Write path (under the topic lock): expired messages are dropped before appending and the FIFO slice.
   - `listTopics()`: a topic whose file `mtime` is older than the TTL is skipped. The `mtime` is the last write, which is at least as recent as the newest message, so every message in such a file is expired.
   - Topic cap: when creating a topic at the cap (under `.create.lock`), fully expired topic files are first deleted under their own topic locks, then the count is taken again. That frees their slots without a cron job.

5. **The served OpenAPI document reflects `ALLOW_ANONYMOUS`.**
   - `MessageController::openApi()` already patches `servers`. It now also appends `{}` to `security` on `POST /`, `POST`/`PUT /{topic}`, `GET /{topic}/json` and `GET /{topic}/raw` when anonymous access is on.
   - The static file keeps the strict (token-required) form, which `OpenApiTest` checks; the runtime patch is tested separately.

6. **UI without a token.**
   - `app.js` sends `Authorization` only when a token is stored.
   - On a 401 it shows the token input, and on a 429 a "slow down" notice that keeps the draft.
   - The dashboard gains a "random topic" button: 16 characters from `crypto.getRandomValues` mapped to `a-z0-9`.
   - The topic list loads only when a token is stored, behind an "Admin" token field.
   - Everything still renders through `textContent`; the HTML stays data-free.

7. **Compatibility.** With `ALLOW_ANONYMOUS=false` (the default), every route behaves as in the MVP, except `DELETE`/`api/topics` when no token is configured: those now return 503 instead of being anonymous. The existing `docker-modes.sh` case changes accordingly.

## Risks / Trade-offs

- **[Open relay is abused for spam or storage]** → The write bucket, `MAX_TOPICS`, `MAX_MESSAGES_PER_TOPIC`, `MAX_BODY_BYTES` and `MESSAGE_TTL` together bound disk use. The operator can still delete topics with the admin token.
- **[Direct-to-origin requests bypass Cloudflare]** → Such clients are counted by their real `REMOTE_ADDR`, because only Cloudflare ranges are trusted. They can't impersonate other IPs.
- **[Cloudflare ranges change]** → They're kept in `local.php` with a note to refresh them from cloudflare.com/ips. The failure mode is safe: unknown edges get counted as one IP, which throttles more, never less.
- **[Topic names are the only secret]** → The UI generator and the docs use long random names. Listing stays admin-only and HTML pages remain data-free, so names can't be enumerated.
- **[Rate-limit files on network storage]** → They use the same `flock` pattern the concurrency suite already proved on the live host.
- **[PHP 8.0.10]** → Only `inet_pton`, `hash`, `flock`, `random_bytes`, `filter_var` and `str_*` functions are used. No enums, readonly properties or `never`.

## Migration Plan

1. Implement, then run the unit tests and all HTTP suites on `:8080` and `:8081` in both modes. `docker-modes.sh` gains the anonymous-with-token, rate-limit and TTL scenarios.
2. Deploy over SFTP:
   - changed PHP files, `app.js`, views and `openapi.json`;
   - create `storage/ratelimit/` (`750`);
   - add to `local.php`: `ALLOW_ANONYMOUS => true`, `MESSAGE_TTL => 86400`, `TRUSTED_PROXIES` (Cloudflare ranges) and `CLIENT_IP_HEADER => 'CF-Connecting-IP'`.
3. Run the live checks: anonymous publish and poll, admin-only list and delete, 429 on a burst.

Rollback: set `ALLOW_ANONYMOUS => false` in `local.php`, which restores token-only access with no code rollback.
