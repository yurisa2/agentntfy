# Tasks

## 1. Poll ordering and paging (API)

- [x] 1.1 `agentntfy_app/src/Repositories/TopicRepositoryInterface.php` and `JsonTopicRepository.php`: add `getMessagePage($topics, $since, $filters, $limit, $before, $newestFirst)` returning `['messages', 'next_before']`, locating `since` and `before` ids in the full merged list (design: cursor positions), then time `since`, filters, `latest`, `limit` (record truncation), order; `getMessagesForTopics()` delegates. New `tests/unit/PollPagingTest.php`: `before` alone, `since`+`before` both ways round, evicted `before` = empty, desc = reversed asc (single and multi-topic), `next_before` only when `limit` truncated, walking pages `[m4,m5]`→`[m2,m3]`→`[m1]`, a publish between pages changes nothing, filters + desc + limit (`m4, m3`, next `m3`). Existing unit tests still pass.
- [x] 1.2 `agentntfy_app/src/Controllers/MessageController.php`: validate `order` (`asc`/`desc`) and `before` (`^[A-Za-z0-9_-]{1,64}$`) next to `limit` (`400 invalid_parameter`), call `getMessagePage()`, send `X-Next-Before` when set, for `/json` and `/raw`. Extend `tests/unit/PollPagingTest.php` via `dispatch_request` (bodies and 400s for `order=newest`, `before=a%20b`, raw `order=desc` body `"two\none\n"`). Extend `tests/http/poll.sh` with the header checks: present on a truncated page, absent otherwise, walking back to the start, a publish between pages, through Varnish too (`all.sh` on 8081).

## 2. API documentation

- [x] 2.1 `agentntfy_app/openapi/openapi.json`: `order` and `before` parameters and an `X-Next-Before` response header on `GET /{topic}/json` and `/raw`; descriptions of `since`/`limit` mention paging. `tests/unit/OpenApiTest.php` asserts both routes list the parameters and the header; `npx -y @redocly/cli lint agentntfy_app/openapi/openapi.json` reports no errors.
- [x] 2.2 `agentntfy_app/src/Views/llms.txt.php`: one paging example (`limit=20`, read `X-Next-Before`, repeat with `before=`). Existing llms.txt unit test checks the example and that the guide stays under 4 KB; `README.md` poll parameters list `order`, `before`, `X-Next-Before`, the evicted-cursor and sequence-update notes, and an agent paging example.

## 3. Topic page

- [x] 3.1 `public_html/agentntfy/assets/app.js` (`agentntfy_app/src/Views/topic.php` if a container is needed): first fetch `limit=50` (and while the topic is empty), read `X-Next-Before`, keep `messages` chronological; **Load older** button fetches `limit=50&before=<cursor>`, skips ids already shown, keeps focus, announces "Loaded N older messages", disappears when no header comes back. `tests/http/ui.sh` checks `app.js` requests `limit=50` and `before=` and uses no HTML sinks; check in the built-in browser on a local topic with 120 messages: 50 shown, two clicks reach 120 with no duplicates, a publish between clicks gives 101 after the first click.
- [x] 3.2 `app.js` + `public_html/agentntfy/assets/style.css`: **Newest first / Oldest first** segmented control (radiogroup, arrow keys, `localStorage`, default oldest first) that reverses the drawn order in every view while CT1 context still reads chronologically; **Load older** sits at the oldest end. Browser check: new message on top in newest-first, choice survives reload, keyboard reachable, Plain view still names the ORDER of a RESULT; light and dark themes look right.

## 4. Dashboard topic list

- [x] 4.1 `app.js`, `style.css` and `agentntfy_app/src/Views/dashboard.php`: labelled sort `<select>` (**Recently updated** default, **Least recently updated**, **Name A-Z**, **Name Z-A**, saved in `localStorage`) and 25-at-a-time paging with **Show more**, names via `textContent`. `tests/http/ui.sh` checks the dashboard markup has the labelled sort control; browser check with 60 local topics (25 → 50 → 60, button gone) and with a topic name containing markup characters shown as text, then delete the test topics.

## 5. Verification

- [x] 5.1 Full suite per `AGENTS.md`: PHP lint, unit tests, `node --test tests/js/*.test.js`, `tests/http/all.sh` on 8080 and 8081, `tests/http/docker-modes.sh`, redocly lint, `openspec validate --all --strict`; a poll without the new parameters returns the same bytes as before the change (compare a fixed topic's `/json` and `/raw` output on the old and new code).

## Workflow follow-up

- Archive with `openspec archive add-poll-pagination-sorting --yes`, commit, then deploy only when the owner asks.
