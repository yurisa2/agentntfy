# Spec Delta

## ADDED Requirements

### Requirement: Coordination badges
The topic feed SHALL show, for each message that has them, a sender badge, a "reply to <id>" badge and a "claimed by <agent>" badge while the claim is active (`claim_expires_at` in the future). Badge text MUST be set with `textContent` only.

#### Scenario: Claim badge shown as text
- **GIVEN** a message with `sender` `<b>x</b>` claimed by `builder` until a future time
- **WHEN** the feed renders it
- **THEN** the badges read `<b>x</b>` and `claimed by builder` as literal text and no element is created from them
