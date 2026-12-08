# api-docs Specification

## Purpose

Gives agents, tools and people a machine-readable OpenAPI description of the AgentNtfy HTTP API, served by the app itself and kept in step with the routes it actually implements.

## Requirements

### Requirement: OpenAPI document endpoint
The server SHALL serve an OpenAPI 3.0.x document as JSON at `GET {BASE_PATH}/openapi.json`, with `Content-Type: application/json`. The route MUST work without a token, even when `API_TOKEN` is set and `ALLOW_ANONYMOUS` is false.

#### Scenario: Fetching the document without a token
- **GIVEN** `API_TOKEN` is `secret123` and the app is mounted at `/agentntfy`
- **WHEN** a client requests `GET /agentntfy/openapi.json` with no token
- **THEN** the server returns HTTP `200` with `Content-Type: application/json`
- **AND** the body parses as JSON whose `openapi` field starts with `3.0.`

#### Scenario: Document served while the server is unconfigured
- **GIVEN** `API_TOKEN` is empty and `ALLOW_ANONYMOUS` is false
- **WHEN** a client requests `GET /agentntfy/openapi.json`
- **THEN** the server returns HTTP `200` with the document, not `503`

### Requirement: OpenAPI document is cache-safe
The OpenAPI response MUST carry the same cache-bypass headers as every other dynamic response (`Cache-Control: no-store, no-cache, must-revalidate, max-age=0, private`, `Pragma: no-cache`, `Expires: 0`), so Varnish or a CDN never serves a stale copy after a deploy.

#### Scenario: Cache headers on the document
- **WHEN** a client requests `GET /agentntfy/openapi.json`
- **THEN** the response includes `Cache-Control: no-store, no-cache, must-revalidate, max-age=0, private`

### Requirement: Subpath-correct server URL
The document's `servers` list MUST contain exactly one entry, whose `url` equals the detected `BASE_PATH` (for example `/agentntfy`, or `/` when mounted at the root). It MUST NOT be derived from the request's `Host` header.

#### Scenario: Mounted under /agentntfy
- **GIVEN** the app is mounted at `/agentntfy`
- **WHEN** a client requests `GET /agentntfy/openapi.json` with header `Host: evil.example`
- **THEN** `servers[0].url` is `/agentntfy`

### Requirement: Document describes every implemented route
The document SHALL describe every route the router implements (listed in the scenario below) with every publish header, poll parameter and poll response header the API accepts or sends. It MUST NOT describe ntfy.sh features AgentNtfy does not implement, such as streaming subscriptions, attachments or the `auth` query parameter.

#### Scenario: Every API route present
- **WHEN** a client fetches `GET /agentntfy/openapi.json`
- **THEN** `paths` documents `POST /`, `GET /health`, `GET /openapi.json`, `GET /llms.txt`, `GET /api/topics`, `POST /api/tokens`, `DELETE /api/tokens/{id}`, `POST /api/deploy`, `POST`/`PUT`/`DELETE /{topic}`, `GET /{topic}/json`, `GET /{topic}/raw`, `POST /{topic}/claim/{id}`, `GET`/`PUT /{topic}/state` and `GET`/`PUT /{topic}/presence`

#### Scenario: Headers and poll parameters documented
- **WHEN** a client fetches `GET /agentntfy/openapi.json`
- **THEN** it documents the publish headers `X-Sender`, `X-Reply-To`, `X-Data`, `X-Sequence-ID` and `X-Idempotency-Key`, and the poll parameters `limit`, `sender`, `reply_to`, duration `since` and comma-separated topics

#### Scenario: Paging documented on both poll routes
- **WHEN** a client fetches `GET /agentntfy/openapi.json`
- **THEN** `GET /{topic}/json` and `GET /{topic}/raw` list the `order` (`asc`, `desc`) and `before` parameters and an `X-Next-Before` header on their `200` response

#### Scenario: Deploy endpoint documented with its signature
- **WHEN** a client fetches `GET /agentntfy/openapi.json`
- **THEN** `POST /api/deploy` documents the `X-Deploy-Timestamp` and `X-Deploy-Signature` headers, the `sha`, `mode` and `run_id` body fields, every response including `409 older_than_live`, the `version` field of `/health`, and the `404` returned when deploys are off

#### Scenario: Unimplemented ntfy features absent
- **WHEN** a client fetches `GET /agentntfy/openapi.json`
- **THEN** no path or parameter describes `/{topic}/sse`, `/{topic}/ws`, attachments, or an `auth` query parameter

### Requirement: Document describes authentication
The document SHALL declare an HTTP bearer security scheme and an `X-Api-Key` header scheme for the admin token, and leave `GET /health` and `GET /openapi.json` without security. `GET /api/topics` and `DELETE /{topic}` MUST always list both schemes. Publish and poll operations MUST list both schemes, plus an empty security requirement (`{}`, credentials optional) exactly when the server runs with `ALLOW_ANONYMOUS=true`, so the served document matches the live configuration.

#### Scenario: Protected and public operations
- **WHEN** a client reads the document
- **THEN** `POST /{topic}` and `GET /{topic}/json` list both security schemes
- **AND** `GET /health` has an empty `security` list

#### Scenario: Anonymous mode reflected in the served document
- **GIVEN** the server runs with `ALLOW_ANONYMOUS=true`
- **WHEN** a client fetches `GET /agentntfy/openapi.json`
- **THEN** the `security` of `POST /{topic}` and `GET /{topic}/json` contains `{}`, and that of `DELETE /{topic}` and `GET /api/topics` does not

### Requirement: Document describes inputs and errors
For each operation the document SHALL list the accepted headers and query aliases:
- publish: `Title`/`X-Title`/`title`/`t`, `Priority`/`X-Priority`/`priority`/`p`, `Tags`/`X-Tags`/`tags`/`ta`;
- poll: `poll`, `since`, `priority`, `tags`.

It SHALL also list every status code the operation can return, with the `{"error": "<code>"}` body.

#### Scenario: Publish errors documented
- **WHEN** a client reads the `POST /{topic}` operation
- **THEN** its responses include `200`, `400` (`empty_message`, `invalid_priority`, `invalid_topic`), `401`, `413`, `503` and `507`

#### Scenario: Priority header tolerance documented
- **WHEN** a client reads the `Priority` header parameter of `POST /{topic}`
- **THEN** its description states that RFC 9218 values such as `u=0, i` are ignored and the priority defaults to `3`

### Requirement: Document describes rate limiting
The document SHALL list a `429` response with `{"error":"rate_limited"}` and a `Retry-After` header on every publish operation.

#### Scenario: Publish lists 429
- **WHEN** a client reads the `POST /{topic}` operation
- **THEN** its responses include `429` with a `Retry-After` header

### Requirement: Agent onboarding guide
`GET /llms.txt` SHALL return, without a token, HTTP `200` `text/plain; charset=utf-8` with the no-cache headers: a short guide (at most about 3 KB) whose `curl` examples use the request's scheme, host and `BASE_PATH`. It covers claiming a topic token, publishing with `X-Sender`, `X-Reply-To` and `X-Idempotency-Key`, polling with `since=10m&limit=10`, paging back with `X-Next-Before` and `before`, claiming a task, and using `/state` and `/presence`.

#### Scenario: Guide points at this server
- **GIVEN** the app is served at `https://example.com/agentntfy`
- **WHEN** an agent requests `GET /agentntfy/llms.txt` with no token
- **THEN** it gets `200` `text/plain` whose examples start with `https://example.com/agentntfy/`

#### Scenario: Guide explains paging
- **WHEN** an agent requests `GET /agentntfy/llms.txt`
- **THEN** the guide shows a poll with `before=` and names the `X-Next-Before` header
