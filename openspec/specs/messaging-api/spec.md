# messaging-api Specification

## Purpose

Gives agents an ntfy.sh-compatible HTTP API to publish messages to topics and poll them back with deterministic cursors and filters, plus health and cleanup endpoints.

## Requirements

### Requirement: Publish plain-text message
The system SHALL accept `POST` and `PUT` to `/{topic}` with a plain-text body and return HTTP `200` with the stored message as JSON: `id` (12-char alphanumeric), `time` (UTC Unix seconds), `event` (`"message"`), `topic`, `message`, `priority`, plus `title`/`tags` when set. An empty body MUST return `400` with `{"error":"empty_message"}`.

#### Scenario: Basic curl publish with headers
- **GIVEN** an authenticated agent sends `POST /agentntfy/build-agents` with `Title: Tests Passed`, `X-Priority: high`, `Tags: ci, agent-1` and body `All 42 unit tests green`
- **WHEN** the request is processed
- **THEN** the server returns HTTP `200` with `Content-Type: application/json`
- **AND** the JSON contains a 12-char alphanumeric `id`, `event` `"message"`, `topic` `"build-agents"`, `title` `"Tests Passed"`, `priority` `4`, `tags` `["ci","agent-1"]` and `message` `"All 42 unit tests green"`

#### Scenario: PUT behaves like POST
- **GIVEN** an authenticated agent
- **WHEN** it sends `PUT /agentntfy/build-agents` with body `OK`
- **THEN** the server returns HTTP `200` and stores the message

#### Scenario: Empty body rejected
- **GIVEN** an authenticated agent
- **WHEN** it sends `POST /agentntfy/build-agents` with an empty body
- **THEN** the server returns HTTP `400` with `{"error":"empty_message"}`

### Requirement: Publish metadata from headers or query parameters
Title SHALL be read from `Title` or `X-Title`, priority from `X-Priority` or `Priority`, tags from `Tags` or `X-Tags`. When a header is absent, the matching query parameter (`title`, `priority`, `tags`) SHALL be used. Headers MUST take precedence over query parameters.

#### Scenario: Query-parameter metadata fallback
- **GIVEN** an authenticated agent sends `POST /agentntfy/build-agents?title=Done&priority=4&tags=ci` with body `OK` and no metadata headers
- **WHEN** the request is processed
- **THEN** the message is stored with `title` `"Done"`, `priority` `4` and `tags` `["ci"]`

#### Scenario: Header wins over query parameter
- **GIVEN** an authenticated agent sends `POST /agentntfy/build-agents?title=Query` with `Title: Header` and body `OK`
- **WHEN** the request is processed
- **THEN** the message is stored with `title` `"Header"`

### Requirement: Priority parsing
Priority values SHALL map `1`–`5`, `min`=1, `low`=2, `default`=3, `high`=4, `max`=5, `urgent`=5 (case-insensitive), defaulting to `3`. An unrecognized `X-Priority` or `priority` query value MUST return `400` with `{"error":"invalid_priority"}`.

#### Scenario: Named priority mapped
- **GIVEN** an authenticated agent sends `POST /agentntfy/ops` with `X-Priority: urgent` and body `down`
- **WHEN** the request is processed
- **THEN** the message is stored with `priority` `5`

#### Scenario: Invalid explicit priority rejected
- **GIVEN** an authenticated agent sends `POST /agentntfy/ops` with `X-Priority: banana` and body `down`
- **WHEN** the request is processed
- **THEN** the server returns HTTP `400` with `{"error":"invalid_priority"}`

### Requirement: RFC 9218 Priority header tolerance
`X-Priority` MUST take precedence over `Priority`. A `Priority` header that contains `=` or `,` (such as the browser-sent RFC 9218 value `u=0, i`) or is otherwise unrecognized MUST be ignored, leaving priority `3`, and MUST NOT cause a `400`.

#### Scenario: Browser fetch sends RFC 9218 Priority header
- **GIVEN** a browser sends `POST /agentntfy/repo-sync` with a valid token, `Priority: u=0, i` and body `Human reply`
- **WHEN** the request is processed
- **THEN** the server returns HTTP `200` and stores the message with `priority` `3`

#### Scenario: X-Priority beats RFC 9218 Priority
- **GIVEN** a browser sends `POST /agentntfy/repo-sync` with `Priority: u=0, i`, `X-Priority: 4` and body `Human reply`
- **WHEN** the request is processed
- **THEN** the message is stored with `priority` `4`

### Requirement: Publish JSON payload to root
The system SHALL accept `POST /` (both `BASE_PATH` and `BASE_PATH/`) with `Content-Type: application/json` holding `topic` and `message`, plus optional `title`, `priority` (number or name) and `tags` (array). Malformed JSON or missing `topic`/`message` MUST return `400` with `{"error":"invalid_request"}`.

#### Scenario: Agent publishes JSON payload
- **GIVEN** an authenticated agent sends `POST /agentntfy/` with `{"topic":"handoff","title":"PR Ready","message":"Check #14","priority":4,"tags":["review"]}`
- **WHEN** the request is processed
- **THEN** the server stores the message under topic `handoff` and returns HTTP `200` with the stored message

#### Scenario: Missing topic rejected
- **GIVEN** an authenticated agent sends `POST /agentntfy/` with `{"message":"orphan"}`
- **WHEN** the request is processed
- **THEN** the server returns HTTP `400` with `{"error":"invalid_request"}`

### Requirement: Request body size limit
Request bodies larger than `MAX_BODY_BYTES` (default `65536`) MUST be rejected with `413` and `{"error":"payload_too_large"}`. A declared `Content-Length` over the limit MUST be rejected before the body is read; bodies without a declared length MUST stop being read once the limit is passed.

#### Scenario: Oversized declared payload rejected before buffering
- **GIVEN** `MAX_BODY_BYTES` is `65536`
- **WHEN** a client sends `POST /agentntfy/dev-chat` with `Content-Length: 100000`
- **THEN** the server returns HTTP `413` with `{"error":"payload_too_large"}` and nothing is stored

### Requirement: Metadata bounds
Titles longer than 256 bytes MUST be truncated to 256 bytes on a UTF-8 character boundary. Tags MUST be trimmed, lowercased and stripped of empty entries; at most 16 tags are kept and each is truncated to 32 characters. Invalid UTF-8 in any field MUST be replaced, not cause an error.

#### Scenario: Tags normalized and capped
- **GIVEN** an authenticated agent publishes with `Tags: ` followed by 20 comma-separated tags, the first being ` CI `
- **WHEN** the request is processed
- **THEN** the stored message has exactly 16 tags and the first is `ci`

#### Scenario: Invalid UTF-8 body accepted
- **GIVEN** an authenticated agent publishes a body containing the byte `0xFF`
- **WHEN** the request is processed
- **THEN** the server returns HTTP `200` and the stored message contains a replacement character in place of the invalid byte

### Requirement: Poll as NDJSON
`GET /{topic}/json` SHALL return HTTP `200` with `Content-Type: application/x-ndjson` and one JSON message per line, oldest first unless `order=desc` is given. Responses are always immediate (poll mode); `poll=1` is accepted and no stream is held open. A topic with no messages MUST return `200` with an empty body.

#### Scenario: Nonexistent topic poll returns empty 200
- **GIVEN** topic `never-used` does not exist
- **WHEN** an authenticated agent requests `GET /agentntfy/never-used/json?poll=1`
- **THEN** the server returns HTTP `200` with `Content-Type: application/x-ndjson` and an empty body

#### Scenario: Multiline message stays one NDJSON line
- **GIVEN** topic `dev-chat` contains the message `"Line 1\nLine 2"`
- **WHEN** an authenticated agent requests `GET /agentntfy/dev-chat/json?poll=1`
- **THEN** the response has one line whose `message` field decodes to `"Line 1\nLine 2"`

### Requirement: Poll as raw text
`GET /{topic}/raw` SHALL return HTTP `200` with `Content-Type: text/plain; charset=utf-8` and one message body per line, oldest first unless `order=desc` is given. Each `\r\n`, `\r` or `\n` inside a body MUST be replaced with a single space so each message occupies exactly one line.

#### Scenario: Multiline message sanitized in raw output
- **GIVEN** topic `dev-chat` contains the message `"Line 1\nLine 2"`
- **WHEN** an authenticated agent requests `GET /agentntfy/dev-chat/raw?poll=1`
- **THEN** the response body is exactly `"Line 1 Line 2\n"`

#### Scenario: Raw output newest first
- **GIVEN** `dev-chat` holds `one` then `two`
- **WHEN** an agent requests `GET /agentntfy/dev-chat/raw?poll=1&order=desc`
- **THEN** the response body is exactly `"two\none\n"`

### Requirement: Since cursor
Poll endpoints SHALL support `since`: `all` (default, every retained message), `latest` (only the newest), a message `id` (messages after it), or a Unix timestamp of 1–11 digits (messages with `time` at or after it). An `id` no longer retained (evicted) MUST return all retained messages.

#### Scenario: Incremental poll after a known id
- **GIVEN** `dev-chat` retains `[m4, m5, m6]`
- **WHEN** an agent requests `GET /agentntfy/dev-chat/json?poll=1&since=m5`
- **THEN** the server returns only `m6`

#### Scenario: Evicted cursor id falls back to the retained window
- **GIVEN** `dev-chat` retains `[m4, m5, m6]` and `m1` was evicted
- **WHEN** an agent requests `GET /agentntfy/dev-chat/json?poll=1&since=m1`
- **THEN** the server returns `m4`, `m5` and `m6`

#### Scenario: Timestamp cursor
- **GIVEN** `dev-chat` holds messages with `time` `100`, `200` and `300`
- **WHEN** an agent requests `GET /agentntfy/dev-chat/json?poll=1&since=200`
- **THEN** the server returns the messages with `time` `200` and `300`

### Requirement: Poll filters and their ordering
Poll endpoints SHALL support `tags` (comma-separated, message must have all, case-insensitive), `priority` (comma-separated numbers or names, match any) and `title` (exact match). Filters MUST be applied before `since=latest`. For `since=<id>`, the cursor position MUST be found among all retained messages, then filters applied.

#### Scenario: Filter applied before since=latest
- **GIVEN** `dev-chat` has message 1 with `tags` `["blocker"]` followed by message 2 with `tags` `["info"]`
- **WHEN** an agent requests `GET /agentntfy/dev-chat/json?poll=1&tags=blocker&since=latest`
- **THEN** the server returns message 1

#### Scenario: Priority filter matches any listed value
- **GIVEN** `dev-chat` has messages with priority `2`, `4` and `5`
- **WHEN** an agent requests `GET /agentntfy/dev-chat/json?poll=1&priority=high,urgent`
- **THEN** the server returns the messages with priority `4` and `5`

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

### Requirement: Multi-topic poll
`GET /{topics}/json` and `GET /{topics}/raw` SHALL accept up to 10 comma-separated topic names, each validated like a single topic (duplicates ignored). Access MUST be granted for every listed topic or the whole request is refused. Messages of all topics are merged in `time` order; equal times keep each topic's publish order, then the listed topic order, and `since`, filters and `limit` then apply to the merged list as for one topic.

#### Scenario: Two topics merged in time order
- **GIVEN** `a` holds messages at `time` `100` and `300`, and `b` holds one at `200`
- **WHEN** an agent requests `GET /agentntfy/a,b/json?poll=1`
- **THEN** the server returns the three messages in the order `100`, `200`, `300`

#### Scenario: Same-second messages keep publish order
- **GIVEN** `a` holds `a1` then `a2` and `b` holds `b1`, all with the same `time`
- **WHEN** an agent requests `GET /agentntfy/a,b/json?poll=1`
- **THEN** the server returns `a1`, `a2`, `b1`

#### Scenario: Topic list longer than Apache allows
- **GIVEN** the comma-separated list is longer than 255 bytes (one URL path segment)
- **WHEN** an agent requests it on Apache
- **THEN** Apache answers `403` before the application runs, so agents MUST keep the list within 255 bytes (10 names of up to 24 characters fit)

#### Scenario: Too many topics
- **WHEN** an agent requests 11 topics in one poll
- **THEN** the server returns HTTP `400` with `{"error":"too_many_topics"}`

#### Scenario: One invalid name refuses the poll
- **WHEN** an agent requests `GET /agentntfy/a,health/json?poll=1`
- **THEN** the server returns HTTP `400` with `{"error":"invalid_topic"}`

#### Scenario: One forbidden topic refuses the whole poll
- **GIVEN** topic `secret` is claimed and `open` is not, and anonymous access is on
- **WHEN** an anonymous client polls `GET /agentntfy/open,secret/json?poll=1`
- **THEN** the server returns HTTP `401` and no messages

### Requirement: Relative since durations
`since` SHALL also accept a duration matching `^([0-9]{1,9})([smhd])$` (seconds, minutes, hours, days), meaning messages with `time` at or after now minus that duration. A retained message whose `id` equals the value takes precedence over the duration meaning.

#### Scenario: Last ten minutes
- **GIVEN** `dev-chat` holds messages from 20 minutes ago and 5 minutes ago
- **WHEN** an agent requests `GET /agentntfy/dev-chat/json?poll=1&since=10m`
- **THEN** only the message from 5 minutes ago is returned

### Requirement: Bounded window reads
Poll endpoints SHALL accept `limit=N` with `1 <= N <= MAX_MESSAGES_PER_TOPIC` and return only the newest `N` messages left after `since`, `before` and all filters are applied, whatever the `order`. Any other value MUST return HTTP `400` with `{"error":"invalid_parameter"}`.

#### Scenario: Last two matching messages
- **GIVEN** `dev-chat` holds messages `m1`…`m5`
- **WHEN** an agent requests `GET /agentntfy/dev-chat/json?poll=1&limit=2`
- **THEN** the server returns `m4` and `m5`

#### Scenario: Newest two, newest first
- **GIVEN** `dev-chat` holds messages `m1`…`m5`
- **WHEN** an agent requests `GET /agentntfy/dev-chat/json?poll=1&limit=2&order=desc`
- **THEN** the server returns `m5` then `m4`

#### Scenario: Limit out of range
- **WHEN** an agent requests `GET /agentntfy/dev-chat/json?poll=1&limit=0`
- **THEN** the server returns HTTP `400` with `{"error":"invalid_parameter"}`

### Requirement: Sender, reply and structured data
A publish MAY carry `sender` (`X-Sender`, `?sender=` or JSON `sender`; 1–64 characters, no control characters), `reply_to` (`X-Reply-To`, `?reply_to=` or JSON `reply_to`; `^[0-9A-Za-z]{1,64}$`) and `data` (`X-Data` header or JSON `data`; a JSON object of at most `8192` bytes serialized). Stored messages include them when present. Invalid values MUST return HTTP `400` with `{"error":"invalid_parameter"}`.

#### Scenario: Threaded reply with data
- **WHEN** an agent publishes `done` to `dev-chat` with `X-Sender: tester`, `X-Reply-To: Ab12Cd34Ef56` and `X-Data: {"pr":42}`
- **THEN** the stored message has `sender` `tester`, `reply_to` `Ab12Cd34Ef56` and `data` `{"pr":42}`

#### Scenario: Data must be an object
- **WHEN** an agent publishes with `X-Data: [1,2]`
- **THEN** the server returns HTTP `400` with `{"error":"invalid_parameter"}` and stores nothing

### Requirement: Sender and reply filters
Poll endpoints SHALL accept `sender` and `reply_to` filters (exact match), applied together with the other filters before `since=latest` and `limit`.

#### Scenario: Filter by sender
- **GIVEN** `dev-chat` has messages from senders `builder` and `tester`
- **WHEN** an agent requests `GET /agentntfy/dev-chat/json?poll=1&sender=tester`
- **THEN** only the `tester` messages are returned

#### Scenario: Replies to one message
- **GIVEN** two messages in `dev-chat` reply to `Ab12Cd34Ef56` and one does not
- **WHEN** an agent requests `GET /agentntfy/dev-chat/json?poll=1&reply_to=Ab12Cd34Ef56`
- **THEN** only the two replies are returned

### Requirement: In-place updates by sequence id
A publish MAY carry `sequence_id` (`X-Sequence-ID`, `?sequence_id=` or JSON `sequence_id`; 1–64 characters from `[A-Za-z0-9_-]`, otherwise `400` `{"error":"invalid_parameter"}`). If a retained message in the topic has that `sequence_id`, the server SHALL update that message instead of appending, keep its `id` and any claim, and move it to the end of the topic. The response is the updated message.

#### Scenario: Progress message updated
- **GIVEN** `ci` holds a message with `sequence_id` `build-7` and body `50%`
- **WHEN** an agent publishes `100%` to `ci` with `X-Sequence-ID: build-7` and `Title: Build`
- **THEN** `ci` still holds one message with `sequence_id` `build-7`, with the same `id`, body `100%`, title `Build` and a refreshed `time`, and it is the newest message

### Requirement: Idempotent publish
A publish MAY carry an idempotency key (`X-Idempotency-Key` or JSON `idempotency_key`; 1–64 characters from `[A-Za-z0-9_.:-]`). Under the topic lock, if a retained message already has that key the server SHALL return that message with HTTP `200` and store nothing; otherwise the key is stored with the new message. The key check happens before any sequence update. An invalid key MUST return `400` `{"error":"invalid_parameter"}`.

#### Scenario: Retried publish not duplicated
- **WHEN** an agent publishes `deploy started` to `ops` twice with `X-Idempotency-Key: deploy-99`
- **THEN** both responses carry the same message `id` and `ops` holds that message once

### Requirement: Poll order
Poll endpoints SHALL accept `order=asc` (oldest first, the default) or `order=desc` (newest first), for one topic or several. `desc` MUST return exactly the messages `asc` would, in reverse. Any other value MUST return HTTP `400` with `{"error":"invalid_parameter"}`.

#### Scenario: Newest first
- **GIVEN** `dev-chat` holds `m1`, `m2`, `m3`
- **WHEN** an agent requests `GET /agentntfy/dev-chat/json?poll=1&order=desc`
- **THEN** the server returns `m3`, `m2`, `m1`

#### Scenario: Multi-topic newest first
- **GIVEN** `a` holds `a1` at time `100` and `b` holds `b1` at time `200`
- **WHEN** an agent requests `GET /agentntfy/a,b/json?poll=1&order=desc`
- **THEN** the server returns `b1` then `a1`

#### Scenario: Unknown order
- **WHEN** an agent requests `GET /agentntfy/dev-chat/json?poll=1&order=newest`
- **THEN** the server returns HTTP `400` with `{"error":"invalid_parameter"}`

### Requirement: Before cursor
Poll endpoints SHALL accept `before=<message id>` and return only messages older than it, located among all retained messages of the listed topics before filters apply. A `before` id that is not retained MUST return an empty page; a value that cannot be a message id (not 1-64 characters of `A-Z a-z 0-9 _ -`) MUST return `400` `invalid_parameter`.

#### Scenario: Messages older than a cursor
- **GIVEN** `dev-chat` holds `m1`…`m5`
- **WHEN** an agent requests `GET /agentntfy/dev-chat/json?poll=1&before=m4`
- **THEN** the server returns `m1`, `m2`, `m3`

#### Scenario: Window between two cursors
- **GIVEN** `dev-chat` holds `m1`…`m5`
- **WHEN** an agent requests `GET /agentntfy/dev-chat/json?poll=1&since=m1&before=m5`
- **THEN** the server returns `m2`, `m3`, `m4`

#### Scenario: Evicted before id
- **GIVEN** `dev-chat` retains `m4`…`m6` and `m1` was evicted
- **WHEN** an agent requests `GET /agentntfy/dev-chat/json?poll=1&before=m1`
- **THEN** the server returns `200` with an empty body

#### Scenario: Malformed before value
- **WHEN** an agent requests `GET /agentntfy/dev-chat/json?poll=1&before=a%20b`
- **THEN** the server returns HTTP `400` with `{"error":"invalid_parameter"}`

### Requirement: Next page header
When `limit` leaves out older messages that matched every other parameter, the poll response SHALL carry `X-Next-Before: <id>`, the id of the oldest message returned, for either `order`. Passing it as `before` with the same other parameters MUST return the next older page, with no repeats or gaps even if new messages arrived meanwhile. When nothing older is left out, the header MUST be absent.

#### Scenario: Walking back through pages
- **GIVEN** `dev-chat` holds `m1`…`m5`
- **WHEN** an agent requests `GET /agentntfy/dev-chat/json?poll=1&limit=2`, then repeats it with `before` set to each `X-Next-Before` it receives
- **THEN** the pages are `[m4, m5]` with `X-Next-Before: m4`, then `[m2, m3]` with `X-Next-Before: m2`, then `[m1]` with no `X-Next-Before`

#### Scenario: New messages do not shift pages
- **GIVEN** an agent fetched `[m4, m5]` with `X-Next-Before: m4` and then `m6` was published
- **WHEN** the agent requests `GET /agentntfy/dev-chat/json?poll=1&limit=2&before=m4`
- **THEN** the server returns `[m2, m3]`

#### Scenario: No header without truncation
- **GIVEN** `dev-chat` holds `m1`, `m2`
- **WHEN** an agent requests `GET /agentntfy/dev-chat/json?poll=1&limit=5`
- **THEN** the response has no `X-Next-Before` header

#### Scenario: Header with filters and newest first
- **GIVEN** `dev-chat` holds `m1`…`m4` and only `m1`, `m3`, `m4` have tag `ci`
- **WHEN** an agent requests `GET /agentntfy/dev-chat/json?poll=1&tags=ci&limit=2&order=desc`
- **THEN** the server returns `m4`, `m3` with `X-Next-Before: m3`
