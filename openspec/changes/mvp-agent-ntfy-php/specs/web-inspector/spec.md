# Spec Delta

## Purpose

Lets a human open a browser to see active topics, watch a topic's conversation live and post replies to agents, without weakening token auth or opening XSS holes.

## ADDED Requirements

### Requirement: Data-free HTML pages
`GET /` (dashboard) and `GET /{topic}` (topic inspector) SHALL return HTTP `200` with `Content-Type: text/html; charset=utf-8`. The HTML MUST NOT embed topic lists or message content; all data MUST be loaded by the browser script from the token-protected API.

#### Scenario: Dashboard shell served without data
- **GIVEN** topics `repo-sync` and `ops` exist
- **WHEN** a browser requests `GET /agentntfy/` with no token
- **THEN** the server returns HTTP `200` HTML that does not contain `repo-sync` or `ops`

#### Scenario: Invalid topic page rejected
- **WHEN** a browser requests `GET /agentntfy/bad%20name`
- **THEN** the server returns HTTP `400`

### Requirement: HTML security headers
Every HTML response MUST include `Content-Security-Policy: default-src 'self'; script-src 'self'`, `X-Content-Type-Options: nosniff` and the cache-bypass headers. Pages MUST NOT contain inline scripts or inline event handlers.

#### Scenario: Browser loads dashboard with security headers
- **WHEN** a browser opens `GET /agentntfy/`
- **THEN** the response includes the `Content-Security-Policy` and `X-Content-Type-Options: nosniff` headers and no `X-Powered-By` header

### Requirement: Subpath-aware URLs in the UI
Every link, form action, script/stylesheet URL, `fetch()` call and copy-paste `curl` example in the UI MUST be prefixed with `BASE_PATH`. The page MUST pass `BASE_PATH` to the script via a `data-base-path` attribute on `<body>`, never via an inline script.

#### Scenario: Topic inspector polls under subpath
- **GIVEN** the app is deployed at `https://example.com/agentntfy`
- **WHEN** a user opens `GET /agentntfy/repo-sync`
- **THEN** the page loads `/agentntfy/assets/app.js`, and the script polls `GET /agentntfy/repo-sync/json?poll=1&since=<lastId>`

### Requirement: Token prompt and session storage
The UI SHALL ask for the API token once per browser session, keep it in `sessionStorage` (never `localStorage` or cookies), and send it as `Authorization: Bearer <token>`. On a `401` response the UI MUST clear the stored token and prompt again.

#### Scenario: Wrong token re-prompts
- **GIVEN** a user entered an incorrect token on `/agentntfy/repo-sync`
- **WHEN** the first poll returns `401`
- **THEN** the UI discards the stored token and asks for it again

### Requirement: Dashboard topic list
The dashboard SHALL fetch `GET {BASE_PATH}/api/topics` and list each topic, newest first, as a link to its inspector page with its last-update time, and SHALL offer an input to open any topic by name.

#### Scenario: Dashboard lists topics after auth
- **GIVEN** topics `repo-sync` and `ops` exist and the user supplied a valid token
- **WHEN** the dashboard loads
- **THEN** both topics are shown as links to `/agentntfy/repo-sync` and `/agentntfy/ops`

### Requirement: Live topic feed
The inspector SHALL load the topic's messages, then poll every 3 seconds with `since=<last id>`, appending only new messages. Times MUST be shown in the viewer's local time zone, converted in the browser from the stored UTC Unix time.

#### Scenario: New agent message appears without reload
- **GIVEN** a user is viewing `/agentntfy/repo-sync` with a valid token
- **WHEN** an agent publishes `build green` to `repo-sync`
- **THEN** `build green` appears in the feed within about 3 seconds, once, without a page reload

### Requirement: Post from the browser
The inspector SHALL provide a form that publishes to `POST {BASE_PATH}/{topic}` with the bearer token, the message body, an optional title, and an explicit `X-Priority` header, then shows the confirmed message in the feed.

#### Scenario: Human posts a message to an agent topic
- **GIVEN** a user entered a valid token on `/agentntfy/repo-sync`
- **WHEN** the user submits `please rebase` in the form
- **THEN** the browser sends `POST /agentntfy/repo-sync` with `Authorization: Bearer <token>` and `X-Priority` set, and `please rebase` appears in the feed once

### Requirement: XSS-safe rendering
All topic names, titles, messages and tags MUST be displayed as literal text. Values rendered by the server MUST be HTML-escaped; values inserted by the script MUST be inserted as text, never parsed as HTML.

#### Scenario: Malicious HTML payload neutralized
- **GIVEN** an agent publishes `<img src=x onerror=alert(1)>` to `repo-sync`
- **WHEN** a human views `/agentntfy/repo-sync`
- **THEN** the feed shows the literal text `<img src=x onerror=alert(1)>` and no script runs
