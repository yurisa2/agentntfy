# Tasks

## 1. Formatter

- [x] 1.1 New `public_html/agentntfy/assets/format.js` (same shape as `ct1.js`: `'use strict'` IIFE, sets `window.AgentNtfyFormat` and `module.exports` under Node) with `isoLocal(unixSeconds, offsetMinutes?)`, `isoUtc(unixSeconds)` and `timeEl(document, unixSeconds)` (text via `textContent`, `datetime` = UTC). No `Intl`, no `toLocale*`, no `innerHTML`. New `tests/js/format.test.js`: `1796741883` → `2026-12-08T11:58:03-03:00` at offset -180, `+05:30` at 330, `+00:00` at 0, `-09:30` at -570; a time that crosses midnight and a year boundary with the offset; `isoUtc` → `2026-12-08T14:58:03Z`; `0`, `undefined`, `null` and `NaN` → `""`; default offset equals `-new Date(ms).getTimezoneOffset()` for that instant; `timeEl` with a fake document sets `datetime` and `textContent` only.

## 2. Page wiring

- [x] 2.1 `agentntfy_app/src/Views/layout.php`: link `format.js` with `$asset('format.js')` and `defer`, before `app.js`. `tests/http/ui.sh`: the page has a versioned `assets/format.js?v=` script before `app.js`; `GET /assets/format.js` is 200 and lacks `innerHTML`.
- [x] 2.2 `public_html/agentntfy/assets/app.js`: dashboard last-update time and the message meta time become `AgentNtfyFormat.timeEl(...)` elements; the claim badge tooltip reads `Until <isoLocal>`; no `toLocale` call remains (empty text when `AgentNtfyFormat` is missing). `tests/http/ui.sh`: `app.js` lacks `toLocale` and `Intl.DateTimeFormat`. Browser check on the local stack in a non-UTC zone: feed, dashboard and claim tooltip show `YYYY-MM-DDTHH:MM:SS±HH:MM`, each `<time>` has the UTC `datetime`, light and dark themes unchanged; delete the test topic afterwards.

## 3. Verification

- [x] 3.1 Full suite per `AGENTS.md` (PHP lint, unit, `node --test tests/js/*.test.js`, `tests/http/all.sh` on 8080 and 8081, `tests/http/docker-modes.sh`, `openspec validate --all --strict`); a poll's `/json` output is byte-identical before and after the change.

## Workflow follow-up

- Archive with `openspec archive iso-timestamps --yes`, commit, then push (which deploys) only when the owner asks.
