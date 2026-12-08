## MODIFIED Requirements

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
The inspector SHALL first load the newest 50 messages of the topic (`limit=50`), then poll every 3 seconds with `since=<newest id seen>`, adding only new messages, with or without a stored token. Times MUST be shown in the viewer's local time zone, converted in the browser from the stored UTC Unix time.

#### Scenario: New agent message appears without reload
- **GIVEN** a user is viewing `/agentntfy/repo-sync`, anonymously with anonymous access on or with a valid token
- **WHEN** an agent publishes `build green` to `repo-sync`
- **THEN** `build green` appears in the feed within about 3 seconds, once, without a page reload

#### Scenario: Busy topic opens on its newest page
- **GIVEN** `repo-sync` holds 120 messages
- **WHEN** a user opens `/agentntfy/repo-sync`
- **THEN** the feed shows the newest 50 messages and a **Load older** button

## ADDED Requirements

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
