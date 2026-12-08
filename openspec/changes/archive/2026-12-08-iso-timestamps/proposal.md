# Proposal

## Why

The web UI shows times with the browser's locale format, for example `12/8/2026, 2:58:03 PM`.
That is ambiguous (8 December or 12 August?), uses a 12-hour clock, shows no time zone and
changes from one viewer to the next. People comparing a message in the feed with a log line,
a CI run or an agent's own output need one exact, sortable format.

## What Changes

- Every time the web UI shows (the message meta line, the dashboard's last-update time and the
  claim expiry) is written in ISO 8601 with the viewer's UTC offset:
  `2026-12-08T11:58:03-03:00`. It is the viewer's own clock, with no ambiguity and no locale.
- Each shown time is a `<time>` element whose `datetime` attribute holds the same instant in
  UTC (`2026-12-08T14:58:03Z`), so tools and screen readers get a machine-readable value.
- The formatting lives in a small new script, `assets/format.js`, that the page loads before
  `app.js`, and that Node tests can load too. `app.js` stops using `toLocaleString`.

Out of scope:
- The JSON API. `time`, `updated_at`, `claim_expires_at`, `last_seen` and `created_at` stay Unix
  seconds: ntfy clients rely on `time` being an integer, and no ISO fields are added.
- Relative times ("2 minutes ago") and a time zone picker.
- Times inside decoded CT1 frames (the Fields and Plain views show frame values as sent).

## Capabilities

### New Capabilities
- none

### Modified Capabilities
- `web-inspector`: times are shown in ISO 8601 local time with offset, inside `<time>` elements
  carrying UTC; the "local time zone" sentence of the live feed requirement moves into that
  new requirement.

## Impact

- New `public_html/agentntfy/assets/format.js`; `agentntfy_app/src/Views/layout.php` links it
  with `$asset('format.js')` before `app.js`.
- `public_html/agentntfy/assets/app.js`: the three `toLocaleString()` calls.
- Tests: new `tests/js/format.test.js`; `tests/http/ui.sh` checks the versioned script link and
  that `app.js` has no `toLocale` calls.
- No API, configuration or storage changes.
