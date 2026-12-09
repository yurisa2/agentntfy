# Tasks

Apply after `iso-timestamps` (the claim badge uses its formatter).

## 1. Design tokens and type scale

- [x] 1.1 `public_html/agentntfy/assets/style.css`: add spacing, type and radius tokens to the dark `:root` block and replace every margin, padding, gap, font-size and border-radius value with them; `h1` 24 px, `h2` 20 px. New `tests/js/tokens.test.js` (design: tokens and their test) fails on a raw value outside `:root` and passes on the new stylesheet. Browser check: dashboard and topic page look as before apart from the heading sizes, in both themes and at 390 px.

## 2. Messages

- [x] 2.1 `app.js` + `style.css`: kind `human` → `text` (label **Text**, class `kind-text`, neutral background; Reply and Signed frame unchanged); live announcements say "New text message". `tests/http/ui.sh`: `app.js` no longer contains `'Human'`; contrast test still passes.
- [x] 2.2 `app.js` + `style.css`: header line = kind label, title, `from <sender>` (muted); meta line keeps priority, time, id; sender badge removed from the badge row. Claim badge text `claimed by <agent> until <isoLocal>` / `claim expired: <agent>`; no `title` on it. Browser check with sender `<b>x</b>`: shown as text.
- [x] 2.3 `app.js` + `style.css`: `data` badge becomes a `<details>`/`<summary>` **data** disclosure with `JSON.stringify(data, null, 2)` in a `<pre>` via `textContent`; the per-message "not verified" badge keeps its text but loses its `title`; a visible line above the feed in Fields and Plain views explains it. `tests/http/ui.sh`: `app.js` sets no `.title =` on badges.

## 3. Topic page layout

- [x] 3.1 `agentntfy_app/src/Views/topic.php` + `app.js` + `style.css`: post form inside a `<details id="compose">` **Post a message** (closed by default, open state in `localStorage` `agentntfy_compose_open`); the publish logic is unchanged. `tests/http/ui.sh`: topic page has the `compose` disclosure before `messages-feed`. Browser check at 390 × 844 in a fresh browser: the first message card starts within the first screen; opening the form, posting and reloading keep it open.
- [x] 3.2 Empty state: `app.js` shows "No messages yet. Publish with the curl snippets above, or open Post a message." when the first page is empty and removes it on the first message. Browser check on an empty topic, then post one message.

## 4. Top bar

- [x] 4.1 `agentntfy_app/src/Views/layout.php` + `app.js` + `style.css`: token control states (**No token** + **Set token**; **Token set** + **Change** + **Clear**; input form only while entering; Enter saves; Escape cancels); `handleUnauthorized` opens and focuses the input; **Clear** removes the token and refreshes. `tests/http/ui.sh`: layout has the state element and buttons and still no inline script. Browser checks: dashboard set → list shown, Clear → list hidden; wrong token on a topic → input opens focused; 390 px: everything in view, no sideways scroll.
- [x] 4.2 `app.js` + `style.css` + `tests/js/contrast.test.js`: `setStatus(state, text)` with `data-state` idle/live/offline/error, shape markers and new `--ok-*`/`--bad-*` tokens in both themes, added to the contrast test. Browser check: stop the Docker app container briefly → Offline shown and announced; start it → Live.

## 5. Snippets and new-message button

- [x] 5.1 `topic.php` + `app.js` + `style.css`: snippets split into four `<pre>` groups with **Copy** buttons (`navigator.clipboard.writeText`, select-text fallback, polite "Copied"); summary shows its marker (no `display:flex`). `tests/http/ui.sh`: four copy buttons with `data-copy-target`; the snippet text still carries the escaped `$fullBase`. Browser check: copy the publish group and compare with the expected text.
- [x] 5.2 `app.js` + `style.css`: **N new messages** button driven by an `IntersectionObserver` on the newest card, both orders; Load older never counts; activating scrolls to and focuses the newest card; hidden once the newest end is in view. Browser check: scroll away, publish two messages with curl, button reads **2 new messages**, activating focuses the newest; same in newest-first order.

## 6. Verification

- [x] 6.1 Full suite per `AGENTS.md` (PHP lint, unit, `node --test tests/js/*.test.js`, `tests/http/all.sh` on 8080 and 8081, `tests/http/docker-modes.sh`, `openspec validate --all --strict`). Keyboard-only pass over the dashboard and a topic page (every control reachable, focus ring visible, no trap), both themes, 390 px and desktop; delete the test topics afterwards.

## Workflow follow-up

- Archive with `openspec archive refine-inspector-design --yes`, commit, then push (which deploys) only when the owner asks.
