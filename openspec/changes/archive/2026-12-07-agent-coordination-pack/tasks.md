# Tasks

## 1. Polling

- [x] 1.1 `agentntfy_app/src/Repositories/JsonTopicRepository.php` and `TopicRepositoryInterface.php`: `getMessagesForTopics()` with merge order `(time, topic order, storage position)`, duration `since`, `sender`/`reply_to` filters and `limit` (design 3); `getMessages()` delegates. Unit-test merge order, duration precedence vs id, filters, and limit after `latest`/filters.
- [x] 1.2 `Router.php` and `MessageController.php`: comma-separated topics on `/json` and `/raw` (max 10, `too_many_topics`), `limit` validation (`invalid_parameter`), new filters. Unit-test via `dispatch_request`.

## 2. Message fields

- [x] 2.1 `agentntfy_app/src/Models/Message.php`: `sender`, `reply_to`, `data`, `sequence_id`, `idempotency_key` with validation helpers (design 9). Unit-test valid and invalid values, including `X-Data: []` and oversize data.
- [x] 2.2 Repository `mutate()` refactor (design 1) and the publish pipeline: idempotency, then sequence update, then append (design 2); `MessageController` reads the new headers, query params and JSON fields. Unit-test dedup, in-place update (same id, moved to end, claim kept), state preserved across publishes, and old-format files.

## 3. Coordination

- [x] 3.1 Repository `claim()`, `getState()`/`putState()`, `getPresence()`/`putPresence()`, and new `agentntfy_app/src/Controllers/CoordinationController.php` with routes `POST /{topic}/claim/{id}`, `GET`/`PUT /{topic}/state`, `GET`/`PUT /{topic}/presence`, plus `PRESENCE_TTL` config. Apply write limits to the PUT/POST routes. Unit-test claim 200/409/expiry/renew/404, state 412/ETag/size/type, and presence expiry, limit and validation.

## 4. Topic tokens

- [x] 4.1 New `agentntfy_app/src/Repositories/JsonTokenRepository.php` (design 4), `MAX_TOKENS`, `TOKEN_ISSUE_BURST`, `TOKEN_ISSUE_REFILL_SECONDS` config, wired in `public_html/agentntfy/index.php` and `tests/run.php`.
- [x] 4.2 `Auth.php` caller model and `allowTopics()` (design 5). Router routes `POST /api/tokens` and `DELETE /api/tokens/{id}`. Unit-test the access matrix: anonymous on claimed/unclaimed, scoped token on its own/other topic and on admin routes, multi-topic, issue 201/409/403/507/429, revoke 200/403/404, and no plaintext token on disk.

## 5. Onboarding, docs, UI

- [x] 5.1 `GET /llms.txt` view and route, `llms.txt` reserved. Unit-test content type, scheme/host/base in the examples, and size.
- [x] 5.2 `agentntfy_app/openapi/openapi.json`: new paths, headers, parameters and error codes; the served-doc anonymous patch covers the new open routes. Update `tests/unit/OpenApiTest.php` (route table, `{id}` substitution). `npx @redocly/cli lint` has no errors.
- [x] 5.3 `public_html/agentntfy/assets/app.js` and `topic.php`: sender, reply and active-claim badges via `textContent`; the token field is no longer admin-only. Extend `ui.sh`; check in the built-in browser with an XSS payload in `sender`.
- [x] 5.4 `README.md`: coordination features, topic tokens, new config keys and error codes.

## 6. Integration

- [x] 6.1 New `tests/http/coordination.sh`: multi-topic, `since=10m`, `limit`, sender/reply/data, sequence update, idempotency, a 10-way parallel claim (exactly one `200`, nine `409`), state `If-Match` 412, presence, admin-issued topic token scope, `llms.txt`. Anonymous token flows go in `docker-modes.sh`. Lint every PHP file with PHP 8.0.10 and run the unit tests, `all.sh` on `:8080` and `:8081`, and `docker-modes.sh`.
