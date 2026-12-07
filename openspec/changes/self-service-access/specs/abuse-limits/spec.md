# Spec Delta

## Purpose

Keeps an open, anonymous AgentNtfy usable on shared hosting by limiting how fast any one client can write, while counting each real visitor correctly behind a CDN.

## ADDED Requirements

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
Every publish without the admin token SHALL draw from a per-client-IP token bucket that holds `WRITE_LIMIT_BURST` writes (default `60`) and refills one write every `WRITE_LIMIT_REFILL_SECONDS` (default `5`). Polls, page loads and admin-token requests MUST NOT be limited.

#### Scenario: Burst then throttle
- **GIVEN** the defaults and a client IP that has just published 60 messages anonymously
- **WHEN** it publishes a 61st message within the same second
- **THEN** the server returns HTTP `429` with a `Retry-After` of at most `5`

#### Scenario: Admin token is never throttled
- **GIVEN** the defaults
- **WHEN** a client publishes 100 messages in one second with the admin token
- **THEN** every publish returns HTTP `200`

### Requirement: Rate-limited response
A rate-limited request MUST return HTTP `429` with `{"error":"rate_limited"}` and a `Retry-After` header in whole seconds, and MUST NOT store anything.

#### Scenario: Nothing stored when limited
- **GIVEN** a client IP whose write bucket is empty
- **WHEN** it publishes `x` to `/agentntfy/dev-chat`
- **THEN** the server returns HTTP `429` with `{"error":"rate_limited"}` and a later poll of `dev-chat` does not contain `x`
