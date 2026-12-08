## MODIFIED Requirements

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

## ADDED Requirements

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
