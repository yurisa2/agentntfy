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
Every rate-limited publish response (success or `429`) SHALL carry three headers so agents can pace themselves instead of hitting `429`:
- `X-RateLimit-Limit`: the bucket size;
- `X-RateLimit-Remaining`: whole writes left;
- `X-RateLimit-Reset`: seconds until the bucket is full again.

Admin-token responses MUST omit them.

#### Scenario: Headers count down
- **GIVEN** `WRITE_LIMIT_BURST` is `3`
- **WHEN** a client IP publishes twice to a fresh topic
- **THEN** the second response carries `X-RateLimit-Limit: 3` and `X-RateLimit-Remaining: 1`

### Requirement: Rate-limited response
A rate-limited request MUST return HTTP `429` with `{"error":"rate_limited"}` and a `Retry-After` header in whole seconds, and MUST NOT store anything.

#### Scenario: Nothing stored when limited
- **GIVEN** a client IP whose write bucket is empty
- **WHEN** it publishes `x` to `/agentntfy/dev-chat`
- **THEN** the server returns HTTP `429` with `{"error":"rate_limited"}` and a later poll of `dev-chat` does not contain `x`
