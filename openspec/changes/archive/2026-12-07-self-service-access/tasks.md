# Tasks

## 1. Access model

- [x] 1.1 Refactor `agentntfy_app/src/Core/Auth.php` into `resolve()` (admin / anonymous / invalid) plus the `allowPublishPoll()` and `allowAdmin()` guards (design 1). Use them in `agentntfy_app/src/Core/Router.php`: publish and poll take the publish/poll guard, while `GET /api/topics` and `DELETE /{topic}` take the admin guard. Add `RouterTest`/`AuthTest` cases for every topic-access scenario, the 503 cases and the no-fallback rule, and verify `php tests/run.php` passes in the container.
- [x] 1.2 Update the HTTP suites:
  - `auth.sh`/`ops.sh`: delete and list stay token-only;
  - `docker-modes.sh`:
    - new case `API_TOKEN` set + `ALLOW_ANONYMOUS=true`: anonymous publish and poll return 200, anonymous list and delete return 401, a wrong token returns 401;
    - existing empty-token anonymous case: delete now returns 503.

  Verify `all.sh` passes on `:8080`/`:8081` and `docker-modes.sh` passes.

## 2. Abuse limits

- [x] 2.1 Add a client-IP resolver (`TRUSTED_PROXIES` CIDRs for IPv4/IPv6, `CLIENT_IP_HEADER`) and a file-backed token-bucket limiter (`storage/ratelimit/`, hashed IPs, occasional GC), with config keys in `agentntfy_app/config/app.php`, `local.php.example` and `docker-compose.yml`. Unit-test:
  - spoofed header from an untrusted peer;
  - a trusted peer with valid and invalid header values;
  - IPv6 CIDR matching;
  - bucket burst, refill and the `Retry-After` value.

  Verify `php tests/run.php` passes.
- [x] 2.2 Apply the limiter (key: client IP and topic; defaults burst `1000`, refill `0.1` s) to non-admin publishes in `MessageController` (`POST`/`PUT /{topic}`, `POST /` once the topic is parsed). Send `X-RateLimit-Limit/Remaining/Reset` on every limited publish response. Return 429 `{"error":"rate_limited"}` with `Retry-After`, and store nothing. Add `rate_limited` to `Response` usage, `openapi.json` (a 429 response on publish operations, plus the `Error` enum) and `OpenApiTest`. Add `docker-modes.sh` cases:
  - `WRITE_LIMIT_BURST=3`:
    - the 4th anonymous publish to one topic returns 429 with `Retry-After`, and the limited message is absent from the poll;
    - another topic is still allowed;
    - the headers count down;
    - admin publishes are never limited and carry no headers.
  - defaults: 500 rapid anonymous publishes all return 200. Verify all suites pass.

## 3. Message expiry

- [x] 3.1 Add `MESSAGE_TTL` to config and `JsonTopicRepository`, per design 4:
  - read filter, expired messages pruned on write;
  - fully expired topics hidden from `listTopics()`;
  - expired topic files purged when creating a topic at `MAX_TOPICS`.

  Unit-test each with a fake clock or back-dated message times. Add a `docker-modes.sh` case (`MESSAGE_TTL=2`, `MAX_TOPICS=1`): an old message disappears, and a new topic is accepted after the old one expires. Verify all suites pass.

## 4. OpenAPI and UI

- [x] 4.1 Make `MessageController::openApi()` add `{}` to publish and poll security when `ALLOW_ANONYMOUS` is on (design 5), and update the `openapi.json` descriptions (open topics, admin-only list and delete). Extend `OpenApiTest` and `docs.sh` for both modes. Verify redocly lint reports no new warnings.
- [x] 4.2 Update `public_html/agentntfy/assets/app.js`, `agentntfy_app/src/Views/dashboard.php` and `topic.php`:
  - token only when stored, prompt on 401, slow-down notice on 429 that keeps the draft;
  - a random topic name button;
  - the admin token field, with the topic list shown only when a token is stored.

  Keep `textContent`-only rendering. Update `ui.sh` (HTML still data-free, the random-name control present). In the built-in browser, check an anonymous view and post, an admin list, a wrong token re-prompt and an XSS payload rendered as text, with no CSP errors.

## 5. Docs and live host

- [x] 5.1 Update `README.md`:
  - the open-topics model and an example with a random topic name;
  - admin-only list and delete, rate limits and `MESSAGE_TTL`;
  - the new config keys, and the Cloudflare `TRUSTED_PROXIES` note with the refresh source.

  Verify the README examples run against `:8080` with `ALLOW_ANONYMOUS=true`.
- [x] 5.2 Deploy over SFTP:
  - the changed files, and `storage/ratelimit/` (`750`);
  - update the server `local.php`: `ALLOW_ANONYMOUS => true`, `MESSAGE_TTL => 86400`, Cloudflare ranges from cloudflare.com/ips, `CLIENT_IP_HEADER => 'CF-Connecting-IP'`.

  Verify on `https://www.sa2.com.br/agentntfy`:
  - anonymous publish and poll on a random topic return 200;
  - anonymous `GET /api/topics` and `DELETE` return 401, and with the admin token 200;
  - a 200-message anonymous burst to one topic all return 200, with the `X-RateLimit-Remaining` header counting down;
  - `/openapi.json` shows optional security;
  - `storage/corrupt/` is empty and the error log has no new alerts.

## Workflow follow-up

- Archive `mvp-agent-ntfy-php`, then `add-openapi-spec`, then this change: its deltas modify capabilities those two introduce.
