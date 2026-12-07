## ADDED Requirements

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
In Fields and Plain views every decoded message SHALL have a keyboard-reachable "raw" control that
shows and hides its original text, and a "not verified" badge with the tooltip "The page cannot
check signatures". The page MUST NOT check, show or claim a signature result.

#### Scenario: Check the original text
- **GIVEN** Plain view is on
- **WHEN** a user activates "raw" on one message
- **THEN** that message shows its original `B64:...` text and the others stay in Plain view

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
Each message SHALL show one kind label and its own look: "Human" for plain text without the `ct-mirror` tag, "Reply" for plain text tagged `ct-mirror`, and "Signed frame" for a `B64:` or `CT1|` text. The kind MUST be told by label text as well as by colour. The text "(no title)" MUST NOT be shown; an empty title leaves the title out.

#### Scenario: Three kinds side by side
- **GIVEN** a plain line, a plain line tagged `ct-mirror` and a `B64:` frame, all without a title
- **WHEN** the feed is shown in any view
- **THEN** the labels read Human, Reply and Signed frame, the looks differ, and no "(no title)" appears

### Requirement: Quiet meta and long text
The meta line (priority, time, id) SHALL use the muted colour at a small size. Raw text longer than 6 lines or 400 characters MUST wrap inside the card and be collapsed to about 6 lines with a "Show all" control that toggles to "Show less".

#### Scenario: Long B64 blob
- **GIVEN** a `B64:` text of 1,200 characters in Raw view
- **WHEN** the feed is shown
- **THEN** it wraps without sideways scrolling, shows about 6 lines, and "Show all" reveals the rest

### Requirement: Phone layout
At a viewport width of 390 px the top bar MUST wrap so the token input and the "Set Token" button are fully visible without sideways scrolling. The page MUST NOT scroll sideways at 390 px.

#### Scenario: Token bar on a phone
- **WHEN** the page is opened at 390 px width
- **THEN** the token input and "Set Token" are both inside the viewport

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
