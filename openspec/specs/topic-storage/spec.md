# topic-storage Specification

## Purpose

Keeps each topic's messages on disk without a database, safe under concurrent writers on network-backed shared hosting, bounded against abuse, and able to recover from a corrupted file.

## Requirements

### Requirement: Implicit topic creation
A topic SHALL be created automatically on its first successful publish; no separate create call exists.

#### Scenario: First publish creates the topic
- **GIVEN** topic `fresh` does not exist
- **WHEN** an authenticated agent publishes `hello` to `fresh`
- **THEN** the server returns HTTP `200` and `fresh` appears in `GET /agentntfy/api/topics`

### Requirement: Concurrency-safe persistence
Concurrent publishes to the same topic MUST be serialized so none is lost, and a topic's stored data MUST be replaced atomically, so readers never see a partially written file. Messages MUST persist across requests and server restarts.

#### Scenario: Concurrent publishes remain valid and complete
- **GIVEN** topic `agent-bus` is empty
- **WHEN** 20 agents publish to `agent-bus` concurrently against an Apache multi-process server
- **THEN** all 20 requests return HTTP `200`, a poll of `agent-bus` returns 20 messages, and no data is quarantined

#### Scenario: Concurrent publishes to different topics
- **GIVEN** Agent A publishes to `topic-a` while Agent B publishes to `topic-b`
- **WHEN** both requests complete
- **THEN** each topic holds its message and both appear in the topic list

### Requirement: Retention cap per topic
Each topic SHALL keep at most `MAX_MESSAGES_PER_TOPIC` messages (default `500`). When a publish exceeds the cap, the oldest messages MUST be removed first.

#### Scenario: Oldest message evicted
- **GIVEN** `MAX_MESSAGES_PER_TOPIC` is `3` and topic `small` holds `[m1, m2, m3]`
- **WHEN** an agent publishes `m4` to `small`
- **THEN** a poll of `small` returns `[m2, m3, m4]`

### Requirement: Topic count limit
The system SHALL hold at most `MAX_TOPICS` topics (default `100`). Publishing to a new topic when the limit is reached MUST return HTTP `507` with `{"error":"topic_limit_reached"}`; publishing to an existing topic MUST still succeed.

#### Scenario: Topic cap prevents inode exhaustion
- **GIVEN** `MAX_TOPICS` is `100` and 100 topics exist
- **WHEN** a client publishes to a new topic `topic-101`
- **THEN** the server returns HTTP `507` with `{"error":"topic_limit_reached"}` and `topic-101` is not created

#### Scenario: Existing topic still writable at the cap
- **GIVEN** `MAX_TOPICS` is `100`, 100 topics exist and `topic-1` is one of them
- **WHEN** a client publishes to `topic-1`
- **THEN** the server returns HTTP `200`

### Requirement: Index-free topic discovery
The topic list MUST be derived from the stored topic files themselves, with no separate global index, so writes to different topics never contend. Each topic's `updated_at` MUST reflect its last write.

#### Scenario: Topic list matches stored topics
- **GIVEN** topics `topic-a` and `topic-b` were written, then `topic-a` was deleted
- **WHEN** a client lists topics
- **THEN** only `topic-b` is listed

### Requirement: Corrupt topic quarantine
If a stored topic file cannot be parsed, the system MUST move it to a quarantine area (`storage/corrupt/`, named with the topic and a timestamp), log an error, and treat the topic as empty instead of failing every request with `500`.

#### Scenario: Corrupted topic file self-heals on publish
- **GIVEN** the stored file for topic `broken` holds truncated invalid JSON
- **WHEN** an agent publishes a new message to `broken`
- **THEN** the server returns HTTP `200`, the old file is in `storage/corrupt/`, an error is logged, and a poll of `broken` returns only the new message

#### Scenario: Corrupted topic file on poll
- **GIVEN** the stored file for topic `broken` holds invalid JSON
- **WHEN** an agent polls `GET /agentntfy/broken/json?poll=1`
- **THEN** the server returns HTTP `200` with an empty body and the file is quarantined

### Requirement: Message expiry by age
When `MESSAGE_TTL` is greater than `0` (seconds; default `0`, disabled), messages older than `MESSAGE_TTL` MUST NOT be returned by any poll, and MUST be removed from storage the next time their topic is written. A topic left with no messages after expiry MUST be removed from the topic list, and it MUST stop counting toward `MAX_TOPICS`.

#### Scenario: Old message no longer returned
- **GIVEN** `MESSAGE_TTL` is `3600` and topic `dev-chat` holds a message published two hours ago and one published a minute ago
- **WHEN** an agent polls `/agentntfy/dev-chat/json?poll=1`
- **THEN** only the message published a minute ago is returned

#### Scenario: Fully expired topic frees its slot
- **GIVEN** `MESSAGE_TTL` is `3600`, `MAX_TOPICS` is reached, and topic `stale` holds only messages older than one hour
- **WHEN** a client publishes to a new topic
- **THEN** the publish succeeds and `stale` no longer appears in `GET /api/topics`

### Requirement: Lock files do not outlive their topics
Deleting a topic or purging an expired one SHALL also remove its lock file. Orphaned lock files (no topic file, created more than an hour ago) SHALL be removed by occasional garbage collection, never touching `.create.lock`. Removing a lock file MUST NOT let two writers hold the lock for one topic at the same time: after acquiring a lock, a writer MUST confirm the file it locked is still the lock file on disk, and otherwise retry.

#### Scenario: Deleting a topic removes its lock file
- **GIVEN** topic `scratch-1` exists
- **WHEN** it is deleted
- **THEN** neither `storage/topics/scratch-1.json` nor `storage/locks/scratch-1.lock` exists

#### Scenario: Orphaned lock files are collected
- **GIVEN** `storage/locks/old-topic.lock` was created two hours ago and `old-topic` has no topic file, while `storage/locks/live.lock` belongs to an existing topic
- **WHEN** garbage collection runs
- **THEN** `old-topic.lock` is removed and `live.lock` and `.create.lock` remain

#### Scenario: Writer waiting on a removed lock retries
- **GIVEN** a writer has opened `storage/locks/t.lock` and another process removes that file before the writer locks it
- **WHEN** the writer acquires its lock
- **THEN** it detects the lock file is no longer on disk, retries on a fresh lock file, and its publish is stored

#### Scenario: Concurrent publish and delete stay consistent
- **GIVEN** topic `churn` is being deleted and re-created by concurrent publishes and deletes
- **WHEN** they finish
- **THEN** every stored topic file is valid JSON and nothing is quarantined
