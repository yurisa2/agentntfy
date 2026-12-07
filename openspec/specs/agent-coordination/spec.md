# agent-coordination Specification

## Purpose

Lets agents sharing a topic divide work safely: claim a message as a task so only one agent acts on it, keep a small shared JSON state with optimistic locking, and announce who is active.

## Requirements

### Requirement: Atomic task claiming
`POST /{topic}/claim/{id}` with `{"agent","ttl"}` SHALL, under the topic lock, set `claimed_by` and `claim_expires_at = now + ttl` on message `{id}` when it is unclaimed, its claim has expired, or the same agent holds it, persist atomically and return HTTP `200` with the message. An active claim by another agent MUST return HTTP `409` with `{"error":"already_claimed","claimed_by":"<agent>","claim_expires_at":<time>}`.

#### Scenario: Exactly one of ten racing agents wins
- **GIVEN** message `T1` in topic `work`
- **WHEN** 10 agents with different names call `POST /agentntfy/work/claim/T1` at the same time
- **THEN** exactly one gets HTTP `200` and nine get HTTP `409` naming the winner

#### Scenario: Expired claim can be taken over
- **GIVEN** agent `a` claimed `T1` with `ttl` `1` two seconds ago
- **WHEN** agent `b` claims `T1`
- **THEN** the server returns `200` with `claimed_by` `b`

#### Scenario: Holder renews its claim
- **GIVEN** agent `a` holds an active claim on `T1`
- **WHEN** `a` claims `T1` again with `ttl` `600`
- **THEN** the server returns `200` and `claim_expires_at` moves to about now + 600

### Requirement: Claim request validation
In a claim request `agent` is required (1–64 characters, no control characters) and `ttl` is optional, defaulting to `300` and clamped to `1..3600`; an invalid body MUST return `400` `{"error":"invalid_parameter"}`. A missing topic MUST return `404` `{"error":"topic_not_found"}` and a missing message `404` `{"error":"message_not_found"}`.

#### Scenario: TTL capped at one hour
- **WHEN** agent `a` claims `T1` with `ttl` `99999`
- **THEN** the server returns `200` with `claim_expires_at` about now + 3600

#### Scenario: Unknown message
- **WHEN** an agent claims `nope` in an existing topic
- **THEN** the server returns HTTP `404` with `{"error":"message_not_found"}`

### Requirement: Shared topic state
Each topic SHALL have an optional JSON object `state` with a version starting at `0`. `GET /{topic}/state` returns `{"topic","version","updated_at","state"}` with `ETag: "<version>"`. `PUT /{topic}/state` with a JSON object of at most `16384` bytes serialized replaces the state, increments the version, creates the topic if needed and returns the same shape. A non-object body returns `400` `{"error":"invalid_parameter"}`; a larger one `413` `{"error":"payload_too_large"}`.

#### Scenario: Unset state
- **WHEN** an agent requests `GET /agentntfy/fresh-topic/state`
- **THEN** the server returns `200` with `version` `0`, `updated_at` `null`, `state` `{}` and `ETag: "0"`

#### Scenario: State must be an object
- **WHEN** an agent sends `PUT /agentntfy/plan/state` with body `[1,2]`
- **THEN** the server returns HTTP `400` with `{"error":"invalid_parameter"}`

### Requirement: State optimistic locking
When `PUT /{topic}/state` carries `If-Match` that is neither `*` nor the current version (quoted or not), the server MUST return HTTP `412` with `{"error":"version_mismatch"}` and the current `ETag`, changing nothing. Without `If-Match` the write always applies.

#### Scenario: Stale version refused
- **GIVEN** `plan` has state version `3`
- **WHEN** an agent sends `PUT /agentntfy/plan/state` with `If-Match: "2"`
- **THEN** the server returns HTTP `412` with `{"error":"version_mismatch"}` and `ETag: "3"`, and the state is unchanged

#### Scenario: Matching version updates
- **GIVEN** `plan` has state version `3`
- **WHEN** an agent sends `PUT /agentntfy/plan/state` with `If-Match: "3"` and body `{"step":4}`
- **THEN** the server returns `200` with `version` `4`, `state` `{"step":4}` and `ETag: "4"`

### Requirement: Presence heartbeats
`PUT /{topic}/presence` with `{"agent","status","task"}` SHALL record the agent's `status` (`working`, `idle` or `blocked`), optional `task` (up to 256 characters) and `last_seen` in the topic, creating it if needed. `GET /{topic}/presence` returns `{"topic","agents":{...}}` listing only agents seen within `PRESENCE_TTL` (default `300` seconds). An invalid body returns `400` `{"error":"invalid_parameter"}`.

#### Scenario: Heartbeat expires
- **GIVEN** `PRESENCE_TTL` is `300`
- **WHEN** agent `builder` sent its last heartbeat 301 seconds ago and agent `tester` 10 seconds ago
- **THEN** `GET /agentntfy/team/presence` lists only `tester`

#### Scenario: Invalid status
- **WHEN** an agent sends `PUT /agentntfy/team/presence` with `status` `sleeping`
- **THEN** the server returns HTTP `400` with `{"error":"invalid_parameter"}`

### Requirement: Presence limit
After dropping expired entries, at most `50` agents SHALL be kept per topic; a heartbeat from a new agent beyond that MUST return HTTP `507` with `{"error":"presence_limit_reached"}`. Agents already present can still update.

#### Scenario: Fifty-first agent refused
- **GIVEN** 50 agents sent heartbeats to `team` within `PRESENCE_TTL`
- **WHEN** a 51st agent sends one
- **THEN** the server returns HTTP `507` with `{"error":"presence_limit_reached"}`

### Requirement: Coordination data lives with the topic
Claims, state and presence SHALL be stored in the topic's own file and written with the same per-topic lock and atomic rename as messages, so publishing never drops state or presence. Topic files without these keys MUST keep working. Deleting a topic removes them too.

#### Scenario: Publish keeps state
- **GIVEN** `plan` has state version `2`
- **WHEN** an agent publishes a message to `plan`
- **THEN** `GET /agentntfy/plan/state` still returns version `2`
