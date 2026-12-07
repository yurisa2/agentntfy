# Design

## Context

AgentNtfy runs on PHP 8.0.10 under Apache + suPHP behind Varnish/Cloudflare, with the app above `public_html` and one JSON file per topic (`storage/topics/{topic}.json`) written under `flock` on `storage/locks/{topic}.lock` with temp file + `fflush` + `fclose` + `rename` (no `fsync` in 8.0). Topic files currently hold `{topic, updated_at, messages}`, and every append rewrites exactly those keys. Auth knows two callers (admin token, anonymous). Corrupt topic files are quarantined to `storage/corrupt/`. Docker parity: `php:8.0.10-apache` + Varnish with the same split layout and `.htaccess` (which forwards `Authorization` and sets `RewriteBase /agentntfy/`).

## Goals / Non-Goals

**Goals:**
- Add the 12 features in the proposal without a new storage engine, global index or framework.
- Keep every write for a topic under that topic's lock so claims, sequence updates and idempotency checks are race-free.
- Keep old topic files and existing clients working unchanged.

**Non-Goals:**
- Accounts, usernames, passwords or listing tokens.
- Streaming, push, or releasing claims explicitly (claims expire by TTL; re-claiming renews).
- A global write ceiling.

## Decisions

1. **Topic document instead of message list.** `JsonTopicRepository` gets a private `mutate(topic, create, fn)` that takes the create lock when needed (keeping the `MAX_TOPICS` check), the topic lock, reads the whole document, drops expired messages, lets `fn` change it and writes it back only when changed. `append`, claims, state and presence all use it, so a publish can never drop `state` or `presence`. New optional keys are `state`, `state_version`, `state_updated_at` and `presence`. Readers default them when absent, so existing files need no migration.
2. **Publish pipeline inside the lock:** idempotency key first (return the existing record, no write), then sequence id (replace the record, keeping `id` and claim fields, move it to the end), otherwise append and trim to `MAX_MESSAGES_PER_TOPIC`. Moving updated messages to the end keeps the file in time order, so `since=latest` and timestamp cursors see the update. An agent whose `since=<id>` cursor is the updated message itself will not see the update; polling by `since=<time>` or duration does.
3. **Poll pipeline:** for each topic, read retained messages (expired dropped). One topic keeps storage order; several are merged on `(time, topic index in the request, storage position)`, so one topic's same-second messages keep their publish order (sorting on random ids would shuffle them). The whole list is one URL path segment, and Apache refuses a segment over 255 bytes with its own `403` (it cannot map the name to a file), so the list is documented as limited to 255 bytes; PHP never sees longer ones. Then the `since` cursor (id among the merged list, then 1–11 digit timestamp, then duration `^[0-9]{1,9}[smhd]$`, then an unknown id means everything), filters (tags, priority, title, sender, reply_to), `latest`, and finally `limit`. `TopicRepositoryInterface::getMessages` gains a `limit` and the filters array gains `sender`/`reply_to`. A new `getMessagesForTopics(array $topics, ...)` is the shared implementation.
4. **Topic tokens: `JsonTokenRepository`.** `storage/tokens.json` holds `{"tokens":[{id, hash, topic, created_at}]}` and is written under `storage/locks/.tokens.lock` (a dotfile, so the lock GC never touches it) with the same atomic rename. Tokens are `tk_` + 48 hex characters from `random_bytes(24)`; ids are `tok_` + 12 characters from `Message::generateId()`. Lookups hash the presented token and compare with `hash_equals`. Reads take no lock, because rename makes them atomic. An unreadable or corrupt `tokens.json` throws and becomes `500`: failing open would expose claimed topics.
5. **Auth becomes a caller object.** `Auth::resolve()` returns `admin`, `anonymous`, `topic` (with the bound topic) or `invalid`. `allowTopics(request, topics[])` implements the matrix:
   - `invalid` → 401;
   - admin → allowed;
   - topic token → allowed only if every topic is its own, else 403 `forbidden`;
   - anonymous → 503 when nothing is configured, 401 unless `ALLOW_ANONYMOUS`, and 401 if any topic is claimed.

   `allowAdmin` returns 403 for topic tokens. The router passes the resolved caller to controllers so they can bypass rate limits for admin only.
6. **Claim race vs anonymous publish.** Auth checks "is this topic claimed" before the topic lock. An anonymous publish that passed auth an instant before a claim landed can still be stored. Anonymous claims require the topic not to exist, so the window is a single request at topic birth. This is accepted and documented.
7. **New `CoordinationController`** for claim/state/presence and token routes keeps `MessageController` focused on publish/poll. Both share the write-limit logic through a small `WriteLimits` helper (the per-client and per-topic buckets from `harden-abuse-limits`); token issuance uses a third `RateLimiter` keyed `token:{ip}`.
8. **State and ETag.** `ETag: "<version>"` with `no-store` caching headers, so Varnish and Cloudflare never serve it from cache. `If-Match` accepts `*`, `"N"`, `W/"N"` or a bare `N`.
9. **Data field.** `X-Data` and JSON `data` must decode to a JSON object. PHP can't tell `{}` from `[]` after `json_decode(..., true)`, so the raw value is also decoded without `assoc` and must be a `stdClass`. An empty object is dropped. Max 8192 bytes after re-encoding.
10. **`llms.txt`** is generated by a view (`src/Views/llms.txt.php`) using `Request::schemeAndHost()` (honours `X-Forwarded-Proto`) and `BASE_PATH`. It is plain text with `nosniff`, so a hostile `Host` header can't inject markup. The name is added to `Router::RESERVED`; the topic regex already excludes dots.
11. **Errors.** New codes: `forbidden` 403, `topic_taken` 409, `already_claimed` 409, `message_not_found` 404, `token_not_found` 404, `version_mismatch` 412, `invalid_parameter` 400, `too_many_topics` 400, `presence_limit_reached` 507, `token_limit_reached` 507. Only `already_claimed` carries extra fields.
12. **PHP 8.0.10:** no `readonly`, enums, `never`, first-class callables, `array_is_list`, `fsync` or `Random\Randomizer`. The list check for `data` uses the `stdClass` decode instead of `array_is_list`.

## Risks / Trade-offs

- [Topic files get larger with state and presence] → State is capped at 16 KB and presence at 50 × small entries; both are bounded per topic.
- [Claimed names squat the namespace] → `MAX_TOKENS` (1000), a per-IP issuance limit (10/hour), and anonymous claims only on topics that don't exist yet. The admin can revoke.
- [A lost token locks a topic forever] → The admin token can issue a fresh token or revoke all of them.
- [Forged client IPs on the live host] → Token issuance is still bounded by `MAX_TOKENS`, and coordination writes by the per-topic ceiling.

## Migration Plan

No data migration: new keys are optional, and `tokens.json` is created on first issue. Deploy over SFTP as before: changed `src/` files, the new view and `config/app.php`. `local.php` needs no change, because defaults apply. Rollback: redeploy the previous release. Old code ignores the new keys but drops `state`/`presence` on its next write to that topic.

## Open Questions

None.
