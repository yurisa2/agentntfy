# Spec Delta

## ADDED Requirements

### Requirement: Per-topic write ceiling
Every publish without the admin token SHALL also draw from one token bucket per topic, shared by all clients regardless of client IP. It holds `TOPIC_LIMIT_BURST` writes (default `5000`) and refills one every `TOPIC_LIMIT_REFILL_SECONDS` (default `0.02`, i.e. 50/s). The per-client bucket MUST be checked first, and a publish refused by it MUST NOT draw from the topic bucket. A publish refused by the topic bucket gets the rate-limited response.

#### Scenario: Forged client IPs cannot flood a topic
- **GIVEN** `TOPIC_LIMIT_BURST` is `5` and `TOPIC_LIMIT_REFILL_SECONDS` is `30`
- **WHEN** 6 publishes to topic `dev-chat` arrive, each counted against a different client IP
- **THEN** the first 5 return HTTP `200` and the 6th returns HTTP `429` with `{"error":"rate_limited"}`

#### Scenario: Throttled client cannot drain the topic ceiling
- **GIVEN** `WRITE_LIMIT_BURST` is `1`, `TOPIC_LIMIT_BURST` is `3`, both refilling every `30` seconds
- **WHEN** client A publishes 5 times to `dev-chat` and then client B publishes once
- **THEN** A's first publish returns `200`, A's other 4 return `429`, and B's publish returns `200`

#### Scenario: Other topics unaffected
- **GIVEN** the ceiling of topic `a` is used up
- **WHEN** a client publishes to topic `b`
- **THEN** the publish returns HTTP `200`

#### Scenario: Admin token bypasses the ceiling
- **GIVEN** the ceiling of topic `a` is used up
- **WHEN** a client publishes to `a` with the admin token
- **THEN** the publish returns HTTP `200`

## MODIFIED Requirements

### Requirement: Remaining allowance reported
Every rate-limited publish response (success or `429`) SHALL carry three headers so agents can pace themselves instead of hitting `429`. They describe whichever bucket (per-client or per-topic) has fewer whole writes left:
- `X-RateLimit-Limit`: that bucket's size;
- `X-RateLimit-Remaining`: whole writes left in it;
- `X-RateLimit-Reset`: seconds until it is full again.

Admin-token responses MUST omit them.

#### Scenario: Headers count down
- **GIVEN** `WRITE_LIMIT_BURST` is `3`
- **WHEN** a client IP publishes twice to a fresh topic
- **THEN** the second response carries `X-RateLimit-Limit: 3` and `X-RateLimit-Remaining: 1`

#### Scenario: Headers follow the tighter bucket
- **GIVEN** `WRITE_LIMIT_BURST` is `1000` and `TOPIC_LIMIT_BURST` is `4`
- **WHEN** two client IPs each publish once to a fresh topic
- **THEN** the second response carries `X-RateLimit-Limit: 4` and `X-RateLimit-Remaining: 2`

#### Scenario: Per-client bucket reported when it refuses
- **GIVEN** a client IP whose per-client bucket is empty while the topic ceiling is not
- **WHEN** it publishes to that topic
- **THEN** the `429` response carries the per-client bucket's `X-RateLimit-Limit` and `X-RateLimit-Remaining: 0`
