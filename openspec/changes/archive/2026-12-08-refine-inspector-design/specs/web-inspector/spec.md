## MODIFIED Requirements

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

### Requirement: Phone layout
At a viewport width of 390 px the token control, the brand and the connection status MUST be fully visible without sideways scrolling, and the page MUST NOT scroll sideways. At 390 × 844, with nothing stored in the browser, the top of the first message card on a topic with messages MUST be inside the first screen.

#### Scenario: Token bar on a phone
- **WHEN** the page is opened at 390 px width
- **THEN** the token state and its buttons are inside the viewport

#### Scenario: Feed above the fold
- **GIVEN** a topic with 5 messages and a fresh browser
- **WHEN** it is opened at 390 × 844
- **THEN** the first message card starts within the first 844 px

## ADDED Requirements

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
