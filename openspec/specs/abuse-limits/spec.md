# abuse-limits Specification

## Purpose

Keeps an open, anonymous AgentNtfy usable on shared hosting by limiting how fast any one client can write, while counting each real visitor correctly behind a CDN.

## Requirements

### Requirement: Client IP resolution
The client IP used for rate limits SHALL be `REMOTE_ADDR`. Only when `REMOTE_ADDR` falls inside a CIDR listed in `TRUSTED_PROXIES` SHALL the server use the first address in the header named by `CLIENT_IP_HEADER` (for example `CF-Connecting-IP`). That header MUST be ignored for any other peer.

#### Scenario: Spoofed header from an untrusted peer
- **GIVEN** `TRUSTED_PROXIES` lists only Cloudflare ranges and `CLIENT_IP_HEADER` is `CF-Connecting-IP`
- **WHEN** a client connecting directly from `203.0.113.9` sends `CF-Connecting-IP: 198.51.100.1`
- **THEN** its requests are counted against `203.0.113.9`

#### Scenario: Real visitor behind Cloudflare
- **GIVEN** the same settings and a request arriving from a Cloudflare address with `CF-Connecting-IP: 198.51.100.1`
- **WHEN** rate limits are evaluated
- **THEN** the request is counted against `198.51.100.1`

### Requirement: Write rate limit
Every publish without the admin token SHALL draw from a token bucket keyed by client IP and topic. The bucket holds `WRITE_LIMIT_BURST` writes (default `1000`) and refills one every `WRITE_LIMIT_REFILL_SECONDS` (default `0.1`, i.e. 10/s). There MUST be no daily cap. Polls, page loads and admin-token requests MUST NOT be limited.

#### Scenario: Agent bursts far beyond ntfy.sh limits
- **GIVEN** the defaults
- **WHEN** one client IP publishes 500 messages to topic `ci-status` within a few seconds
- **THEN** every publish returns HTTP `200`

#### Scenario: One busy topic does not starve another
- **GIVEN** `WRITE_LIMIT_BURST` is `3` and a client IP has used its bucket on topic `a`
- **WHEN** the same IP publishes to topic `b`
- **THEN** the publish returns HTTP `200`

#### Scenario: Runaway loop throttled
- **GIVEN** `WRITE_LIMIT_BURST` is `3` and `WRITE_LIMIT_REFILL_SECONDS` is `30`
- **WHEN** a client IP publishes a 4th message to the same topic within a second
- **THEN** the server returns HTTP `429` with a `Retry-After` of at most `30`

#### Scenario: Admin token is never throttled
- **GIVEN** `WRITE_LIMIT_BURST` is `3`
- **WHEN** a client publishes 10 messages in one second to one topic with the admin token
- **THEN** every publish returns HTTP `200`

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

### Requirement: Rate-limited response
A rate-limited request MUST return HTTP `429` with `{"error":"rate_limited"}` and a `Retry-After` header in whole seconds, and MUST NOT store anything.

#### Scenario: Nothing stored when limited
- **GIVEN** a client IP whose write bucket is empty
- **WHEN** it publishes `x` to `/agentntfy/dev-chat`
- **THEN** the server returns HTTP `429` with `{"error":"rate_limited"}` and a later poll of `dev-chat` does not contain `x`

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

### Requirement: Token issuance limits
Non-admin `POST /api/tokens` SHALL draw from a per-client-IP bucket of `TOKEN_ISSUE_BURST` (default `10`) refilling one every `TOKEN_ISSUE_REFILL_SECONDS` (default `360`), answering `429` `{"error":"rate_limited"}` with `Retry-After` when empty. The token store MUST hold at most `MAX_TOKENS` (default `1000`) tokens; beyond that issuing returns HTTP `507` with `{"error":"token_limit_reached"}`.

#### Scenario: Claim spree throttled
- **GIVEN** `TOKEN_ISSUE_BURST` is `2` and refill `360`
- **WHEN** one client IP claims three fresh topics in a row
- **THEN** the third request returns HTTP `429` with `Retry-After`

#### Scenario: Refused attempts and token holders count too
- **GIVEN** `TOKEN_ISSUE_BURST` is `2`
- **WHEN** one client IP claims a fresh topic, is refused `409` on a taken one, then asks for another token with its topic token
- **THEN** the third request returns HTTP `429`, so probing which topics exist and minting tokens in bulk are both throttled

#### Scenario: Token store full
- **GIVEN** `MAX_TOKENS` tokens exist
- **WHEN** the admin requests another token
- **THEN** the server returns HTTP `507` with `{"error":"token_limit_reached"}`

### Requirement: Coordination writes are rate limited
`POST /{topic}/claim/{id}`, `PUT /{topic}/state` and `PUT /{topic}/presence` without the admin token SHALL draw from the same per-client and per-topic write buckets as publishes and carry the same `X-RateLimit-*` headers and `429` response.

#### Scenario: Heartbeat loop throttled
- **GIVEN** `WRITE_LIMIT_BURST` is `3` and refill `30`
- **WHEN** one client sends four presence heartbeats to `team` within a second
- **THEN** the fourth returns HTTP `429`
