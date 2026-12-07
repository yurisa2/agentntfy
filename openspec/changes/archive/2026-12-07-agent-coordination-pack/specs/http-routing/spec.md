# Spec Delta

## MODIFIED Requirements

### Requirement: Reserved route names
The names `api`, `assets`, `health`, `index.php`, `favicon.ico`, `robots.txt` and `llms.txt` MUST NOT be usable as topics. A publish, poll or delete targeting a reserved name MUST return HTTP `400` with `{"error":"invalid_topic"}`.

#### Scenario: Publishing to a reserved name
- **GIVEN** an authenticated agent
- **WHEN** it sends `POST /agentntfy/health` with body `hi`
- **THEN** the server returns HTTP `400` with `{"error":"invalid_topic"}`

### Requirement: Uniform JSON error responses
API errors MUST be returned as JSON objects of the form `{"error":"<code>"}` with the matching HTTP status. The only exception is `409 already_claimed`, which also carries `claimed_by` and `claim_expires_at` so the losing agent knows who holds the task. Unexpected server errors MUST return HTTP `500` with `{"error":"internal_error"}`, MUST NOT expose stack traces or file paths, and MUST be logged to the application log.

#### Scenario: Unknown API route
- **GIVEN** an authenticated client
- **WHEN** it sends `PATCH /agentntfy/dev-chat`
- **THEN** the server returns HTTP `405` with `{"error":"method_not_allowed"}`

#### Scenario: Lost claim names the holder
- **GIVEN** agent `a` holds an active claim on message `T1` in `work`
- **WHEN** agent `b` claims `T1`
- **THEN** the body is `{"error":"already_claimed","claimed_by":"a","claim_expires_at":<time>}`
