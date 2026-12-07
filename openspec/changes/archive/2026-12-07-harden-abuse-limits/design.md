# Design

## Context

`self-service-access` added a per-IP-and-topic token bucket (`RateLimiter`, `storage/ratelimit/`) and resolves the client IP from `REMOTE_ADDR`, trusting `CLIENT_IP_HEADER` only from `TRUSTED_PROXIES`. A probe on the live host showed its front proxy already rewrites `REMOTE_ADDR` from `CF-Connecting-IP`, including a value a client sends straight to the origin. The app can't recover the true peer. `JsonTopicRepository` serialises writers with `flock` on `storage/locks/{topic}.lock` and never removes those files.

## Goals / Non-Goals

**Goals:**
- Bound the write rate on any one topic even when client IPs are forged.
- Stop lock files accumulating, without weakening the one-writer-per-topic guarantee.

**Non-Goals:**
- A global (all topics) write ceiling. `MAX_TOPICS` already bounds the number of topics.
- Fixing the host's header trust. That is outside the app and the shared host's control panel.
- Changing the per-client defaults (1000 burst, 10/s).

## Decisions

1. **A second `RateLimiter` instance with key `topic:{topic}`.** It shares `storage/ratelimit/` with the per-client buckets (keys are hashed, so they never collide) and the existing GC. Defaults are a burst of 5000 and a refill of 0.02 s: five clients bursting at once still fit, and 50/s sustained is far beyond agent coordination traffic.
2. **Per-client first, then topic.** If the per-client bucket refuses, the topic bucket is not touched, so a single throttled client keeps hammering without draining everyone's ceiling. If the topic bucket refuses after the per-client bucket allowed, that client's token is spent. That is harmless, because they are being refused anyway.
3. **Headers describe the tighter bucket.** Agents pace against `X-RateLimit-Remaining`. Reporting the per-client value while the shared ceiling is nearly empty would make them hit `429` unexpectedly. The per-client bucket wins ties.
4. **Inode-checked locks.** `lock()` opens with `c`, takes `LOCK_EX`, then compares `fstat` of the handle with `stat` of the path (device and inode). On a mismatch or missing path it closes and retries (up to 50 times, then throws). With that check, any holder of a topic lock may `unlink` the lock path: waiters on the old inode retry onto the new file. This is the standard "lock file that can be deleted" pattern and works for `flock` on local disks and on NFS (emulated with `fcntl`).
5. **Who removes lock files.** `deleteTopic` and `purgeExpiredTopics` unlink the lock path while still holding the lock, right after removing the topic file. A GC pass runs on about 1% of appends and deletes. It looks at `locks/*.lock`, where the glob skips the dotfile `.create.lock`. It skips files younger than an hour or with a topic file, opens the rest with `r+` (exclusive `fcntl` locks on NFS need a writable handle; `r+` never recreates a file), takes `LOCK_EX|LOCK_NB`, checks the inode and that the topic file is still absent, unlinks and releases. A lock that is busy is skipped.

## Risks / Trade-offs

- [A popular topic legitimately exceeds 50/s] → `TOPIC_LIMIT_*` are configurable; the admin token bypasses both buckets.
- [A forged-IP flood can still fill the ceiling of a topic it knows] → It only affects that topic. Topic names are secrets on an open server, and the attacker gains nothing beyond what one client could already do to that topic.
- [Retry loop under heavy churn] → Each retry needs another process to unlink the file between our open and lock. 50 retries is far beyond any realistic race; then a `500` is logged instead of an infinite loop.
- [`stat` caching] → `clearstatcache(true, $path)` before every comparison.

## Migration Plan

Deploy over SFTP as usual. Existing orphaned lock files on the host are removed by GC over time. No data migration. Rollback: redeploy the previous files; leftover state is compatible.

## Open Questions

None.
