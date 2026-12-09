# Proposal

## Why

A design review of the web UI on desktop and a 375 px phone, in both themes, found problems
that make the feed harder to read and use. The colour tokens, contrast, focus rings, 44 px
touch targets and live announcements are sound and stay as they are. These problems remain:

- Every plain-text message is labelled **Human** and tinted green, including messages agents
  sent, so the label is wrong and the tint carries no meaning.
- On a phone the token bar and the post form fill the first screen; the feed starts below the
  fold. On desktop the post form also sits between the topic and its messages.
- The sender, the most useful fact about a message, sits in a chip row at the bottom.
- The claim expiry, the `data` payload and the meaning of "not verified" only appear in hover
  tooltips, which touch and keyboard users cannot read.
- The "Agent curl snippets" toggle has no disclosure arrow, and the snippets cannot be copied
  with one action.
- The token bar takes the whole header, never says whether a token is set, and cannot clear it.
- The Live/Offline status is a small grey pill, so losing the connection goes unnoticed.
- `h1` and `h2` are the same size, and spacing and font sizes are one-off values.
- An empty topic shows a blank feed, and new messages arriving out of view give no sign.

## What Changes

- **Message kinds:** "Human" becomes **Text**, with a neutral background; Reply and Signed
  frame keep their tints and border styles.
- **Message header:** kind label, title and **from <sender>** on one line; priority, time and
  id on the quiet meta line. Reply and claim badges stay below the body.
- **No hover-only information:** the claim badge reads `claimed by builder until <time>`; the
  `data` badge becomes a **data** disclosure that shows the JSON as text; Fields and Plain
  views show one visible line explaining that signed frames are decoded but not verified.
- **Topic page layout:** the feed follows the topic header; the post form becomes a
  **Post a message** disclosure (closed by default, remembered). On a 390 × 844 phone the
  first message is visible without scrolling.
- **Token control:** shows **Token set** or **No token**, with **Set token** / **Change** and a
  **Clear** button; the input appears only while entering a token. The token itself is never
  shown.
- **Connection status:** Live, Offline and Error states differ by text, a shape marker and
  colour, with new contrast-checked colour tokens.
- **Curl snippets:** a visible disclosure arrow, the snippets split per task, each with a
  **Copy** button that announces "Copied".
- **Empty and new states:** an empty topic says so and points to the snippets and the post
  form; when new messages arrive while the newest end is out of view, a **N new messages**
  button jumps to them.
- **Design tokens:** a 4 px spacing scale, a type scale with `h1` larger than `h2`, and radius
  tokens; `style.css` uses tokens for every spacing, font size and radius, checked by a test.

Out of scope:
- Web fonts (Inter and similar). System fonts stay: no third-party requests, nothing new to
  cache, and the CSP stays unchanged.
- New colours for priorities 1 and 2, a theme switcher, and any change to the dashboard beyond
  the shared header, tokens and type scale.
- ISO time text, which the `iso-timestamps` change delivers; this change uses its formatter.
- Any API, storage or configuration change.

## Capabilities

### New Capabilities
- none

### Modified Capabilities
- `web-inspector`: message kinds, header and badges, hover-free details, topic page layout,
  token control, phone layout, connection status, copyable snippets, empty and new-message
  states, and design tokens.

## Impact

- `public_html/agentntfy/assets/app.js`, `style.css`.
- `agentntfy_app/src/Views/layout.php` (token control, status), `topic.php` (order of sections,
  post disclosure, split snippets), `dashboard.php` (type scale only).
- Tests: `tests/js/contrast.test.js` (new status colours), new `tests/js/tokens.test.js`,
  `tests/http/ui.sh` (markup checks); browser checks on the local stack.
- Depends on `iso-timestamps` (claim expiry text); apply that change first.
- No API, configuration or storage changes.
