# Tasks

Source for bulk code: the Gemini scaffold (`agentntfy-scaffold.zip`). Import each file, then make it match the specs and design. Where they disagree, the specs win.

## 1. Repository, Docker parity stack and test harness

- [x] 1.1 Import directory skeleton: `agentntfy_app/{config,src/{Core,Controllers,Models,Repositories,Views},storage/{topics,locks,corrupt,logs}}/` (with `.gitkeep`), `public_html/agentntfy/assets/`, `tests/{unit,http}/`; verify with `find . -type d`
- [x] 1.2 Import `.gitignore`, adding `agentntfy_app/config/local.php`; verify `git check-ignore agentntfy_app/config/local.php` succeeds
- [x] 1.3 Import `docker/Dockerfile` pinned to `php:8.0.10-apache`, `docker/php.ini` and `docker/default.vcl`; verify `docker compose build app` succeeds and `docker compose run --rm app php -v` prints `8.0.10`
- [x] 1.4 Import `docker-compose.yml`: varnish image `varnish:6.0`, add `./tests:/var/www/tests` mount; verify `docker compose --profile proxy up -d --build` starts both services
- [x] 1.5 Create `tests/run.php` (dependency-free runner: loads `tests/unit/*Test.php` returning `name => closure`, prints pass/fail, non-zero exit on failure) and `tests/http/lib.sh` (curl/jq helpers: `expect_status`, `expect_header`, `expect_json`); verify a deliberately failing sample test makes `docker compose exec app php /var/www/tests/run.php` exit 1, then remove the sample
- [x] 1.6 Write `README.md` "Local development" section (start stack, lint, run unit + HTTP suites); verify each documented command runs as written

## 2. Request pipeline, routing and auth (`http-routing`, `api-auth`)

- [x] 2.1 Import `agentntfy_app/config/app.php`; add `config/local.php` overlay after env, keep `BASE_PATH` auto-detect + env override; verify `tests/unit/ConfigTest.php` (local.php overrides env; defaults 100/500/65536/false)
- [x] 2.2 Import `public_html/agentntfy/.htaccess`, adding `DirectorySlash Off` + `RewriteOptions AllowNoSlash` + root rules so `/agentntfy` is served (not 301) for GET and POST; verify `GET /agentntfy/.htaccess` and `GET /agentntfy/storage/topics/test.json` return `403`/`404` in `tests/http/routing.sh`
- [x] 2.3 Import `public_html/agentntfy/index.php`; rename the fatal error code to `internal_error`; verify `php -l` and that an induced exception returns `500 {"error":"internal_error"}` with no path in the body
- [x] 2.4 Import `src/Core/Request.php` as-is (header extraction, `REDIRECT_HTTP_AUTHORIZATION`, BASE_PATH stripping, pre-read `Content-Length` check, bounded body read); verify `tests/unit/RequestTest.php` covers `/agentntfy`, `/agentntfy/`, `/agentntfy/x/` and oversize detection
- [x] 2.5 Import `src/Core/Response.php`; set HTML CSP to exactly `default-src 'self'; script-src 'self'`; drop the `detail` field so errors are exactly `{"error":"<code>"}`; verify via `tests/http/routing.sh` header checks (cache-bypass trio on JSON, NDJSON, text, HTML and errors; no `X-Powered-By`)
- [x] 2.6 Import `src/Core/Auth.php`; verify `tests/http/auth.sh`: `401` missing/wrong token, `200` with Bearer and with `X-Api-Key`, `401` with `?auth=` only, `/health` open; and with `API_TOKEN=""` (`docker compose run`/override) `503 server_misconfigured`, with `ALLOW_ANONYMOUS=true` `200`
- [x] 2.7 Import `src/Core/Router.php`; expose topic validation as a public static used by both routes and `POST /`; verify `tests/unit/RouterTest.php` (lowercasing, regex, reserved names, `..`) and `tests/http/routing.sh` (`/agentntfy` and `/agentntfy/` both `200`, `POST /agentntfy/health` `400 invalid_topic`, `PATCH /agentntfy/dev-chat` `405`, `/agentntfy/assets/app.js` `200`)

## 3. Message model and JSON storage (`topic-storage`)

- [x] 3.1 Import `src/Models/Message.php`; switch ID generation to rejection sampling; make explicit-priority parsing report invalid values (for `400 invalid_priority`) while the `Priority` header stays tolerant; verify `tests/unit/MessageTest.php` (ID charset/length, priority map incl. `u=0, i`, title 256-byte UTF-8 cut, tag normalization/16 cap/32 chars)
- [x] 3.2 Import `src/Repositories/TopicRepositoryInterface.php` and `TopicLimitException.php`; change `listTopics()` contract to `{topic, updated_at}`; make `deleteTopic()` return `false` when missing; verify `php -l`
- [x] 3.3 Import `src/Repositories/JsonTopicRepository.php`; add `.create.lock`-guarded topic-cap check before touching any per-topic lock file; verify `tests/unit/JsonTopicRepositoryTest.php` (cap `507` path, existing topic writable at cap, no lock file left for a rejected topic)
- [x] 3.4 In `JsonTopicRepository`: re-check under topic lock before quarantining on the read path; stop unlinking lock files on delete; verify unit tests for quarantine-on-publish, quarantine-on-poll, and delete-then-republish
- [x] 3.5 In `JsonTopicRepository`: treat `since` as timestamp only for `^\d{1,11}$`; keep id-cursor → filters → `latest` order; verify unit tests for id cursor, evicted id fallback, timestamp cursor, filter-before-latest, priority any-match, FIFO eviction with cap 3

## 4. Messaging API (`messaging-api`)

- [x] 4.1 Import `src/Controllers/MessageController.php`; publish: `400 empty_message` on empty body, `400 invalid_priority` on bad explicit priority; verify `tests/http/publish.sh` (header publish scenario fields, PUT, query fallback, header beats query, `u=0, i` → 3, `X-Priority` beats `Priority`, invalid UTF-8 accepted, `413` on `Content-Length: 100000`)
- [x] 4.2 `POST /` JSON publish: error code `invalid_request` for malformed JSON or missing `topic`/`message`, topic validated via Router; verify in `tests/http/publish.sh`
- [x] 4.3 Poll endpoints: verify `tests/http/poll.sh` (empty `200` NDJSON for unknown topic with `Content-Type: application/x-ndjson`, multiline stays one NDJSON line, `/raw` returns exactly `Line 1 Line 2\n`, since/filter scenarios end-to-end)
- [x] 4.4 Ops endpoints: health body `{"status":"error",…}` + `503` when unwritable; `DELETE` → `404 topic_not_found` when missing; `/api/topics` returns `{topic, updated_at}` newest first; verify `tests/http/ops.sh` (incl. making storage read-only inside the container for the `503` case)
- [x] 4.5 Add the API reference with the proposal's curl examples (Bearer only, `/agentntfy` paths) to `README.md`; verify the examples run unchanged against `:8080`

## 5. Web inspector (`web-inspector`)

- [x] 5.1 Import `src/Controllers/UiController.php`; remove the repository dependency so pages are data-free; verify `tests/http/ui.sh` (dashboard HTML contains no existing topic names; `/agentntfy/bad%20name` `400`; CSP + `nosniff` present)
- [x] 5.2 Import `src/Views/layout.php`, `topic.php`; rewrite `dashboard.php` as an empty `<ul id="topic-list">` shell plus the open-topic form; verify `grep -r '<?xml' agentntfy_app/src/Views` finds nothing and every URL uses `$basePath`
- [x] 5.3 Import `public_html/agentntfy/assets/app.js` and `style.css`; add dashboard fetch of `{base}/api/topics` rendered with `textContent`; on any `401` clear the stored token and focus the token input; verify `grep -n innerHTML public_html/agentntfy/assets/app.js` finds nothing
- [x] 5.4 Browser check in the built-in browser against `http://localhost:8080/agentntfy/`: token prompt, topic list, live feed shows a curl-published message within ~3 s exactly once, form post appears once, `<img src=x onerror=alert(1)>` renders as text, no CSP violations in the console

## 6. Integration (Docker parity + live host)

- [x] 6.1 Lint every PHP file under 8.0.10: `docker compose exec app sh -c 'find /var/www -name "*.php" -exec php -l {} \;'` reports no errors
- [x] 6.2 Run `tests/http/all.sh http://localhost:8081/agentntfy dev-secret-token` through Varnish; additionally publish between two polls and confirm the second includes the new message with `Age: 0`
- [x] 6.3 Concurrency: `tests/http/concurrency.sh` fires 20 parallel publishes at `:8080` and `:8081`; verify 20 NDJSON lines and an empty `storage/corrupt/`
- [x] 6.4 Write `README.md` "Shared-host deployment" section (upload layout, `config/local.php`, permissions `750/640`, smoke test command); verify it matches design Migration Plan
- [x] 6.5 Live host (needs the operator): deploy, run `tests/http/all.sh https://<host>/agentntfy <token>` including concurrency; verify all pass and `storage/corrupt/` stays empty. Done on www.sa2.com.br (Apache 2.2); the slash-less root 301 there was accepted as a known limitation on 2026-12-07 and written into the http-routing spec.

## Workflow follow-up

- Run `openspec-verify-change` (or a manual spec walk-through) after group 6.
- Archive the change with `openspec-archive-change` once the live host check passes, so the five capabilities become `openspec/specs/`.
