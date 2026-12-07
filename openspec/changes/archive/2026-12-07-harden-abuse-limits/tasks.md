# Tasks

## 1. Per-topic ceiling

- [x] 1.1 Add `TOPIC_LIMIT_BURST` (`5000`) and `TOPIC_LIMIT_REFILL_SECONDS` (`0.02`) to `agentntfy_app/config/app.php`, `local.php.example` and `docker-compose.yml`. Pass a second `RateLimiter` to `MessageController` from `public_html/agentntfy/index.php` and `tests/run.php` (option `topic_limiter`, plus `client_ip`).
- [x] 1.2 In `MessageController::allowWrite`, consume the per-client bucket first, then `topic:{topic}` (design 2); send the headers of the tighter bucket (design 3) and `429` with that bucket's `Retry-After`. Unit-test every per-topic ceiling scenario and "Headers follow the tighter bucket" (via the limiter states), and verify `php tests/run.php` passes.

## 2. Lock file cleanup

- [x] 2.1 In `JsonTopicRepository`: inode-checked `lock()` with bounded retry; `deleteTopic` and `purgeExpiredTopics` unlink the lock file while holding it; GC of orphaned lock files older than an hour on about 1% of appends and deletes (design 4, 5). Unit-test: delete removes the lock file; GC removes old orphans but keeps `.create.lock`, fresh orphans and locks of existing topics; a writer whose lock file was unlinked between open and lock retries and stores its message.
- [x] 2.2 Add a concurrency case to `tests/http/concurrency.sh`: parallel publishes and deletes on one topic, then the topic file (if any) is valid and polls return 200. Verify `all.sh` passes on `:8080` and `:8081`.

## 3. HTTP checks, docs

- [x] 3.1 Add a `docker-modes.sh` section with `TRUSTED_PROXIES=0.0.0.0/0`, `CLIENT_IP_HEADER=X-Client-IP`, `TOPIC_LIMIT_BURST=5`, refill `30`: five forged IPs succeed, the sixth gets `429`; another topic still works; the admin token still works; headers show `X-RateLimit-Limit: 5`. Also check deleting a topic leaves no lock file. Verify `docker-modes.sh` passes.
- [x] 3.2 Update `README.md` (rate limits, configuration table) and the `openapi.json` info description with the per-topic ceiling; keep `OpenApiTest` and `docs.sh` passing.

## 4. Live host

- [x] 4.1 Deploy over SFTP (changed files only; `local.php` keeps its values, defaults apply). Verify on `https://www.sa2.com.br/agentntfy`:
  - anonymous publish and poll return 200 with `X-RateLimit-*` headers;
  - a direct-origin burst with forged `CF-Connecting-IP` values is capped by the topic ceiling (temporarily lowered in `local.php` to `TOPIC_LIMIT_BURST => 20` for the check, then restored);
  - deleting a topic removes its lock file;
  - `storage/corrupt/` is empty and the error log has no new entries.
