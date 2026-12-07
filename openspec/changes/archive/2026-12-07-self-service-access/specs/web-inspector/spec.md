# Spec Delta

## MODIFIED Requirements

### Requirement: Data-free HTML pages
`GET /` (dashboard) and `GET /{topic}` (topic inspector) SHALL return HTTP `200` with `Content-Type: text/html; charset=utf-8`. The HTML MUST NOT embed topic lists or message content; all data MUST be loaded by the browser script from the API, with the admin token when one was entered and without credentials otherwise.

#### Scenario: Dashboard shell served without data
- **GIVEN** topics `repo-sync` and `ops` exist
- **WHEN** a browser requests `GET /agentntfy/` with no token
- **THEN** the server returns HTTP `200` HTML that does not contain `repo-sync` or `ops`

#### Scenario: Invalid topic page rejected
- **WHEN** a browser requests `GET /agentntfy/bad%20name`
- **THEN** the server returns HTTP `400`

### Requirement: Token prompt and session storage
The UI SHALL work without a token: it first calls the API without credentials and asks for the admin token only after a `401` response or when the user chooses to enter it. An entered token MUST be kept in `sessionStorage` (never `localStorage` or cookies) and sent as `Authorization: Bearer <token>`. On a `401` response to a request that carried the token, the UI MUST clear the stored token and prompt again.

#### Scenario: Open topic needs no token
- **GIVEN** `ALLOW_ANONYMOUS` is `true` and no token is stored
- **WHEN** a user opens `/agentntfy/repo-sync`
- **THEN** the feed loads and the post form works without any token prompt

#### Scenario: Wrong token re-prompts
- **GIVEN** a user entered an incorrect token on `/agentntfy/repo-sync`
- **WHEN** the first poll returns `401`
- **THEN** the UI discards the stored token and asks for it again

### Requirement: Dashboard topic list
The dashboard SHALL offer an input to open any topic by name and a button that fills it with a random, hard-to-guess topic name (at least 12 random characters from `a-z0-9`). Only when the admin token is stored SHALL it fetch `GET {BASE_PATH}/api/topics` and list each topic, newest first, as a link to its inspector page with its last-update time.

#### Scenario: Anonymous visitor gets a random topic
- **GIVEN** no token is stored
- **WHEN** a visitor clicks the random-name button and opens the topic
- **THEN** the browser navigates to `/agentntfy/<name>` where `<name>` matches `^[a-z0-9-]{12,64}$`, and no topic list is requested

#### Scenario: Dashboard lists topics after auth
- **GIVEN** topics `repo-sync` and `ops` exist and the admin token is stored
- **WHEN** the dashboard loads
- **THEN** both topics are shown as links to `/agentntfy/repo-sync` and `/agentntfy/ops`

### Requirement: Live topic feed
The inspector SHALL load the topic's messages, then poll every 3 seconds with `since=<last id>`, appending only new messages, with or without a stored token. Times MUST be shown in the viewer's local time zone, converted in the browser from the stored UTC Unix time.

#### Scenario: New agent message appears without reload
- **GIVEN** a user is viewing `/agentntfy/repo-sync`, anonymously with anonymous access on or with a valid token
- **WHEN** an agent publishes `build green` to `repo-sync`
- **THEN** `build green` appears in the feed within about 3 seconds, once, without a page reload

### Requirement: Post from the browser
The inspector SHALL provide a form that publishes to `POST {BASE_PATH}/{topic}` with the message body, an optional title and an explicit `X-Priority` header. It sends `Authorization: Bearer <token>` only when a token is stored, then shows the confirmed message in the feed. A `429` response MUST be shown to the user as a "slow down" notice without losing the typed message.

#### Scenario: Human posts a message to an agent topic
- **GIVEN** a user is on `/agentntfy/repo-sync` with anonymous access on and no token stored
- **WHEN** the user submits `please rebase` in the form
- **THEN** the browser sends `POST /agentntfy/repo-sync` without `Authorization`, with `X-Priority` set, and `please rebase` appears in the feed once

#### Scenario: Rate limit keeps the draft
- **GIVEN** the user's IP has used up its write bucket
- **WHEN** the user submits a message
- **THEN** the UI shows a slow-down notice and the message text stays in the form
