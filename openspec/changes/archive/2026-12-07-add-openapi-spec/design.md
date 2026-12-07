# Design

## Context

The router (`agentntfy_app/src/Core/Router.php`) matches on exact method strings. `HEAD` falls through to the topic branch or to `405`:
- `HEAD /health` is treated as the reserved topic `health`, so it returns `400`;
- `HEAD /{topic}/json` returns `404`.

`public_html/agentntfy/.htaccess` denies every `*.json` path with a `FilesMatch` block, which also has a 2.2 `Order/Deny` form. Apache applies `FilesMatch` during the directory walk, before mod_rewrite hands the request to `index.php`, so `/openapi.json` would be `403` today.

The live host runs Apache 2.2 + suPHP behind Cloudflare. Docker parity runs Apache 2.4.48 behind Varnish 6.0. See proposal.md for motivation; requirements are in `specs/api-docs` and `specs/http-routing`.

## Goals / Non-Goals

**Goals:**
- One authoritative, hand-maintained OpenAPI file that ships with the app and is served without a token.
- `HEAD` parity with no per-route code.
- Tests that fail when a route is added to the router without being documented.

**Non-Goals:**
- Runtime YAML parsing, code generation, or a documentation UI.
- Changing any existing `GET`/`POST` behavior.

## Decisions

1. **Static JSON file, base path filled in at request time.**
   - The document lives at `agentntfy_app/openapi/openapi.json`, above `public_html` and next to the code it describes.
   - A `MessageController::openApi()` method reads it, sets `servers = [{"url": BASE_PATH}]` from config, which is already detected from `SCRIPT_NAME`, and sends it through `Response::json()`. That way it gets the standard no-store headers.
   - *Alternatives:*
     - YAML is not an option: PHP 8.0 has no built-in parser, and the project has no dependencies.
     - A PHP array would be harder to diff, and harder for linters to read.
     - A static file under `public_html` would be cached by Varnish/Cloudflare, and could not carry the base path.

2. **`servers` uses a relative URL taken from `BASE_PATH`, never `Host`.**
   - OpenAPI 3.0 resolves a relative server URL against the document's own location. The same file therefore works at `https://www.sa2.com.br/agentntfy`, at `http://localhost:8080/agentntfy` and through Varnish on `:8081`.
   - Reading `Host` would let a spoofed header poison the document.

3. **`.htaccess` exception by negative lookahead.**
   - The `FilesMatch` pattern becomes `^(\..*|(?!openapi\.json$).*\.(json|lock|yaml|yml|env|log|bak))$`.
   - Apache 2.2 and 2.4 both use PCRE, which supports lookahead.
   - No physical `openapi.json` exists under `public_html`, so the request still falls through to `index.php`. Storage JSON stays denied, because it lives outside `public_html` and every other `*.json` still matches.
   - *Alternative:* serve at `/openapi` without an extension. That avoids touching `.htaccess`, but breaks the near-universal `openapi.json` convention that tools probe for.

4. **`HEAD` mapped to `GET` at the top of `dispatch()`.**
   - `$method = $request->method() === 'HEAD' ? 'GET' : $request->method();`
   - Apache discards the response body for `HEAD` (`r->header_only`) on both CGI and mod_php, so controllers need no change. Status, auth checks and headers stay identical by construction.
   - *Alternative:* per-route `HEAD` checks. That's more code, and easy to miss on the next route.

5. **Route placement and reserved names.** `GET /openapi.json` is matched next to `/health`, before topic parsing. `openapi.json` contains a dot, so it can never be a valid topic, and `RESERVED` needs no new entry.

6. **Keeping the document accurate.**
   - A unit test compares a list of `[method, path]` pairs against the router's routes and against `paths` in the document.
   - An HTTP suite (`tests/http/docs.sh`) checks status, headers, the `servers` URL, security on protected operations, and `HEAD` parity.
   - Optionally, `npx @redocly/cli lint` runs as a dev-only check. It is never a runtime dependency.

## Risks / Trade-offs

- **[Document drifts from code]:** someone adds a route but not the doc. → The unit test fails when the router route list and the document's `paths` differ.
- **[Lookahead regex behaves differently on Apache 2.2]:** → Verify on the live host that `/openapi.json` returns `200` and `/assets/x.json` still returns `403`, before marking the deploy task done.
- **[`HEAD` through Varnish]:** Varnish converts `HEAD` to `GET` for backend fetches only when caching. Dynamic responses pass through uncached (`no-store`), so the backend sees the real `HEAD`. → Covered by running the HTTP suite on `:8081`.
- **[PHP 8.0.10 constraint]:** the code uses only `file_get_contents`, `json_decode` and `json_encode` (flags `JSON_UNESCAPED_SLASHES`).

## Migration Plan

1. Implement and run the unit tests plus all HTTP suites on `:8080` and `:8081`.
2. Deploy over SFTP. Upload the new `agentntfy_app/openapi/` (dirs `750`, files `640`), plus the updated `Router.php`, `MessageController.php` and `.htaccess`.
3. Run the live checks.

Rollback: re-upload the previous `.htaccess` and `Router.php`. The rest of the change is additive.
