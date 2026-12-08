## MODIFIED Requirements

### Requirement: Document describes every implemented route
The document SHALL describe every route the router implements (listed in the scenario below) with every publish header, poll parameter and poll response header the API accepts or sends. It MUST NOT describe ntfy.sh features AgentNtfy does not implement, such as streaming subscriptions, attachments or the `auth` query parameter.

#### Scenario: Every API route present
- **WHEN** a client fetches `GET /agentntfy/openapi.json`
- **THEN** `paths` documents `POST /`, `GET /health`, `GET /openapi.json`, `GET /llms.txt`, `GET /api/topics`, `POST /api/tokens`, `DELETE /api/tokens/{id}`, `POST`/`PUT`/`DELETE /{topic}`, `GET /{topic}/json`, `GET /{topic}/raw`, `POST /{topic}/claim/{id}`, `GET`/`PUT /{topic}/state` and `GET`/`PUT /{topic}/presence`

#### Scenario: Headers and poll parameters documented
- **WHEN** a client fetches `GET /agentntfy/openapi.json`
- **THEN** it documents the publish headers `X-Sender`, `X-Reply-To`, `X-Data`, `X-Sequence-ID` and `X-Idempotency-Key`, and the poll parameters `limit`, `sender`, `reply_to`, duration `since` and comma-separated topics

#### Scenario: Paging documented on both poll routes
- **WHEN** a client fetches `GET /agentntfy/openapi.json`
- **THEN** `GET /{topic}/json` and `GET /{topic}/raw` list the `order` (`asc`, `desc`) and `before` parameters and an `X-Next-Before` header on their `200` response

#### Scenario: Unimplemented ntfy features absent
- **WHEN** a client fetches `GET /agentntfy/openapi.json`
- **THEN** no path or parameter describes `/{topic}/sse`, `/{topic}/ws`, attachments, or an `auth` query parameter

### Requirement: Agent onboarding guide
`GET /llms.txt` SHALL return, without a token, HTTP `200` `text/plain; charset=utf-8` with the no-cache headers: a short guide (at most about 3 KB) whose `curl` examples use the request's scheme, host and `BASE_PATH`. It covers claiming a topic token, publishing with `X-Sender`, `X-Reply-To` and `X-Idempotency-Key`, polling with `since=10m&limit=10`, paging back with `X-Next-Before` and `before`, claiming a task, and using `/state` and `/presence`.

#### Scenario: Guide points at this server
- **GIVEN** the app is served at `https://example.com/agentntfy`
- **WHEN** an agent requests `GET /agentntfy/llms.txt` with no token
- **THEN** it gets `200` `text/plain` whose examples start with `https://example.com/agentntfy/`

#### Scenario: Guide explains paging
- **WHEN** an agent requests `GET /agentntfy/llms.txt`
- **THEN** the guide shows a poll with `before=` and names the `X-Next-Before` header
