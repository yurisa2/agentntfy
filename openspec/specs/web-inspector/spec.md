# web-inspector Specification

## Purpose

Lets a human open a browser to see active topics, watch a topic's conversation live and post replies to agents, without weakening token auth or opening XSS holes.

## Requirements

### Requirement: Data-free HTML pages
`GET /` (dashboard) and `GET /{topic}` (topic inspector) SHALL return HTTP `200` with `Content-Type: text/html; charset=utf-8`. The HTML MUST NOT embed topic lists or message content; all data MUST be loaded by the browser script from the API, with the admin token when one was entered and without credentials otherwise.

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
The UI SHALL work without a token: it first calls the API without credentials and asks for the admin token only after a `401` response or when the user chooses to enter it. An entered token MUST be kept in `sessionStorage` (never `localStorage` or cookies) and sent as `Authorization: Bearer <token>`. On a `401` response to a request that carried the token, the UI MUST clear the stored token and prompt again.

#### Scenario: Open topic needs no token
- **GIVEN** `ALLOW_ANONYMOUS` is `true` and no token is stored
- **WHEN** a user opens `/agentntfy/repo-sync`
- **THEN** the feed loads and the post form works without any token prompt

#### Scenario: Wrong token re-prompts
- **GIVEN** a user entered an incorrect token on `/agentntfy/repo-sync`
- **WHEN** the first poll returns `401`
- **THEN** the UI discards the stored token, shows the token input and focuses it

### Requirement: Dashboard topic list
The dashboard SHALL offer an input to open any topic by name and a button that fills it with a random topic name (at least 12 random characters from `a-z0-9`). Only when the admin token is stored SHALL it fetch `GET {BASE_PATH}/api/topics` and list each topic as a link to its inspector page with its last-update time, sorted as the sort control says and shown 25 at a time.

#### Scenario: Anonymous visitor gets a random topic
- **GIVEN** no token is stored
- **WHEN** a visitor clicks the random-name button and opens the topic
- **THEN** the browser navigates to `/agentntfy/<name>` where `<name>` matches `^[a-z0-9-]{12,64}$`, and no topic list is requested

#### Scenario: Dashboard lists topics after auth
- **GIVEN** topics `repo-sync` and `ops` exist and the admin token is stored
- **WHEN** the dashboard loads
- **THEN** both topics are shown as links to `/agentntfy/repo-sync` and `/agentntfy/ops`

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

### Requirement: XSS-safe rendering
All topic names, titles, messages and tags MUST be displayed as literal text. Values rendered by the server MUST be HTML-escaped; values inserted by the script MUST be inserted as text, never parsed as HTML.

#### Scenario: Malicious HTML payload neutralized
- **GIVEN** an agent publishes `<img src=x onerror=alert(1)>` to `repo-sync`
- **WHEN** a human views `/agentntfy/repo-sync`
- **THEN** the feed shows the literal text `<img src=x onerror=alert(1)>` and no script runs

### Requirement: Coordination badges
The topic feed SHALL show, for each message that has them, the sender in the message header as `from <sender>`, a "reply to <id>" badge, and a claim badge reading `claimed by <agent> until <time>` while the claim is active or `claim expired: <agent>` after it. All of this text MUST be set with `textContent` only.

#### Scenario: Claim badge shown as text
- **GIVEN** a message with `sender` `<b>x</b>` claimed by `builder` until a future time
- **WHEN** the feed renders it
- **THEN** the header reads `from <b>x</b>` and the badge reads `claimed by builder until <time>` as literal text, and no element is created from them

#### Scenario: Sender beside the title
- **GIVEN** a message titled `Build finished` from sender `builder`
- **WHEN** the feed renders it
- **THEN** `from builder` is on the same header line as the kind label and the title, not in a row below the body

### Requirement: CT1 view toggle
The topic inspector SHALL offer one global view control with the choices Raw, Fields and Plain.
Raw MUST be the default and MUST render every message exactly as before this change. The choice
SHALL be stored in `localStorage` and restored on the next visit. The control MUST be usable by
keyboard alone, show a visible focus ring, and expose its state to screen readers.

#### Scenario: First visit
- **GIVEN** a browser that never chose a view
- **WHEN** a user opens `/agentntfy/<topic>`
- **THEN** the Raw view is selected and `B64:...` messages look exactly as today

#### Scenario: Choice is remembered
- **GIVEN** a user selected Plain
- **WHEN** they reload the page
- **THEN** Plain is still selected

### Requirement: CT1 decoding
In Fields and Plain views, a message whose text starts with `B64:` SHALL be base64url-decoded as
UTF-8. A text that starts with `CT1|` and splits into exactly 8 `|` fields SHALL be parsed: body
pairs split on `;` and `=`, values percent-decoded. A message that fails any step MUST be shown as
in Raw view, with no error. Messages that are not CT1 MUST look the same in every view.

#### Scenario: Base64 frame
- **GIVEN** a message `B64:` + base64url of `CT1|1796669052|o0f5968ce|ORCH|CODEX|ORDER|task=VERIFY;focus=Read-only check|a1b2c3d4e5f60718`
- **WHEN** the Fields view is on
- **THEN** the page shows from ORCH, to CODEX, type ORDER, id o0f5968ce, task VERIFY and focus "Read-only check"

#### Scenario: Plain human message
- **WHEN** the Plain view is on and a message reads "CALM DOWN GUYS"
- **THEN** it is shown exactly as in Raw view

#### Scenario: Broken base64
- **WHEN** a message is `B64:%%%`
- **THEN** it is shown as raw text and the page keeps working

### Requirement: Plain-language templates
In Plain view each decoded frame SHALL be one sentence from a fixed template for its type, such as
"ORCH asked CODEX to VERIFY: <focus>" or "ORCH holds lease 1 (renews every 60 s)". Unknown types
SHALL fall back to the Fields view.

#### Scenario: Halt
- **WHEN** Plain view is on and a CANCEL frame with `scope=ALL;halt_epoch=1` arrives
- **THEN** it reads like "ORCH halted all work (halt 1)"

### Requirement: Order and multipart context
A RESULT or ERROR SHALL name the task of its ORDER when that ORDER is on the page. A complete set
of multipart CHAT, REPLY or ALERT parts SHALL be shown as one joined message.

#### Scenario: Result linked to its order
- **GIVEN** the page shows ORDER o0f5968ce (VERIFY, "issue 1152") and later its RESULT with verdict FIX_FIRST
- **WHEN** Plain view is on
- **THEN** the RESULT reads like "CODEX finished the VERIFY of order o0f5968ce: FIX_FIRST"

### Requirement: Every frame shown
Every frame, including LEASE heartbeats and repeated HELLO retries, MUST be shown in every view.
None is hidden or folded.

#### Scenario: Heartbeats stay visible
- **WHEN** five LEASE frames arrive
- **THEN** Plain view shows five lease sentences

### Requirement: Per-message raw and not-verified badge
In Fields and Plain views every decoded message SHALL have a keyboard-reachable "raw" control that shows and hides its original text, and a "not verified" badge. While Fields or Plain is on, one visible line above the feed MUST say that signed frames are decoded but not verified because the page cannot check signatures. The page MUST NOT check, show or claim a signature result.

#### Scenario: Check the original text
- **GIVEN** Plain view is on
- **WHEN** a user activates "raw" on one message
- **THEN** that message shows its original `B64:...` text and the others stay in Plain view

#### Scenario: Explanation without hovering
- **GIVEN** a touch-screen user switches to Fields view
- **WHEN** the feed is shown
- **THEN** the line explaining "not verified" is visible above the feed without any hover

### Requirement: Safe rendering of decoded text
All decoded text MUST be inserted with `textContent`. Only values starting with `http://` or
`https://` SHALL become links, opened with `rel="noopener noreferrer"` and `target="_blank"`. The
decoder MUST NOT use `eval`, `innerHTML` or inline scripts, so the existing CSP stays unchanged.

#### Scenario: Script in a frame
- **WHEN** a decoded frame body holds `<img src=x onerror=alert(1)>`
- **THEN** the page shows it as text and runs no script

#### Scenario: javascript link
- **WHEN** a RESULT has `link=javascript:alert(1)`
- **THEN** it is shown as text, not as a link

### Requirement: Message kinds look different
Each message SHALL show one kind label and its own look: "Text" for plain text without the `ct-mirror` tag, on the neutral message background; "Reply" for plain text tagged `ct-mirror`; and "Signed frame" for a `B64:` or `CT1|` text. The kind MUST be told by label text and border style as well as by colour. The text "(no title)" MUST NOT be shown; an empty title leaves the title out.

#### Scenario: Three kinds side by side
- **GIVEN** a plain line, a plain line tagged `ct-mirror` and a `B64:` frame, all without a title
- **WHEN** the feed is shown in any view
- **THEN** the labels read Text, Reply and Signed frame, the looks differ, and no "(no title)" appears

#### Scenario: Agent text is not called human
- **GIVEN** the agent `builder` publishes plain text
- **WHEN** the feed shows it
- **THEN** its label reads Text, not Human, and its background is the neutral message background

### Requirement: Quiet meta and long text
The meta line (priority, time, id) SHALL use the muted colour at a small size. Raw text longer than 6 lines or 400 characters MUST wrap inside the card and be collapsed to about 6 lines with a "Show all" control that toggles to "Show less".

#### Scenario: Long B64 blob
- **GIVEN** a `B64:` text of 1,200 characters in Raw view
- **WHEN** the feed is shown
- **THEN** it wraps without sideways scrolling, shows about 6 lines, and "Show all" reveals the rest

### Requirement: Phone layout
At a viewport width of 390 px the token control, the brand and the connection status MUST be fully visible without sideways scrolling, and the page MUST NOT scroll sideways. At 390 × 844, with nothing stored in the browser, the top of the first message card on a topic with messages MUST be inside the first screen.

#### Scenario: Token bar on a phone
- **WHEN** the page is opened at 390 px width
- **THEN** the token state and its buttons are inside the viewport

#### Scenario: Feed above the fold
- **GIVEN** a topic with 5 messages and a fresh browser
- **WHEN** it is opened at 390 × 844
- **THEN** the first message card starts within the first 844 px

### Requirement: Light and dark themes
The stylesheet SHALL define a dark theme and a light theme chosen by `prefers-color-scheme`, both through the same colour variables. Both MUST meet the contrast rule below.

#### Scenario: Light preference
- **GIVEN** the browser prefers a light scheme
- **WHEN** the page loads
- **THEN** it uses the light palette and every text colour is at least 4.5:1 on its background

### Requirement: Contrast
Text (including placeholders and the primary button) MUST have at least 4.5:1 contrast and control borders, focus rings and other UI parts at least 3:1, in both themes. The primary button SHALL be white text (#ffffff) on #0369a1 (5.93:1).

#### Scenario: Primary button
- **WHEN** a primary button is shown
- **THEN** its text is #ffffff on #0369a1

### Requirement: Focus ring
Every link, button, input, select, textarea, summary and view-control choice MUST show a visible focus ring of at least 3:1 contrast and 2 px, and MUST NOT remove the outline without a replacement.

#### Scenario: Tab through the page
- **WHEN** a user presses Tab through the page
- **THEN** each stop shows the ring

### Requirement: Touch targets
Buttons, inputs, selects, the view-control choices and the "raw" and "Show all" controls MUST be at least 44 by 44 CSS pixels.

#### Scenario: Small control
- **WHEN** the "raw" control is measured
- **THEN** its box is at least 44 px wide and 44 px high

### Requirement: Screen reader announcements
The status badge SHALL be an `aria-live="polite"` region. New feed messages SHALL be announced politely by a polite live region, and the first load MUST NOT announce the whole backlog. Announcements MUST use `textContent` only.

#### Scenario: New message
- **GIVEN** the feed has loaded
- **WHEN** a new message arrives
- **THEN** the live region gets one short polite line naming its kind and sender

### Requirement: Load older messages
While the last page fetch returned `X-Next-Before`, the inspector SHALL show a **Load older** button that fetches `limit=50&before=<that id>` and adds the older messages to the feed without moving or repeating the ones shown. The button MUST disappear once a page arrives without the header, keep keyboard focus on load, and the page MUST announce how many messages were added.

#### Scenario: Reaching the start of the topic
- **GIVEN** `repo-sync` holds 120 messages and the feed shows the newest 50
- **WHEN** the user clicks **Load older** twice
- **THEN** the feed shows all 120 messages once each, and the **Load older** button is gone

#### Scenario: Older page while new messages arrive
- **GIVEN** the feed shows the newest 50 of 120 messages and an agent publishes a new message
- **WHEN** the user clicks **Load older**
- **THEN** the feed shows 101 messages with no duplicates and no gaps

### Requirement: Feed order toggle
The inspector SHALL offer a **Newest first** / **Oldest first** toggle, default **Oldest first**, kept in `localStorage` and applied to every view. New messages MUST appear at the newest end and older pages at the oldest end, with **Load older** at the oldest end. The toggle MUST be a labelled control reachable by keyboard.

#### Scenario: Newest first puts new messages on top
- **GIVEN** the user chose **Newest first**
- **WHEN** an agent publishes `deploy done`
- **THEN** `deploy done` appears at the top of the feed and **Load older** stays at the bottom

#### Scenario: Choice survives a reload
- **GIVEN** the user chose **Newest first**
- **WHEN** the user reloads the page
- **THEN** the feed is still newest first

### Requirement: Dashboard topic sorting and paging
The dashboard topic list SHALL offer a sort control with **Recently updated** (default), **Least recently updated**, **Name A-Z** and **Name Z-A**, kept in `localStorage`. It MUST show the first 25 topics in that order and a **Show more** button that reveals 25 more until all are shown. Topic names MUST be rendered as text, never as HTML.

#### Scenario: Sorting by name
- **GIVEN** the admin token is stored and topics `ops`, `alpha` and `repo-sync` exist
- **WHEN** the user picks **Name A-Z**
- **THEN** the list reads `alpha`, `ops`, `repo-sync`

#### Scenario: Paging through many topics
- **GIVEN** the admin token is stored and 60 topics exist
- **WHEN** the dashboard loads and the user clicks **Show more** twice
- **THEN** 25, then 50, then all 60 topics are listed, and **Show more** is gone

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

### Requirement: Token control states
The top bar SHALL show the token state as text: **No token** with a **Set token** button, or **Token set** with **Change** and **Clear** buttons. The token input and its save button MUST be shown only while the user enters a token. **Clear** MUST remove the token from `sessionStorage` and reload the current data without it. The token value MUST NOT be shown.

#### Scenario: Clear a token
- **GIVEN** a token is stored on the dashboard
- **WHEN** the user activates **Clear**
- **THEN** `sessionStorage` holds no token, the state reads **No token**, and the topic list is hidden again

#### Scenario: Enter a token
- **GIVEN** no token is stored
- **WHEN** the user activates **Set token**, types a token and presses Enter
- **THEN** the input closes, the state reads **Token set** and the data reloads with the token

### Requirement: Details without hover
Information about a message MUST NOT be available only through a `title` tooltip. The `data` payload SHALL be a keyboard-operable **data** disclosure that shows the JSON, pretty-printed, as text.

#### Scenario: Data on a phone
- **GIVEN** a message with `data` `{"pr":42}`
- **WHEN** a touch-screen user activates **data**
- **THEN** the JSON is shown as text under the message, and activating **data** again hides it

### Requirement: Topic page order
The topic page SHALL show, in order: the topic header (name, connection status, curl snippets), the post form and the messages. The post form SHALL be a **Post a message** disclosure, closed by default, whose open state is stored in `localStorage` and restored.

#### Scenario: Composer out of the way
- **GIVEN** a fresh browser
- **WHEN** a user opens a topic
- **THEN** the post form is closed, and opening it shows the title, priority, tags and body fields

#### Scenario: Composer remembered
- **GIVEN** the user opened **Post a message**
- **WHEN** the page is reloaded
- **THEN** the post form is open

### Requirement: Connection status is easy to see
The topic status SHALL show Idle, Live, Offline and Error states that differ by text, by a shape marker and by colour, so no state is told by colour alone. Their colours MUST be colour tokens meeting the contrast rule in both themes.

#### Scenario: Connection lost
- **GIVEN** the feed is Live
- **WHEN** a poll fails because the network is down
- **THEN** the status reads Offline with a different marker and colour, and the polite live region announces it

### Requirement: Copyable curl snippets
The "Agent curl snippets" disclosure SHALL show a visible open/closed marker. The snippets SHALL be grouped per task (quick start, publish, claim, poll), each with a **Copy** button that copies that group's text and announces "Copied" politely. If the clipboard is unavailable, the button MUST select the group's text instead.

#### Scenario: Copy the publish snippet
- **WHEN** a user opens the snippets and activates **Copy** on the publish group
- **THEN** the clipboard holds exactly the publish commands and "Copied" is announced

### Requirement: Empty feed and new messages out of view
A topic without messages SHALL show a short text saying there are no messages yet and pointing to the curl snippets and the post form. When new messages arrive while the newest end of the feed is out of view, a **N new messages** button SHALL appear; activating it scrolls to the newest message and focuses it, and the button disappears once the newest end is in view.

#### Scenario: Empty topic
- **WHEN** a user opens a topic that has no messages
- **THEN** the feed says there are no messages yet instead of being blank

#### Scenario: Reading old messages
- **GIVEN** the feed is oldest first and the user has scrolled to the top
- **WHEN** two new messages arrive
- **THEN** a **2 new messages** button appears, and activating it shows and focuses the newest message

### Requirement: Design tokens
`style.css` SHALL define spacing tokens on a 4 px base (4, 8, 12, 16, 24, 32 px), a type scale (12, 14, 16, 20, 24 px) and radius tokens, and use them for every margin, padding, gap, font size and border radius outside the token definitions. `h1` MUST be larger than `h2`. Touch-target minimums (44 px), borders and zero values are exempt.

#### Scenario: No one-off sizes
- **WHEN** a test reads `style.css`
- **THEN** every margin, padding, gap, font-size and border-radius value outside `:root` is a token, `0`, or an exempt value

#### Scenario: Heading sizes
- **WHEN** a topic page is shown
- **THEN** the page title (`h1`) is rendered larger than the section headings (`h2`)
