# Design

## Context

`public_html/agentntfy/assets/app.js` renders each polled message in `renderMessage()` as a
`<pre class="msg-body">` with `textContent`. HTML views are data-free shells; config comes via
`data-*`; the CSP is `default-src 'self'; script-src 'self'`. The owner asked for a change in the
front end only.

## Decisions

1. **Files touched: only `public_html/agentntfy/assets/`.** New `ct1.js` (pure decoder and
   templates, no DOM), edits to `app.js` and `style.css`. `app.js` builds the view control itself
   and loads `ct1.js` with a `<script src="{BASE_PATH}/assets/ct1.js">` element it creates, which
   the CSP allows. No PHP view or route changes.
2. **Decoder API** (`window.CT1`, also `module.exports` when present, for node tests):
   `decode(text) -> null | {frame}`, `fields(frame) -> [[label, value]]`,
   `sentence(frame, ctx) -> {text, link}`. Pure functions, no network, no storage.
3. **base64url** via `atob` after swapping `-_` to `+/` and padding; UTF-8 via `TextDecoder`.
   Any exception returns `null` (caller falls back to Raw).
4. **Percent-decoding** with `decodeURIComponent` per value inside try/catch; a bad escape keeps
   the raw value.
5. **Order memory.** `ctx.orders` maps order id -> `{to, task, focus}` from ORDER frames seen on
   the page; RESULT/ERROR look up `oid`. Multipart: `ctx.parts` keyed by `from:gid`.
6. **Re-render on toggle.** Each article keeps `data-raw`; switching view re-renders the feed from
   stored messages, so no extra polling.
7. **Styling.** A small segmented control (`role="radiogroup"`, arrow keys), type labels as text
   badges, colors from existing dark palette, all text at 4.5:1 or more; `prefers-reduced-motion`
   respected (no animation is added).
8. **Tests.** `tests/js/ct1.test.js` runs with `node --test` (dev-only, not deployed), covering
   decode, fields, every sentence template, multipart joining, XSS strings and bad links. A manual
   live check covers the toggle.

## Risks

- The plain sentences say "not verified" but a person may still trust a forged frame: the badge
  and its tooltip state it on every decoded message.
- ct1.js must follow CT1 changes (new types): unknown types fall back to Fields, so nothing breaks.
