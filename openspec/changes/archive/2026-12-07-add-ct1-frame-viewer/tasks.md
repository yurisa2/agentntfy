# Tasks

## 1. Decoder

- [x] 1.1 Add `public_html/agentntfy/assets/ct1.js` with `decode`, `fields`, `sentence` (base64url,
  CT1 split, body parse, percent-decode, templates for all 13 types, unknown fallback, order and
  multipart context). No DOM.
- [x] 1.2 Add `tests/js/ct1.test.js` (`node --test`): base64 frame, plain CT1 frame, plain human
  text, broken base64, bad `%` escape, each type's sentence, RESULT naming its ORDER, multipart
  join, `<img onerror>` text, `javascript:` link refused.

## 2. Page

- [x] 2.1 `public_html/agentntfy/assets/app.js`: load `ct1.js`, build the Raw/Fields/Plain control
  (default Raw, stored in `localStorage`), render decoded messages, per-message "raw" control,
  "not verified" badge, safe links; re-render on toggle. Raw view must match today's output.
- [x] 2.2 `public_html/agentntfy/assets/style.css`: control, type badges, fields table, focus ring,
  contrast at 4.5:1, phone width 390 px.

## 3. Designer web findings (F17-F28)

- [x] 3.1 `style.css`: colour variables with dark and `prefers-color-scheme: light` palettes; text 4.5:1,
  borders and rings 3:1 (F23, F25, F26); primary button #fff on #0369a1 (F17); `:focus-visible` ring
  (F24); 44 px minimum targets (F27); top bar wraps at 390 px (F18); quiet meta and collapsed long
  text (F21, F22).
- [x] 3.2 `app.js`: kind label and look per message, no "(no title)" (F19); "Show all" control
  (F22); polite live regions for the status badge and new messages, none for the first load (F28).
  The status badge `aria-live` attribute is set by script because the view files are out of scope.
- [x] 3.3 Contrast check by script over both palettes (node test in `tests/js/`).

## 4. Verify

- [x] 4.1 Run existing `tests/http/all.sh` in Docker to show nothing else changed, and the node tests (`node --test tests/js/*.test.js`; Node 22 needs the glob).
- [x] 4.2 Check on a seeded topic served locally (no live host): post a plain line, a CT1 line and a `B64:`
  line; check all three views at 390 px and desktop; check keyboard use.
