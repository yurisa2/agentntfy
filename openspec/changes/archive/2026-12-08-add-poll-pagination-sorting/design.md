# Design

## Context

- `JsonTopicRepository::getMessagesForTopics($topics, $since, $filters, $limit)` builds one list in
  chronological order (one topic: storage order; several: merged by time, topic index, storage
  position), then applies `since` (id, timestamp or duration), the filters, `since=latest` and
  `limit` (keep the newest N). About 45 call sites in code and tests use it or `getMessages()`.
- `MessageController::poll()` validates `limit` and calls the repository; `pollJson` and
  `pollRaw` format the list. Headers sent with `header()` are invisible to the CLI unit-test
  runner, so header behaviour is tested over HTTP (`tests/http`).
- Retention is at most `MAX_MESSAGES_PER_TOPIC` (500) per topic, and a poll covers at most 10
  topics, so a whole window fits in memory; the topic list is at most `MAX_TOPICS` (100).
- The topic page (`assets/app.js`) keeps `messages` in first-seen (chronological) order, polls
  `since=<last id>` every 3 s and redraws the whole feed with `renderAll()`. CT1 context
  (an ORDER named by its RESULT) is built by walking `messages` in order.

## Goals / Non-Goals

**Goals:**
- Older pages reachable from any `limit`ed poll with one header, stable while messages arrive.
- One code path for sorting and paging, shared by single and multi-topic polls, JSON and raw.
- Existing polls byte-for-byte unchanged when the new parameters are absent.

**Non-Goals:**
- A "first N after the cursor" forward window, total counts, or random access to pages.
- Server-side sorting or paging of `GET /api/topics`.

## Decisions

### Paging walks backward only, anchored to message ids
`limit` already means "the newest N"; changing it to "the first N after `since`" would break
existing agents (`since=10m&limit=5` reads as "the last five"). So pages are newest-first windows:
the first page is a plain `limit=N` poll, and each `X-Next-Before` points one page further back.
Forward catch-up stays `since=<id>` (unlimited, at most 500 per topic).
*Alternatives:* `after=<id>` as a forward cursor (same as `since=<id>`, two names for one thing);
page numbers/offsets (pages shift as messages are published or evicted: rejected by the user).

### Cursor positions are found in the full merged list
Both `since=<id>` and `before=<id>` are located in the full retained, merged list before anything
is cut, then the window is the messages strictly between them. Locating `since` after cutting at
`before` would hit the "unknown id returns everything" fallback (for example
`since=m5&before=m3` would return `m1, m2`). `since` timestamps and durations then filter by time
inside that window, then filters, then `since=latest`, then `limit`, then `order`.

### `X-Next-Before` = the oldest message returned, only when `limit` truncated
The repository reports whether `limit` dropped older matching messages; only then does the
controller send the header, set to the oldest message in the page (the last line with
`order=desc`, the first with `asc`). A client loops until the header is gone. With
`since=latest` no header is sent (it is not a `limit` cut).
*Alternative:* RFC 8288 `Link: <url>; rel="next"`. Rejected: agents would have to parse a URL out
of a header, and the URL would have to repeat every filter; one id is easier with `curl -D -`.

### Unknown `before` id returns an empty page; malformed returns 400
An id that is no longer retained was evicted, and eviction removes the oldest messages, so there
is nothing older to return. Returning everything (as `since` does) would make a paging client loop
forever. A value that cannot be an id (`^[A-Za-z0-9_-]{1,64}$` fails) is a client bug: `400`.

### New repository method; the old one delegates
Add `getMessagePage(array $topics, string $since, array $filters, ?int $limit, ?string $before,
bool $newestFirst): array` returning `['messages' => [...], 'next_before' => ?string]` to the
interface and the JSON repository. `getMessagesForTopics()` calls it with `before = null`,
oldest first and returns only `messages`, so the 45 existing callers and tests keep working.
`order` and `before` are validated in `MessageController::poll()` next to `limit`.

### Topic page: chronological store, ordered render
`messages` stays chronological. **Load older** fetches `limit=50&before=<cursor>`, drops ids
already shown, puts the page in front of `messages`, rebuilds `indexById`, and redraws.
`renderAll()` walks `messages` forward for CT1 context but appends articles in reverse when
**Newest first** is on; the **Load older** button is placed at the oldest end of the feed. The
first fetch (and every poll while the topic is still empty) is `limit=50`, which also sets the
cursor from `X-Next-Before`; after that, polls stay `since=<newest id>`. The toggle reuses the
existing segmented control pattern (`role="radiogroup"`, arrow keys) and its own `localStorage`
key; the focus stays on **Load older** after it loads, and the existing polite live region says
"Loaded N older messages".

### Dashboard: sort and page in the browser
The full list from `GET /api/topics` (at most 100) is sorted in the browser by `updated_at` or
name and drawn 25 at a time; **Show more** raises the count by 25. The sort choice is a labelled
`<select>` saved in `localStorage`. Names keep going through `textContent`.

## Risks / Trade-offs

- [A sequence update moves a message to the newest end, so an older page fetched later no longer
  contains it] → It shows at the newest end, where live polling already delivers it; documented
  next to the existing `since=<id>` note.
- [A paging client that waits long enough sees its `before` id evicted and gets an empty page]
  → Correct: nothing older is retained. Documented.
- [Redrawing the whole feed after each older page costs time on 5000-message multi-topic views]
  → The page only ever polls one topic, at most 500 messages; acceptable.
- [Clients that cached the old "everything at once" topic page] → Assets are versioned with
  `?v=<mtime>`, so the new `app.js` arrives on the next page load.

## Migration Plan

No data or config migration. Deploy `agentntfy_app/` and `public_html/` files as usual; rollback
is re-uploading the previous files. Old agents keep working because every new parameter is
optional and the default output is unchanged.
