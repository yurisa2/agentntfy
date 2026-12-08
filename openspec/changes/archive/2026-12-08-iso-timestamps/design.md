# Design

## Context

`app.js` formats three times with `new Date(t * 1000).toLocaleString()`. `app.js` is one IIFE
that touches the DOM as it loads, so Node tests cannot load it; `ct1.js` already shows the
pattern for testable browser code (a plain script that sets a global and, under Node, sets
`module.exports`). The CSP allows scripts from the page's own origin only, and assets must be
linked with `$asset()` so their URLs carry `?v=<mtime>` past Cloudflare's one-day cache.

## Goals / Non-Goals

**Goals:** one exact, locale-free time format in the UI; testable formatting; no API change.

**Non-Goals:** ISO fields in the API, relative times, a time zone picker.

## Decisions

### Local time with offset, UTC in `datetime`

The owner chose the viewer's local clock over UTC: people read the feed against their own day.
The offset makes every value exact. The UTC value in `datetime` gives copy/paste and assistive
tools a zone-free form and matches the server's logs (`gmdate('Y-m-d\TH:i:s\Z')`).

Alternative: UTC everywhere. Identical for every viewer, but every reader converts in their head.

### Offset per instant, built by hand

`format.js` computes the text from `Date` getters (`getFullYear()` … `getSeconds()`) and
`-getTimezoneOffset()` of that same `Date`, so a winter message keeps its winter offset.
It pads fields itself and uses no `Intl` or locale call, so the output is the same in every
browser language. Seconds are kept; milliseconds are dropped (stored times are whole seconds).

API (also exported under Node):

```js
AgentNtfyFormat.isoLocal(unixSeconds, offsetMinutes?)  // "2026-12-08T11:58:03-03:00", "" for 0/missing
AgentNtfyFormat.isoUtc(unixSeconds)                    // "2026-12-08T14:58:03Z", "" for 0/missing
AgentNtfyFormat.timeEl(document, unixSeconds)          // <time datetime=UTC>local</time>, text via textContent
```

`offsetMinutes` is for tests only: it lets Node check `-03:00`, `+05:30`, `+00:00` and
`-09:30` whatever zone the test machine is in.

### A separate script, loaded before `app.js`

`layout.php` gets `<script src="<?= $e($asset('format.js')) ?>" defer></script>` before the
`app.js` tag; deferred scripts run in document order, so `window.AgentNtfyFormat` exists when
`app.js` runs. Alternative: inline the functions in `app.js` and copy them into the test. That
duplicates code and lets the two drift.

## Risks / Trade-offs

- [A stale cached page loads the new `app.js` without `format.js`] → both URLs are versioned
  and the HTML is `no-store`, so a page and its scripts always come from the same deploy.
  `app.js` still falls back to an empty string if `AgentNtfyFormat` is missing, rather than
  throwing.
- [Viewers in different zones see different text for one message] → intended; the offset
  shows it, and `datetime` holds the shared UTC instant.
