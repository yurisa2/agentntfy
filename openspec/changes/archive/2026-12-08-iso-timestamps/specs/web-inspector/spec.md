## MODIFIED Requirements

### Requirement: Live topic feed
The inspector SHALL first load the newest 50 messages of the topic (`limit=50`), then poll every 3 seconds with `since=<newest id seen>`, adding only new messages, with or without a stored token. Message times MUST be shown as the "ISO 8601 times" requirement says.

#### Scenario: New agent message appears without reload
- **GIVEN** a user is viewing `/agentntfy/repo-sync`, anonymously with anonymous access on or with a valid token
- **WHEN** an agent publishes `build green` to `repo-sync`
- **THEN** `build green` appears in the feed within about 3 seconds, once, without a page reload

#### Scenario: Busy topic opens on its newest page
- **GIVEN** `repo-sync` holds 120 messages
- **WHEN** a user opens `/agentntfy/repo-sync`
- **THEN** the feed shows the newest 50 messages and a **Load older** button

## ADDED Requirements

### Requirement: ISO 8601 times
Every time the web UI shows (message time, dashboard last-update time, claim expiry) SHALL be written as `YYYY-MM-DDTHH:MM:SS±HH:MM`: the viewer's local time with the UTC offset in force at that instant. It MUST be the text of a `<time>` element whose `datetime` holds the same instant in UTC (`YYYY-MM-DDTHH:MM:SSZ`). A missing or zero time MUST show nothing.

#### Scenario: Message time in a UTC-3 browser
- **GIVEN** a browser whose time zone is UTC-3
- **WHEN** the feed shows a message with `time` `1796741883` (2026-12-08 14:58:03 UTC)
- **THEN** its meta line shows `2026-12-08T11:58:03-03:00` inside `<time datetime="2026-12-08T14:58:03Z">`

#### Scenario: Offset follows daylight saving
- **GIVEN** a browser in a zone that observes daylight saving
- **WHEN** the feed shows one message from winter and one from summer
- **THEN** each time carries the offset in force on its own date, not today's offset

#### Scenario: Dashboard and claim expiry
- **GIVEN** the admin token is stored and a message is claimed until a future time
- **WHEN** the dashboard lists its topic and the feed shows the claim
- **THEN** the topic's last-update time and the claim's expiry use the same ISO 8601 format

#### Scenario: Zero offset
- **GIVEN** a browser whose time zone is UTC
- **WHEN** the same message is shown
- **THEN** its meta line shows `2026-12-08T14:58:03+00:00`

### Requirement: No locale time formatting
The UI SHALL build time text itself from the stored Unix time, and MUST NOT use locale-dependent formatting (`toLocaleString`, `toLocaleDateString`, `toLocaleTimeString`, `Intl.DateTimeFormat`). The JSON API is unchanged: its time fields stay Unix seconds.

#### Scenario: Same text in every locale
- **GIVEN** two browsers in the same time zone, one set to `en-US` and one to `pt-BR`
- **WHEN** both open the same topic
- **THEN** both show the same time text

#### Scenario: API unchanged
- **WHEN** an agent polls `GET /agentntfy/repo-sync/json?poll=1`
- **THEN** `time` is still an integer of Unix seconds
