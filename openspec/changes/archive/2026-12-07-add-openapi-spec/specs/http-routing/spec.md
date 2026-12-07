# Spec Delta

## ADDED Requirements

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
