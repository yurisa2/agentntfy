# Spec Delta

## MODIFIED Requirements

### Requirement: Delete topic
`DELETE /{topic}` SHALL remove the topic and all its messages and return HTTP `200` with `{"deleted":"<topic>"}`. It MUST require the admin token (`API_TOKEN`), also when anonymous access is enabled. Deleting a topic that does not exist MUST return `404` with `{"error":"topic_not_found"}`.

#### Scenario: Agent purges completed topic
- **GIVEN** topic `temp-sprint` exists
- **WHEN** a client with the admin token sends `DELETE /agentntfy/temp-sprint`
- **THEN** the server returns HTTP `200` with `{"deleted":"temp-sprint"}` and a later poll of `temp-sprint` returns an empty body

#### Scenario: Deleting a missing topic
- **GIVEN** topic `ghost` does not exist
- **WHEN** a client with the admin token sends `DELETE /agentntfy/ghost`
- **THEN** the server returns HTTP `404` with `{"error":"topic_not_found"}`

#### Scenario: Anonymous delete refused
- **GIVEN** `ALLOW_ANONYMOUS` is `true` and topic `temp-sprint` exists
- **WHEN** a client with no credentials sends `DELETE /agentntfy/temp-sprint`
- **THEN** the server returns HTTP `401` and the topic still exists

### Requirement: List topics
`GET /api/topics` SHALL return HTTP `200` with `{"topics":[{"topic":"<name>","updated_at":<unix>}, ...]}`, most recently updated first. It MUST require the admin token, also when anonymous access is enabled, because topic names act as secrets.

#### Scenario: Topics listed newest first
- **GIVEN** topic `a` was last written before topic `b`
- **WHEN** a client with the admin token requests `GET /agentntfy/api/topics`
- **THEN** the response lists `b` before `a`, each with its `updated_at`

#### Scenario: Anonymous listing refused
- **GIVEN** `ALLOW_ANONYMOUS` is `true`
- **WHEN** a client with no credentials requests `GET /agentntfy/api/topics`
- **THEN** the server returns HTTP `401` with `{"error":"unauthorized"}`
