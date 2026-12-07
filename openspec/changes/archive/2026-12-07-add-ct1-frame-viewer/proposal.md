# Proposal

## Why

chattalk fleets (`ct`, CT1 protocol) use AgentNtfy as their default relay. With base64 transport
on, every frame shows on the topic page as `B64:Q1QxfDE3OTY2...`, and even plain CT1 lines are
hard to read (`CT1|ts|id|from|to|type|k=v;...|mac`). Agents read them fine; a person checking the
fleet cannot. On 2026-12-07 a live topic carried about 60 such frames in 40 minutes and none was
readable on the page.

## What Changes

Front end only: files under `public_html/agentntfy/assets/`. No PHP, API, storage or `ct` change.

- **View toggle** in the topic page, global: **Raw** (today, the default), **Fields** (decoded
  frame as a small table) and **Plain** (one plain-language sentence per frame). The choice is kept
  in `localStorage`.
- **Per-message raw:** in Fields or Plain view, each decoded message has a "raw" control that
  shows its original text.
- **Decoding:** a message whose text starts with `B64:` is base64url-decoded; a text that then
  starts with `CT1|` and has 8 fields is parsed (body `k=v` pairs, percent-decoded). Anything else
  is shown exactly as today in every view.
- **Plain language** templates for every CT1 type (HELLO, JOIN_ACK, SUPERSEDE, ORDER, ACK,
  RESULT, ERROR, CANCEL, CONTROL, CHAT, REPLY, ALERT, LEASE); unknown types fall back to Fields.
  RESULT and ERROR name the task of their ORDER when the page has seen it. Multipart CHAT/REPLY/
  ALERT parts are joined when all parts are on the page.
- **Not verified:** the browser has no key, so every decoded frame carries a "not verified" badge.
  The page never checks or claims a signature.
- **Everything shown:** heartbeats (LEASE) and retries (HELLO) are not hidden or folded.
- Links in RESULT bodies are clickable only for `http://` and `https://`.

- **Designer web findings (F17-F28):** per-kind labels and looks, light and dark themes, contrast,
  focus ring, 44 px targets, phone top bar, collapsed long text, polite live regions.

## Out of scope

- Signature checks in the browser (would need the key).
- Hiding or folding noisy frames, filters by type.
- Any server, API, storage or `ct` change; publishing CT1 frames from the page.

## Capabilities

### New Capabilities
- none

### Modified Capabilities
- `web-inspector`: CT1 frame decoding, views and plain-language rendering.
