# topic-access Specification

## Purpose

Decides who may publish to, poll, list and delete topics: anyone with the topic name when anonymous access is on (ntfy-style, the topic name is the secret), and the operator's admin token for everything.

## Requirements

### Requirement: Anonymous publish and poll
When `ALLOW_ANONYMOUS` is `true`, any client SHALL publish (`POST`/`PUT /{topic}`, `POST /`), poll (`GET /{topic}/json`, `GET /{topic}/raw`) and use claims, state and presence on any topic without credentials, whether or not `API_TOKEN` is set, unless the topic is claimed (has at least one topic token). Anonymous requests to a claimed topic MUST return HTTP `401`. When `ALLOW_ANONYMOUS` is `false` (the default), these endpoints MUST require the admin token or a token for that topic.

#### Scenario: Anonymous publish and poll like ntfy.sh
- **GIVEN** `ALLOW_ANONYMOUS` is `true` and `API_TOKEN` is `secret123`
- **WHEN** a client with no credentials publishes `hello` to `/agentntfy/k7qp-random` and then polls `/agentntfy/k7qp-random/json?poll=1`
- **THEN** both return HTTP `200` and the poll contains `hello`

#### Scenario: Default install stays closed
- **GIVEN** `ALLOW_ANONYMOUS` is unset and `API_TOKEN` is `secret123`
- **WHEN** a client with no credentials publishes to `/agentntfy/dev-chat`
- **THEN** the server returns HTTP `401` with `{"error":"unauthorized"}`

#### Scenario: Claimed topic refuses anonymous callers
- **GIVEN** `ALLOW_ANONYMOUS` is `true` and topic `team-k7` is claimed
- **WHEN** a client with no credentials polls `/agentntfy/team-k7/json?poll=1`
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

### Requirement: Self-issued topic tokens
`POST /api/tokens` with `{"topic":"<name>"}` SHALL issue a token bound to that topic and return HTTP `201` with `{"id","token","topic","created_at"}`. The plaintext token appears only in this response: `storage/tokens.json` MUST store only `hash('sha256', token)` with `id`, `topic` and `created_at`, written under `storage/locks/.tokens.lock` with an atomic rename.

#### Scenario: Claim a fresh topic
- **GIVEN** `ALLOW_ANONYMOUS` is `true` and topic `team-k7` does not exist
- **WHEN** an anonymous client sends `POST /agentntfy/api/tokens` with `{"topic":"team-k7"}`
- **THEN** the server returns `201` with a token, and `storage/tokens.json` contains its hash but not the token

### Requirement: Who may issue a token
The server SHALL let anonymous callers claim a topic only when `ALLOW_ANONYMOUS` is `true` and the topic has no file and no token; otherwise they MUST get `409` `{"error":"topic_taken"}` (or `401` when anonymous access is off). A topic token MAY issue more tokens for its own topic. The admin token MAY issue tokens for any valid topic.

#### Scenario: Existing topic cannot be claimed anonymously
- **GIVEN** topic `dev-chat` has messages
- **WHEN** an anonymous client requests a token for `dev-chat`
- **THEN** the server returns HTTP `409` with `{"error":"topic_taken"}`

#### Scenario: Already claimed
- **GIVEN** topic `team-k7` has a token
- **WHEN** an anonymous client requests a token for `team-k7`
- **THEN** the server returns HTTP `409` with `{"error":"topic_taken"}`

#### Scenario: Admin issues for any topic
- **WHEN** the admin token requests a token for existing topic `dev-chat`
- **THEN** the server returns `201` and `dev-chat` becomes claimed

### Requirement: Topic tokens are scoped
A topic token SHALL grant publish, poll, claim, state and presence access to its bound topic only. On any other topic, a multi-topic poll that includes another topic, `GET /api/topics`, `DELETE /{topic}`, or issuing a token for another topic it MUST return HTTP `403` with `{"error":"forbidden"}`. A token that matches neither the admin token nor a stored hash MUST return `401`.

#### Scenario: Token works on its topic only
- **GIVEN** a token for `team-k7`
- **WHEN** it publishes to `team-k7` and then to `other`
- **THEN** the first returns `200` and the second `403` with `{"error":"forbidden"}`

#### Scenario: Topic token cannot list topics
- **GIVEN** a token for `team-k7`
- **WHEN** it requests `GET /agentntfy/api/topics`
- **THEN** the server returns HTTP `403` with `{"error":"forbidden"}`

### Requirement: Token revocation
`DELETE /api/tokens/{id}` SHALL remove the token with that id and return `200` with `{"revoked":"<id>"}`. The admin token may revoke any token; a topic token may revoke tokens of its own topic (`403` otherwise); anonymous callers get `401`. An unknown id returns `404` `{"error":"token_not_found"}`. When the last token of a topic is revoked the topic is no longer claimed.

#### Scenario: Revoking the last token reopens the topic
- **GIVEN** `ALLOW_ANONYMOUS` is `true` and `team-k7` has one token with id `tok1`
- **WHEN** that token sends `DELETE /agentntfy/api/tokens/tok1`
- **THEN** the server returns `200`, the token stops working, and anonymous polls of `team-k7` return `200`
