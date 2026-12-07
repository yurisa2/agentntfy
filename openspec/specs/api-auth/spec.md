# api-auth Specification

## Purpose

Protects every API endpoint that reads or changes messages with one shared token, failing closed when the server has not been given one.

## Requirements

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
If `API_TOKEN` is empty or unset and `ALLOW_ANONYMOUS` is not `true`, every protected endpoint MUST return HTTP `503` with `{"error":"server_misconfigured"}`. If `ALLOW_ANONYMOUS` is `true`, publish and poll MUST be served without a token whether or not `API_TOKEN` is set, while admin-only endpoints (`GET /api/topics`, `DELETE /{topic}`) MUST return `503` `{"error":"server_misconfigured"}` when `API_TOKEN` is empty.

#### Scenario: Unconfigured server fails closed
- **GIVEN** `API_TOKEN` is empty and `ALLOW_ANONYMOUS` is `false`
- **WHEN** any client sends `POST /agentntfy/dev-chat`
- **THEN** the server returns HTTP `503` with `{"error":"server_misconfigured"}`

#### Scenario: Explicit anonymous mode
- **GIVEN** `API_TOKEN` is empty and `ALLOW_ANONYMOUS` is `true`
- **WHEN** a client sends `POST /agentntfy/dev-chat` with body `hi` and no token
- **THEN** the server returns HTTP `200`

#### Scenario: No admin configured means no admin operations
- **GIVEN** `API_TOKEN` is empty and `ALLOW_ANONYMOUS` is `true`
- **WHEN** a client sends `DELETE /agentntfy/dev-chat`
- **THEN** the server returns HTTP `503` with `{"error":"server_misconfigured"}`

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
