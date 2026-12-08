## MODIFIED Requirements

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
