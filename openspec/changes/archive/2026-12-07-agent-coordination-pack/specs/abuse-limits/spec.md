# Spec Delta

## ADDED Requirements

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
