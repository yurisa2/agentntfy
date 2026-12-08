# Proposal

## Why

A topic keeps up to 500 messages (and a multi-topic poll merges up to 10 topics), but a poll can
only return everything, or the newest `limit=N` with no way to reach the messages it cut off.
Agents that keep their context small lose older messages, and the topic page loads and draws the
whole backlog at once, oldest first, which is slow on busy topics and puts the newest messages at
the bottom.

## What Changes

- **Sorting in polls:** `GET /{topic}/json` and `/raw` (single and multi-topic) accept
  `order=asc|desc`. `asc` (oldest first) stays the default; `desc` returns the same messages
  newest first.
- **Cursor paging in polls:** a new `before=<message id>` returns only messages older than that
  message. When `limit` cut older matching messages off, the response carries
  `X-Next-Before: <id>`, the id to pass as `before` for the next older page. Pages are anchored
  to message ids, so new messages arriving between requests never shift or repeat a page.
  Forward paging keeps using the existing `since=<id>`.
- `before`, `order` and the next-page header compose with `since`, `limit` and every filter;
  invalid values return `400 invalid_parameter`. Polls without the new parameters behave exactly
  as today.
- **Topic page:** loads the newest 50 messages instead of the whole backlog, offers a
  **Load older** button that fetches the previous page through `before`, and a
  **Newest first / Oldest first** toggle (remembered in the browser, default oldest first).
  Live polling for new messages is unchanged.
- **Dashboard topic list** (admin): sortable by last update or name, ascending or descending
  (remembered in the browser), and shown 25 at a time with a **Show more** button.
- OpenAPI document, `/llms.txt` and README describe the new parameters and header.

Out of scope:
- Page numbers, offsets or total counts (cursor only).
- Server-side paging or sorting of `GET /api/topics` (the list is at most `MAX_TOPICS` long and
  is sorted and paged in the browser).
- Sorting by fields other than time (priority, sender, title).
- Forward paging with a "first N after the cursor" window: `limit` keeps meaning the newest N.
- Any change to retention, eviction or storage format.

## Capabilities

### New Capabilities
- none

### Modified Capabilities
- `messaging-api`: poll ordering (`order`), the `before` cursor and the `X-Next-Before` page
  header; the NDJSON/raw "oldest first" wording becomes "oldest first by default".
- `web-inspector`: the live feed loads a page and can load older pages; newest/oldest toggle;
  the dashboard topic list gains sorting and paging.
- `api-docs`: the OpenAPI document and `/llms.txt` cover the new parameters and header.

## Impact

- `agentntfy_app/src/Controllers/MessageController.php` (parse and validate `order`, `before`;
  send `X-Next-Before`).
- `agentntfy_app/src/Repositories/JsonTopicRepository.php` and `TopicRepositoryInterface.php`
  (window by `before`, report whether `limit` truncated).
- `public_html/agentntfy/assets/app.js`, `style.css`, `agentntfy_app/src/Views/topic.php`,
  `dashboard.php` (controls).
- `agentntfy_app/openapi/openapi.json`, `agentntfy_app/src/Views/llms.txt.php`, `README.md`.
- Tests: `tests/unit` (repository and HTTP dispatch), `tests/http` (poll and UI suites),
  `tests/js` if the sorting helpers are split out.
- No new dependencies, configuration or storage changes. Existing clients see no difference.
