# Tasks

## 1. HEAD parity

- [ ] 1.1 In `agentntfy_app/src/Core/Router.php`, map `HEAD` to `GET` at the top of `dispatch()`. Add `RouterTest` cases that a `HEAD` request reaches the same handler as `GET`, and verify `php tests/run.php` passes in the Docker app container.
- [ ] 1.2 Add `tests/http/head.sh`:
  - `HEAD /health` returns 200, `application/json`, empty body;
  - `HEAD /{topic}/json?poll=1` returns 200 with a token, 401 without, with no-store headers;
  - `HEAD /` and `HEAD /{topic}` return 200 HTML;
  - `HEAD /api` matches `GET /api`.

  Verify it passes on `:8080` and `:8081`, and that a `HEAD` creates no topic file.

## 2. OpenAPI document

- [ ] 2.1 Write `agentntfy_app/openapi/openapi.json` (OpenAPI 3.0.3):
  - every route, plus `/openapi.json` itself;
  - `bearerAuth` and `apiKeyAuth` (`X-Api-Key`) schemes, with empty `security` on `/health` and `/openapi.json`;
  - all header and query aliases;
  - the `Message`, `Error` and `TopicList` schemas;
  - every status and error code the code emits (`empty_message`, `invalid_priority`, `invalid_request`, `invalid_topic`, `unauthorized`, `not_found`, `topic_not_found`, `method_not_allowed`, `payload_too_large`, `server_misconfigured`, `topic_limit_reached`, `internal_error`).

  Verify it parses with `jq` and passes `npx @redocly/cli lint` (dev-only).
- [ ] 2.2 Add `MessageController::openApi()` and the `GET /openapi.json` route next to `/health` in `Router.php`, with no auth check. Set `servers` to `[{"url": BASE_PATH}]` from config, never from `Host`. Send it with `Response::json()` so it gets the no-store headers. Verify `curl -s localhost:8080/agentntfy/openapi.json | jq .servers` shows `/agentntfy`.
- [ ] 2.3 Add `tests/unit/OpenApiTest.php`: every `[method, path]` the router serves appears in the document and vice versa, `servers[0].url` follows `BASE_PATH`, and protected operations list both security schemes. Verify `php tests/run.php` passes.

## 3. Serving through Apache

- [ ] 3.1 Change the `FilesMatch` pattern in `public_html/agentntfy/.htaccess` to `^(\..*|(?!openapi\.json$).*\.(json|lock|yaml|yml|env|log|bak))$`. Verify `routing.sh` still passes (`/assets/x.json` and `/.htaccess` are denied) on `:8080` and `:8081`.
- [ ] 3.2 Add `tests/http/docs.sh`:
  - `/openapi.json` returns 200 without a token, `application/json`, no-store headers;
  - `servers[0].url` matches the tested base path, even with a spoofed `Host`;
  - `.paths` keys equal the expected set;
  - it is still served when `API_TOKEN` is empty (add that case to `docker-modes.sh`).

  Verify `tests/http/all.sh` passes on `:8080` and `:8081`.

## 4. Documentation

- [ ] 4.1 Update `README.md`: mention `GET /openapi.json` in the API table and in the agent workflow, add `HEAD` support to the notes, and add the redocly lint command to "Local development". Add the `curl -s "$NTFY_URL/openapi.json"` line to the topic page's "Agent curl snippets" (`agentntfy_app/src/Views/topic.php`). Verify `ui.sh` still passes and the README commands run as written against `:8080`.

## 5. Live host

- [ ] 5.1 Upload over SFTP:
  - `agentntfy_app/openapi/` (dir `750`, file `640`), `Router.php`, `MessageController.php` (`640`);
  - `.htaccess` and `topic.php` at their existing modes.

  Verify on `https://www.sa2.com.br/agentntfy`:
  - `/openapi.json` returns 200 JSON, while `/assets/x.json` and `/.htaccess` still return 403;
  - `head.sh` and `docs.sh` pass;
  - the error log has no new `.htaccess` alerts.

## Workflow follow-up

- Archive `mvp-agent-ntfy-php` first: this change adds a requirement to its `http-routing` capability.
- Archive this change after the live checks pass.
