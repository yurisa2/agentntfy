# Tasks

## 1. Decoder

- [ ] 1.1 Add `public_html/agentntfy/assets/ct1.js` with `decode`, `fields`, `sentence` (base64url,
  CT1 split, body parse, percent-decode, templates for all 13 types, unknown fallback, order and
  multipart context). No DOM.
- [ ] 1.2 Add `tests/js/ct1.test.js` (`node --test`): base64 frame, plain CT1 frame, plain human
  text, broken base64, bad `%` escape, each type's sentence, RESULT naming its ORDER, multipart
  join, `<img onerror>` text, `javascript:` link refused.

## 2. Page

- [ ] 2.1 `public_html/agentntfy/assets/app.js`: load `ct1.js`, build the Raw/Fields/Plain control
  (default Raw, stored in `localStorage`), render decoded messages, per-message "raw" control,
  "not verified" badge, safe links; re-render on toggle. Raw view must match today's output.
- [ ] 2.2 `public_html/agentntfy/assets/style.css`: control, type badges, fields table, focus ring,
  contrast at 4.5:1, phone width 390 px.

## 3. Verify

- [ ] 3.1 Run existing `tests/http/all.sh` in Docker to show nothing else changed, and the node tests.
- [ ] 3.2 Live check on the host with a throwaway topic: post a plain line, a CT1 line and a `B64:`
  line; check all three views at 390 px and desktop; check keyboard use.
