## MODIFIED Requirements

### Requirement: Health endpoint
`GET /health` SHALL return HTTP `200` with `{"status":"ok","storage_writable":true,"version":"<id>"}` when storage is writable, and HTTP `503` with `{"status":"error","storage_writable":false,"version":"<id>"}` otherwise. `version` is the commit id of the last self-deploy, or `unknown` before the first one. It MUST NOT require a token.

#### Scenario: Healthy server
- **GIVEN** the storage directory is writable and commit `B` was the last self-deploy
- **WHEN** a monitor requests `GET /agentntfy/health`
- **THEN** the server returns HTTP `200` with `{"status":"ok","storage_writable":true,"version":"<B>"}`

#### Scenario: Read-only storage
- **GIVEN** the storage directory is not writable by the PHP process
- **WHEN** a monitor requests `GET /agentntfy/health`
- **THEN** the server returns HTTP `503` with `"storage_writable":false`

#### Scenario: Never self-deployed
- **GIVEN** the code was uploaded by hand and no self-deploy has run
- **WHEN** a monitor requests `GET /agentntfy/health`
- **THEN** the response has `"version":"unknown"`
