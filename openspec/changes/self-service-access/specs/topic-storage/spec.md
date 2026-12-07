# Spec Delta

## ADDED Requirements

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
