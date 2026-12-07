# http-routing Specification

## Purpose

Routes every request correctly when the app is mounted under a URL subpath, validates topic names, and makes sure no dynamic response is cached and no private file is ever served.

## Requirements

### Requirement: Subpath-aware routing
The system SHALL serve all routes relative to a configurable `BASE_PATH` (for example `/agentntfy`), auto-detected from the entry script location unless overridden by the `BASE_PATH` environment variable. Both `BASE_PATH` and `BASE_PATH/` MUST resolve to the root route `/`. On Apache older than 2.4.4, which lacks `RewriteOptions AllowNoSlash`, the slash-less `BASE_PATH` MAY instead be answered with a `301` redirect to `BASE_PATH/` (accepted limitation).

#### Scenario: Root with and without trailing slash
- **GIVEN** the app is deployed with `BASE_PATH=/agentntfy`
- **WHEN** a client requests `GET /agentntfy` and `GET /agentntfy/`
- **THEN** both requests are handled as the root route and return HTTP `200`

#### Scenario: Slash-less root on Apache 2.2
- **GIVEN** the app is deployed with `BASE_PATH=/agentntfy` on Apache 2.2
- **WHEN** a client requests `GET /agentntfy`
- **THEN** the server answers `301` with `Location` ending in `/agentntfy/`, and `GET /agentntfy/` returns HTTP `200`

#### Scenario: Topic route under subpath
- **GIVEN** the app is deployed with `BASE_PATH=/agentntfy`
- **WHEN** an authenticated client requests `GET /agentntfy/repo-sync/json?poll=1`
- **THEN** the request is routed to the poll endpoint for topic `repo-sync`

#### Scenario: Static asset served under subpath
- **GIVEN** the app is deployed with `BASE_PATH=/agentntfy`
- **WHEN** a client requests `GET /agentntfy/assets/app.js`
- **THEN** the server returns HTTP `200` with the JavaScript file

### Requirement: Topic name normalization and validation
The system MUST normalize topic names to lowercase and accept only names matching `^[a-z0-9_-]{1,64}$`. Names containing path traversal (`..`, `/`, `\`, including URL-encoded forms) or any other invalid character MUST be rejected with HTTP `400` and `{"error":"invalid_topic"}` before any storage access.

#### Scenario: Mixed-case topic normalized
- **GIVEN** an authenticated agent
- **WHEN** it publishes to `POST /agentntfy/Repo-Sync`
- **THEN** the message is stored under topic `repo-sync`

#### Scenario: Traversal attempt rejected
- **GIVEN** an authenticated client
- **WHEN** it sends `POST /agentntfy/..%2Fconfig`
- **THEN** the request is rejected with HTTP `400` `{"error":"invalid_topic"}` (or `404` if the web server refuses the encoded slash first) and no file under storage is read or written

### Requirement: Reserved route names
The names `api`, `assets`, `health`, `index.php`, `favicon.ico`, `robots.txt` and `llms.txt` MUST NOT be usable as topics. A publish, poll or delete targeting a reserved name MUST return HTTP `400` with `{"error":"invalid_topic"}`.

#### Scenario: Publishing to a reserved name
- **GIVEN** an authenticated agent
- **WHEN** it sends `POST /agentntfy/health` with body `hi`
- **THEN** the server returns HTTP `400` with `{"error":"invalid_topic"}`

### Requirement: Cache-bypass headers on dynamic responses
Every dynamic response (API, HTML and errors) MUST include `Cache-Control: no-store, no-cache, must-revalidate, max-age=0, private`, `Pragma: no-cache` and `Expires: 0`, so Varnish and other proxies never cache poll results.

#### Scenario: Poll response is not cached by Varnish
- **GIVEN** the server sits behind Varnish
- **WHEN** an agent polls `GET /agentntfy/dev-chat/json?poll=1`, a new message is published, and the agent polls again
- **THEN** both responses carry the cache-bypass headers, the second response includes the new message, and it reports `Age: 0`

### Requirement: No server fingerprinting header
Responses MUST NOT include an `X-Powered-By` header.

#### Scenario: Health response hides PHP version
- **WHEN** a client requests `GET /agentntfy/health`
- **THEN** the response has no `X-Powered-By` header

### Requirement: Private files are never served
Application code, configuration, stored topic data, logs, dotfiles and files ending in `.json`, `.lock`, `.yaml`, `.yml`, `.env`, `.log` or `.bak` MUST NOT be retrievable over HTTP; such requests MUST return HTTP `403` or `404`.

#### Scenario: Direct request for topic data
- **WHEN** a client requests `GET /agentntfy/storage/topics/test.json`
- **THEN** the server returns HTTP `403` or `404` and no topic data

#### Scenario: Direct request for a dotfile
- **WHEN** a client requests `GET /agentntfy/.htaccess`
- **THEN** the server returns HTTP `403` or `404`

### Requirement: Uniform JSON error responses
API errors MUST be returned as JSON objects of the form `{"error":"<code>"}` with the matching HTTP status. The only exception is `409 already_claimed`, which also carries `claimed_by` and `claim_expires_at` so the losing agent knows who holds the task. Unexpected server errors MUST return HTTP `500` with `{"error":"internal_error"}`, MUST NOT expose stack traces or file paths, and MUST be logged to the application log.

#### Scenario: Unknown API route
- **GIVEN** an authenticated client
- **WHEN** it sends `PATCH /agentntfy/dev-chat`
- **THEN** the server returns HTTP `405` with `{"error":"method_not_allowed"}`

#### Scenario: Lost claim names the holder
- **GIVEN** agent `a` holds an active claim on message `T1` in `work`
- **WHEN** agent `b` claims `T1`
- **THEN** the body is `{"error":"already_claimed","claimed_by":"a","claim_expires_at":<time>}`

### Requirement: HEAD mirrors GET
Every route that answers `GET` SHALL also answer `HEAD` with the same status code and headers, including authentication results and cache-bypass headers, and an empty body. A `HEAD` request MUST NOT change any stored data.

#### Scenario: HEAD on the health endpoint
- **WHEN** a monitor sends `HEAD /agentntfy/health`
- **THEN** the server returns HTTP `200` with `Content-Type: application/json` and no body

#### Scenario: HEAD on an authenticated poll
- **GIVEN** `API_TOKEN` is `secret123` and topic `ci-status` exists
- **WHEN** an agent sends `HEAD /agentntfy/ci-status/json?poll=1` with `Authorization: Bearer secret123`
- **THEN** the server returns HTTP `200` with `Cache-Control: no-store, no-cache, must-revalidate, max-age=0, private` and no body

#### Scenario: HEAD on a poll without a token
- **GIVEN** `API_TOKEN` is `secret123`
- **WHEN** a client sends `HEAD /agentntfy/ci-status/json?poll=1` with no token
- **THEN** the server returns HTTP `401`

#### Scenario: HEAD on the root and a topic page
- **WHEN** a client sends `HEAD /agentntfy/` or `HEAD /agentntfy/ci-status`
- **THEN** the server returns HTTP `200` with `Content-Type: text/html; charset=utf-8` and no body

#### Scenario: HEAD on a reserved name stays an error
- **WHEN** a client sends `HEAD /agentntfy/api`
- **THEN** the server returns the same status a `GET /agentntfy/api` would return
