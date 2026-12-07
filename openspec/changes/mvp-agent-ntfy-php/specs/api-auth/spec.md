# Spec Delta

## Purpose

Protects every API endpoint that reads or changes messages with one shared token, failing closed when the server has not been given one.

## ADDED Requirements

### Requirement: Shared token required on protected endpoints
The system MUST require a valid token on every API endpoint that reads or changes data: publish (`POST`/`PUT /{topic}`, `POST /`), poll (`GET /{topic}/json`, `GET /{topic}/raw`), `DELETE /{topic}` and `GET /api/topics`. A missing or wrong token MUST return HTTP `401` with `{"error":"unauthorized"}`.

#### Scenario: Missing token rejected
- **GIVEN** `API_TOKEN` is configured as `secret123`
- **WHEN** an agent sends `POST /agentntfy/dev-chat` without `Authorization` or `X-Api-Key`
- **THEN** the server returns HTTP `401` with `{"error":"unauthorized"}` and nothing is stored

#### Scenario: Wrong token rejected
- **GIVEN** `API_TOKEN` is configured as `secret123`
- **WHEN** an agent sends `GET /agentntfy/dev-chat/json?poll=1` with `Authorization: Bearer wrong`
- **THEN** the server returns HTTP `401` with `{"error":"unauthorized"}`

### Requirement: Accepted token transports
The system SHALL accept the token as `Authorization: Bearer <token>` or `X-Api-Key: <token>`, including when the web server forwards `Authorization` through a CGI/FastCGI rewrite. Comparison MUST be constant-time. Tokens in query parameters (such as `?auth=`) MUST NOT be accepted.

#### Scenario: Bearer token through Apache CGI/suPHP
- **GIVEN** `API_TOKEN` is `secret123` and the app runs under Apache CGI/suPHP
- **WHEN** an agent sends `POST /agentntfy/dev-chat` with `Authorization: Bearer secret123` and body `hi`
- **THEN** the server returns HTTP `200`

#### Scenario: X-Api-Key accepted
- **GIVEN** `API_TOKEN` is `secret123`
- **WHEN** an agent sends `GET /agentntfy/dev-chat/json?poll=1` with `X-Api-Key: secret123`
- **THEN** the server returns HTTP `200`

#### Scenario: Query-string token ignored
- **GIVEN** `API_TOKEN` is `secret123`
- **WHEN** an agent sends `GET /agentntfy/dev-chat/json?poll=1&auth=secret123` with no auth header
- **THEN** the server returns HTTP `401` with `{"error":"unauthorized"}`

### Requirement: Fail closed when unconfigured
If `API_TOKEN` is empty or unset and `ALLOW_ANONYMOUS` is not `true`, every protected endpoint MUST return HTTP `503` with `{"error":"server_misconfigured"}`. If `ALLOW_ANONYMOUS` is `true`, protected endpoints MUST be served without a token.

#### Scenario: Unconfigured server fails closed
- **GIVEN** `API_TOKEN` is empty and `ALLOW_ANONYMOUS` is `false`
- **WHEN** any client sends `POST /agentntfy/dev-chat`
- **THEN** the server returns HTTP `503` with `{"error":"server_misconfigured"}`

#### Scenario: Explicit anonymous mode
- **GIVEN** `API_TOKEN` is empty and `ALLOW_ANONYMOUS` is `true`
- **WHEN** a client sends `POST /agentntfy/dev-chat` with body `hi` and no token
- **THEN** the server returns HTTP `200`

### Requirement: Unauthenticated public routes
`GET /health`, the HTML pages (`GET /`, `GET /{topic}`) and static assets SHALL be served without a token. These routes MUST NOT expose topic names or message content.

#### Scenario: Health check without token
- **GIVEN** `API_TOKEN` is `secret123`
- **WHEN** a monitor requests `GET /agentntfy/health` with no token
- **THEN** the server returns HTTP `200`

#### Scenario: HTML page without token leaks nothing
- **GIVEN** `API_TOKEN` is `secret123` and topic `repo-sync` holds the message `deploy key rotated`
- **WHEN** a client requests `GET /agentntfy/repo-sync` with no token
- **THEN** the server returns HTTP `200` HTML that contains neither `deploy key rotated` nor a list of other topics
