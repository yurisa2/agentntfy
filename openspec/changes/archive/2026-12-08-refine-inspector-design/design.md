# Design

## Context

The UI is two PHP shells (`dashboard.php`, `topic.php` inside `layout.php`) plus `app.js`, which
builds every message with `createElement`/`textContent`, and `style.css` with colour variables
for a dark and a light theme. `tests/js/contrast.test.js` parses those variables and enforces
4.5:1 for text and 3:1 for UI parts. The CSP forbids inline scripts and styles from other
origins. The review screenshots were taken on the local Docker stack at 800 × 600 and
375 × 812, in dark and light.

## Goals / Non-Goals

**Goals:** fix the ten review findings with the smallest set of new pieces; keep every current
accessibility property (contrast, 44 px targets, focus rings, live regions, keyboard control).

**Non-Goals:** a component library or framework, web fonts, a theme switcher, dashboard
redesign, API changes.

## Decisions

### "Text", not "Human", and a neutral background

The label only ever meant "plain text that is not a CT1 reply". Calling it Text is accurate
for agents and humans alike. Its background becomes the plain message background (`--bg` on
the card surface), so the two tints left (Reply, Signed frame) carry meaning again. The CSS
class `kind-human` becomes `kind-text`. Alternative: guess "human" from the sender. The server
does not know who is human, so any guess would be wrong sometimes.

### Post form as a closed disclosure above the feed

Options were (a) move the form below the feed, (b) a closed disclosure above it, (c) a
floating compose button. (a) puts the form at the far end of a 50-message feed when the order
is oldest first. (c) needs a dialog with focus trapping. (b) keeps the form one line tall and
one keystroke away, and keeps the page in reading order. The `<details>` element gives
keyboard and screen-reader support for free; its open state is stored under
`agentntfy_compose_open`.

### Token control as states, rendered by `app.js`

`layout.php` renders the state text, the buttons and a hidden input form; `app.js` switches
between them. The 401 path (`handleUnauthorized`) opens the input form and focuses it, as
today. **Clear** calls the existing `setToken('')` and `refresh()`. The kind of token (admin or
topic) is not shown: the page could only learn it by probing the API.

### Status marker and colours

The status badge gets a `data-state` attribute (`idle`, `live`, `offline`, `error`) and a
`::before` marker: a filled circle for Live, a hollow circle for Idle, a triangle for Offline
and Error (shapes from CSS borders, no images). New tokens `--ok-bg/--ok-fg`,
`--bad-bg/--bad-fg` per theme join the contrast test. `setText('poll-status', …)` becomes a
`setStatus(state, text)` helper so the state and text never disagree.

### Copy buttons

The single `<pre>` splits into four `<pre>` groups in `topic.php`, each followed by a
**Copy** button whose `data-copy-target` names its `<pre>`. `app.js` copies the `<pre>`'s
`textContent` with `navigator.clipboard.writeText`; on rejection or absence it selects the text
with a `Range` so the user can press Ctrl/Cmd+C. The summary loses `display:flex` (which hides
the marker in Chromium) and uses `list-style: revert` plus a `::marker` rule.

### New-message button with IntersectionObserver

An `IntersectionObserver` watches the card at the newest end (the last card oldest-first, the
first card newest-first). While it is out of view, new messages from polls increase a counter
shown on a **N new messages** button pinned to that end of the viewport. Activating it calls
`scrollIntoView` and focuses the newest card (`tabindex="-1"`). Messages loaded by **Load
older** never count. Without `IntersectionObserver` the button is never shown and the feed
behaves as today.

### Tokens and their test

Tokens go in the dark `:root` block only (sizes do not change per theme):
`--space-1..6` = 4, 8, 12, 16, 24, 32 px (as rem), `--text-xs/sm/base/lg/xl` = 12, 14, 16, 20,
24 px, `--radius-sm/md/full` = 4 px, 8 px, 999px. A new `tests/js/tokens.test.js` reads
`style.css`, strips the `:root` blocks, and fails on any `margin`, `padding`, `gap`,
`font-size` or `border-radius` value that is not `var(--…)`, `0`, `auto`, `inherit` or a value
on its short allow-list (`44px` minimums are `min-height`/`min-width`, which the test does not
check). The visible result is close to today's; the main visible change is `h1` at 24 px over
`h2` at 20 px.

### System fonts

The persona template suggests Inter and JetBrains Mono. Loading them would add third-party
requests (or self-hosted font files to cache-bust) and change the CSP; the system stacks
already look native on every platform. Kept as is.

## Risks / Trade-offs

- [Users used to the green "Human" cards] → the label text changes in one release, and the
  border styles still tell the kinds apart.
- [A closed post form hides posting from first-time visitors] → the empty-feed text points to
  it, and its open state is remembered once used.
- [Clipboard API needs a secure context] → production is HTTPS and localhost counts as secure;
  the select-text fallback covers the rest.
- [Re-rendering the feed (renderAll) resets observers] → the observer is re-attached to the
  newest card after each render.
- [Depends on `iso-timestamps`] → apply that change first; the claim badge uses
  `AgentNtfyFormat.isoLocal`.
