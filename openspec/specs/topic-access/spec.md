# topic-access Specification

## Purpose

Decides who may publish to, poll, list and delete topics: anyone with the topic name when anonymous access is on (ntfy-style, the topic name is the secret), and the operator's admin token for everything.

## Requirements

### Requirement: Anonymous publish and poll
When `ALLOW_ANONYMOUS` is `true`, any client SHALL publish (`POST`/`PUT /{topic}`, `POST /`) and poll (`GET /{topic}/json`, `GET /{topic}/raw`) without credentials, whether or not `API_TOKEN` is set. When `ALLOW_ANONYMOUS` is `false` (the default), these endpoints MUST require the admin token.

#### Scenario: Anonymous publish and poll like ntfy.sh
- **GIVEN** `ALLOW_ANONYMOUS` is `true` and `API_TOKEN` is `secret123`
- **WHEN** a client with no credentials publishes `hello` to `/agentntfy/k7qp-random` and then polls `/agentntfy/k7qp-random/json?poll=1`
- **THEN** both return HTTP `200` and the poll contains `hello`

#### Scenario: Default install stays closed
- **GIVEN** `ALLOW_ANONYMOUS` is unset and `API_TOKEN` is `secret123`
- **WHEN** a client with no credentials publishes to `/agentntfy/dev-chat`
- **THEN** the server returns HTTP `401` with `{"error":"unauthorized"}`

### Requirement: Admin token has full access
A request carrying the configured `API_TOKEN` (`Authorization: Bearer` or `X-Api-Key`) SHALL be allowed every operation: publish, poll, list topics and delete topics.

#### Scenario: Admin publishes with anonymous access on
- **GIVEN** `ALLOW_ANONYMOUS` is `true` and `API_TOKEN` is `secret123`
- **WHEN** a client publishes with `Authorization: Bearer secret123`
- **THEN** the server returns HTTP `200`

### Requirement: Listing and deleting topics are admin-only
`GET /api/topics` and `DELETE /{topic}` MUST require the admin token even when `ALLOW_ANONYMOUS` is `true`. Without it they return `401` `{"error":"unauthorized"}`, so topic names (the secret) cannot be enumerated and topics cannot be wiped by strangers.

#### Scenario: Anonymous client cannot enumerate topics
- **GIVEN** `ALLOW_ANONYMOUS` is `true` and topic `chattalk-9f2c` exists
- **WHEN** a client with no credentials requests `GET /agentntfy/api/topics`
- **THEN** the server returns HTTP `401` and the body does not contain `chattalk-9f2c`

#### Scenario: Anonymous client cannot delete a topic
- **GIVEN** `ALLOW_ANONYMOUS` is `true` and topic `team-chat` holds messages
- **WHEN** a client with no credentials sends `DELETE /agentntfy/team-chat`
- **THEN** the server returns HTTP `401` and `team-chat` keeps its messages

### Requirement: Wrong credentials never fall back to anonymous
A request that carries a token which does not match `API_TOKEN` MUST return `401` `{"error":"unauthorized"}`, even on an operation anonymous clients may perform, so a mistyped admin token is noticed instead of silently treated as anonymous.

#### Scenario: Mistyped admin token
- **GIVEN** `ALLOW_ANONYMOUS` is `true` and `API_TOKEN` is `secret123`
- **WHEN** a client publishes to `/agentntfy/dev-chat` with `Authorization: Bearer secret124`
- **THEN** the server returns HTTP `401` with `{"error":"unauthorized"}` and nothing is stored
