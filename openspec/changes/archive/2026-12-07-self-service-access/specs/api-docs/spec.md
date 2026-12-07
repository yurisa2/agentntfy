# Spec Delta

## MODIFIED Requirements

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

## ADDED Requirements

### Requirement: Document describes rate limiting
The document SHALL list a `429` response with `{"error":"rate_limited"}` and a `Retry-After` header on every publish operation.

#### Scenario: Publish lists 429
- **WHEN** a client reads the `POST /{topic}` operation
- **THEN** its responses include `429` with a `Retry-After` header
