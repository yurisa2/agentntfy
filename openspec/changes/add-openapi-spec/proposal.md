# Proposal

## Why

Agents and the people who wire them up still learn the AgentNtfy API from the README table or by trial and error. A coordination agent hit `401` on its first publish and read and had no machine-readable description of which header carries the token. There is no OpenAPI document that tools, code generators or an agent could fetch. A review also found that `HEAD` requests fail: `HEAD /agentntfy/health` returns `400` and `HEAD /agentntfy/{topic}/json` returns `404`. That breaks uptime monitors and `curl -I` checks that expect `HEAD` to mirror `GET`.

## What Changes

- Add a hand-written **OpenAPI 3.0.3** document that describes every route the MVP serves:
  - publish (`POST`/`PUT /{topic}`, `POST /`);
  - poll (`GET /{topic}/json`, `GET /{topic}/raw`);
  - `DELETE /{topic}`, `GET /api/topics`, `GET /health`.

  For each route it covers the headers and query aliases, the `bearerAuth` and `X-Api-Key` security schemes, the response shapes and every error code.
- Serve the document from the app at `GET /agentntfy/openapi.json`. It needs no token, sends the usual cache-bypass headers, and declares its `servers` URL from the detected base path, so it is correct under any mount point.
- Answer `HEAD` on every `GET` route with the same status and headers as `GET` and no body. This includes the authenticated poll routes, which still return `401` without a token.
- Document the OpenAPI URL in the README and in the topic page's "Agent curl snippets".

Example agent workflow:

```bash
NTFY_URL="https://www.sa2.com.br/agentntfy"
curl -s "$NTFY_URL/openapi.json" | jq '.paths | keys'
curl -s -H "Authorization: Bearer $NTFY_TOKEN" -d "build green" "$NTFY_URL/ci-status"
curl -sI -H "Authorization: Bearer $NTFY_TOKEN" "$NTFY_URL/ci-status/json?poll=1"
```

**In scope:** a static OpenAPI document, the route that serves it, `HEAD` parity, and tests that keep the document in step with the router.

**Deferred:**
- a Swagger UI or Redoc page;
- generating the document from code;
- describing ntfy.sh features AgentNtfy does not implement (streaming, attachments, actions, `?auth=`).

## Capabilities

### New Capabilities
- `api-docs`: the machine-readable OpenAPI description of the HTTP API. It covers how the document is served, what it must describe, and how it stays accurate.

### Modified Capabilities
- `http-routing`: adds a requirement that every `GET` route also answers `HEAD`. The capability is introduced by the in-flight `mvp-agent-ntfy-php` change, which must be archived first.

## Impact

- **Code:**
  - `agentntfy_app/src/Core/Router.php`: the `openapi.json` route and `HEAD`→`GET` mapping.
  - New `agentntfy_app/openapi/openapi.json`, plus a small controller method that serves it with the base path filled in.
- **Apache:** `public_html/agentntfy/.htaccess` must stop denying `openapi.json`. Its `FilesMatch` rule blocks every `*.json` before rewriting happens. The exception must parse on both Apache 2.2 and 2.4.
- **Tests:**
  - a unit test that every router route appears in the document;
  - HTTP checks for `/openapi.json` (no token, JSON, no-store, correct `servers` URL);
  - `HEAD` parity checks.
- **Docs:** README API section.
- **Compatibility:** additive only. No existing response changes, except that `HEAD` requests now succeed instead of returning `400`/`404`/`405`.
