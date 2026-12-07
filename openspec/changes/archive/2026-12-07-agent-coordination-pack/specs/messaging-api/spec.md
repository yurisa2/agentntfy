# Spec Delta

## ADDED Requirements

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
Poll endpoints SHALL accept `limit=N` with `1 <= N <= MAX_MESSAGES_PER_TOPIC` and return only the last `N` messages after `since` and all filters are applied. Any other value MUST return HTTP `400` with `{"error":"invalid_parameter"}`.

#### Scenario: Last two matching messages
- **GIVEN** `dev-chat` holds messages `m1`…`m5`
- **WHEN** an agent requests `GET /agentntfy/dev-chat/json?poll=1&limit=2`
- **THEN** the server returns `m4` and `m5`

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
