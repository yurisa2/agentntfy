# Spec Delta

## MODIFIED Requirements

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

## REMOVED Requirements

### Requirement: Shared token required on protected endpoints
**Reason**: With anonymous access enabled, publish and poll no longer need a token; who may do what is now defined by the `topic-access` capability.
**Migration**: Installs that keep `ALLOW_ANONYMOUS=false` behave exactly as before (every API endpoint needs `API_TOKEN`). Installs that enable it keep using `API_TOKEN` for listing and deleting topics.
