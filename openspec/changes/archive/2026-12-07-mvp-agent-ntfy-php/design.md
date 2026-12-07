# Design

## Context

Greenfield project (see proposal.md — Why). A Gemini-generated scaffold exists and is the starting code for implementation; it already follows the layout below, and the specs are authoritative wherever it differs. The hard constraints are the shared host:

- **PHP 8.0.10 only.** No `fsync()`, `readonly`, `enum`, `array_is_list()`, `never`, intersection types, first-class callables, `Random\Randomizer`. No Composer, no framework, no database.
- **Apache + CGI/FastCGI + suPHP** strips `Authorization` unless rewritten into the environment; `getallheaders()` is not dependable, so headers come from `$_SERVER`.
- **Varnish** in front: anything without explicit no-cache headers may be cached.
- **Fixed `DOCUMENT_ROOT`** (`/home/storage/.../public_html`) on network-backed storage; the app is served from the `/agentntfy` subpath.
- **No environment variables** on the host in practice (suPHP), so configuration must also be file-based.
- **`short_open_tag=On`**, so a literal `<?xml` in a view would be parsed as PHP.

## Goals / Non-Goals

**Goals:**
- Fit the split deployment with no host-specific code paths: the same files run in Docker and on the host.
- Correctness under concurrent Apache workers without a database.
- Keep storage behind an interface so a `pdo_mysql` backend can replace JSON files later without touching controllers.
- Tests that run with only PHP 8.0 and curl/jq, in a Docker stack that matches production.

**Non-Goals:**
- Horizontal scaling across multiple web nodes sharing the same NFS directory (lock semantics across nodes are not guaranteed; the MySQL swap is the escape hatch).
- Streaming subscriptions; every read is a short poll.
- Any build step for frontend assets.

## Decisions

### 1. Split layout: private app above `public_html`, thin web entry under the subpath

```text
<home>/
├── agentntfy_app/                      # NOT web-accessible
│   ├── config/app.php                  # defaults + env + optional local.php overrides
│   ├── config/local.php                # (gitignored) host secrets: API_TOKEN etc.
│   ├── src/
│   │   ├── Core/{Request,Response,Router,Auth}.php
│   │   ├── Controllers/{MessageController,UiController}.php
│   │   ├── Models/Message.php
│   │   ├── Repositories/{TopicRepositoryInterface,JsonTopicRepository,TopicLimitException}.php
│   │   └── Views/{layout,dashboard,topic}.php
│   └── storage/{topics,locks,corrupt,logs}/
├── public_html/agentntfy/              # served at /agentntfy
│   ├── .htaccess
│   ├── index.php                       # front controller: require ../../agentntfy_app/...
│   └── assets/{app.js,style.css}
└── (repo only) docker/, docker-compose.yml, tests/
```

`index.php` resolves the app root as `dirname(__DIR__, 2) . '/agentntfy_app'`, which is correct both on the host and in Docker (`/var/www/html/agentntfy` → `/var/www/agentntfy_app`). Alternative considered: everything inside `public_html` with deny rules — rejected, because one `.htaccess` mistake would expose data.

### 2. `.htaccess`: Authorization forwarding, RewriteBase, deny rules

```apache
RewriteEngine On
RewriteBase /agentntfy/
# no 301 for /agentntfy (would break POST); let rules see the slash-less URL
DirectorySlash Off
RewriteOptions AllowNoSlash
Options -Indexes
RewriteCond %{HTTP:Authorization} ^(.*)
RewriteRule .* - [e=HTTP_AUTHORIZATION:%1]
<FilesMatch "(^\.|\.(json|lock|yaml|yml|env|log|bak)$)">
    Require all denied
</FilesMatch>
RewriteCond %{REQUEST_FILENAME} -d
# /agentntfy (AllowNoSlash passes an absolute path), then /agentntfy/
RewriteRule ^/ index.php [QSA,L]
RewriteRule ^$ index.php [QSA,L]
RewriteCond %{REQUEST_FILENAME} !-f
RewriteCond %{REQUEST_FILENAME} !-d
RewriteRule ^ index.php [QSA,L]
```

Apache's default `DirectorySlash On` answers `/agentntfy` with a `301` to `/agentntfy/`, which breaks `POST $NTFY_URL` (curl does not re-POST on redirect) and violates the routing spec. A rule in the site-root `.htaccess` cannot help, because this directory's own `RewriteEngine` replaces inherited rules. `DirectorySlash Off` + `RewriteOptions AllowNoSlash` keeps the fix inside the app's own directory (verified on Apache 2.4.48).

After the internal rewrite to `index.php`, Apache exposes the forwarded header as `REDIRECT_HTTP_AUTHORIZATION`; `Request` reads `HTTP_AUTHORIZATION` first, then that. Encoded slashes (`%2F`) are refused by Apache with `404` before PHP runs (`AllowEncodedSlashes Off`), which the routing spec allows.

### 3. Configuration: defaults → environment → `config/local.php`

`config/app.php` builds defaults (`MAX_TOPICS=100`, `MAX_MESSAGES_PER_TOPIC=500`, `MAX_BODY_BYTES=65536`, `ALLOW_ANONYMOUS=false`, `STORAGE_PATH=<app>/storage`), overlays environment variables (used by Docker), then overlays the array returned by `config/local.php` if present (used on the host, where suPHP gives no env). `BASE_PATH` is auto-detected from `dirname($_SERVER['SCRIPT_NAME'])` unless overridden. Alternative: edit `app.php` in place on the host — rejected, because a redeploy would overwrite the secret.

### 4. Request pipeline

`index.php` → remove `X-Powered-By`, point `error_log` at `storage/logs/php-error.log`, register a PSR-4 autoloader for `AgentNtfy\` → `src/`, install an exception handler that logs and returns `500 {"error":"internal_error"}` → `Router::dispatch()`.

`Router` owns route matching, topic validation (`strtolower`, `^[a-z0-9_-]{1,64}$`, reserved names) and the auth gate; controllers never see unvalidated topics. `POST /` validates the JSON `topic` with the same router method instead of duplicating the regex.

`Response` is the only place headers are emitted: every response gets the cache-bypass trio plus `nosniff`; HTML also gets `Content-Security-Policy: default-src 'self'; script-src 'self'`. JSON uses `JSON_INVALID_UTF8_SUBSTITUTE | JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE`. Error bodies are exactly `{"error":"<code>"}`.

### 5. Auth

Constant-time `hash_equals()` against `API_TOKEN`; token from `Authorization: Bearer` or `X-Api-Key`; query strings ignored. Empty token + `ALLOW_ANONYMOUS=false` → `503` before any credential check, so a misconfigured install can never be silently open. `401` adds `WWW-Authenticate: Bearer`.

### 6. Message parsing

- ID: 12 chars from `[0-9A-Za-z]` using `random_bytes()`. The scaffold's `ord % 62` has a small modulo bias; use rejection sampling (discard bytes ≥ 248) for uniform IDs.
- Priority: one function maps `1–5|min|low|default|high|max|urgent`. Source precedence: JSON field / `X-Priority` / `priority` query (explicit — invalid ⇒ `400 invalid_priority`), then `Priority` header (ignored if it contains `=` or `,` or is unknown), else `3`.
- Title: trimmed, truncated with `mb_strcut()` to 256 bytes (falls back to `substr` if mbstring is missing).
- Tags: split on `,`, trimmed, lowercased, deduplicated, empties dropped, each cut to 32 chars, max 16.
- Empty body ⇒ `400 empty_message`. Body length is enforced by `Request`: reject on declared `Content-Length > MAX_BODY_BYTES` before opening `php://input`; otherwise read at most `MAX_BODY_BYTES + 1` bytes and reject if exceeded.

### 7. JSON storage engine (`JsonTopicRepository` behind `TopicRepositoryInterface`)

File: `storage/topics/{topic}.json` = `{"topic":…, "updated_at":…, "messages":[…]}`, oldest first.

**Write path (`append`)**:
1. If the topic file does not exist, take `flock(LOCK_EX)` on `storage/locks/.create.lock` (a name no topic can have), count `topics/*.json`, and throw `TopicLimitException` (⇒ `507`) at the cap *before* creating any per-topic file. This serializes topic creation only, so the cap cannot be overshot by racing creators and rejected topics leave no lock files behind.
2. `flock(LOCK_EX)` on `storage/locks/{topic}.lock`.
3. Read + decode; on failure quarantine (below) and start empty.
4. Append, FIFO-trim to `MAX_MESSAGES_PER_TOPIC`, encode.
5. Write `topics/.{topic}.{pid}.{rand}.tmp`, `fflush()`, `fclose()`, `rename()` over the target (same directory ⇒ atomic replace). No `fsync()` (absent in 8.0.10).
6. Release locks.

**Read path (`getMessages`)**: no lock — `rename()` guarantees readers see a whole old or whole new file. If decoding fails, take the topic lock, re-read, and only quarantine if it is still corrupt (avoids quarantining a file a writer just replaced).

**Cursor/filter order**: resolve `since=<id>` against the full retained list (not found ⇒ keep all); `since=<ts>` applies when the value matches `^\d{1,11}$` (a 12-char all-digit ID can never be mistaken for a timestamp); then apply `tags`/`priority`/`title` filters; then `since=latest` takes the last remaining item.

**Discovery**: `listTopics()` = `glob(topics/*.json)` + `filemtime()`, sorted descending, returned as `{topic, updated_at}`. Temp files start with `.` so `*.json` never matches them. No `topics_index.json`.

**Delete**: under the topic lock, unlink the JSON file. Lock files are **not** deleted: unlinking a lock file while another process waits on it lets a third process lock a fresh inode, so two writers would hold "the" lock at once.

**Quarantine**: `rename()` to `storage/corrupt/{topic}.{time}.{rand}.json`, `error_log()` the event.

Alternative considered: SQLite — rejected (host ships 3.7.2; SQLite locking over NFS is unsafe). A global index file — rejected (every publish would contend on one lock). The interface keeps `PdoMysqlTopicRepository` possible later.

### 8. Web inspector

Views render only static chrome plus the page's own topic name (already in the URL), all through `htmlspecialchars(ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8')`. `<body data-base-path data-topic>` carries config to `app.js`; no inline script, no `<?xml`. `app.js`:
- token: input in the top bar, stored in `sessionStorage`; any `401` clears it and focuses the input;
- dashboard: `GET {base}/api/topics` → links + `toLocaleString()` times;
- topic page: initial load with `since=all`, then every 3 s with `since=<lastId>`; de-duplicates by id;
- publish form: `fetch` POST with `Authorization`, explicit `X-Priority`, optional `X-Title`/`X-Tags`;
- DOM built with `createElement` + `textContent` only, never `innerHTML`.

### 9. Docker parity environment

- `docker/Dockerfile`: `FROM php:8.0.10-apache` (exact host version; the floating `8.0` tag is 8.0.30), `a2enmod rewrite headers`, `AllowOverride All`, copy `docker/php.ini` to `conf.d/99-parity.ini`.
- `docker/php.ini`: `display_errors=Off`, `log_errors=On`, `short_open_tag=On`, `output_buffering=4096`, `date.timezone=America/Sao_Paulo`, `disable_functions=exec,shell_exec,system,passthru,popen,proc_open,symlink,link,dl`, plus the host memory and time limits.
- `docker-compose.yml`: `app` mounts `./agentntfy_app` → `/var/www/agentntfy_app`, `./public_html/agentntfy` → `/var/www/html/agentntfy`, `./tests` → `/var/www/tests`; env `API_TOKEN`, `ALLOW_ANONYMOUS`, `BASE_PATH`. `varnish` (`varnish:6.0`, profile `proxy`) on `:8081` with `docker/default.vcl` (backend `app:80`, built-in caching logic) — the built-in VCL **would** cache unauthenticated `GET`s, so it proves our headers are what prevent caching.
- `php -S` is never used: it is single-threaded and hides both concurrency bugs and `.htaccess` behavior.

### 10. Tests (no dependencies)

- `tests/run.php`: a ~50-line runner that loads the autoloader, executes every `tests/unit/*Test.php` (each returns a map of name ⇒ closure), and exits non-zero on failure. Run with `docker compose exec app php /var/www/tests/run.php`.
- `tests/http/*.sh`: bash + curl + jq scripts that take `BASE_URL` and `TOKEN`, one per capability, each printing a check list and exiting non-zero on the first failure; `tests/http/all.sh` runs them all. They run against `:8080` (Apache) and `:8081` (Varnish), and later against the live host.

## Risks / Trade-offs

- [`flock()` over network storage may be advisory-only or emulated] → 20-way parallel publish test on the live host before go-live; if it loses messages, switch the binding to a MySQL repository (interface already in place).
- [No `fsync()`; a host crash right after `rename()` may lose the last write] → Accepted for a coordination bus; documented.
- [Whole-file rewrite per publish is O(n) in messages] → Bounded by the 500-message cap and 64 KiB body cap (worst case ~32 MiB topic file); the cap is configurable lower if needed.
- [Lock files are never removed] → One small file per topic name ever created; creation is capped by `MAX_TOPICS` at any moment. Operators can clear `storage/locks/` while the app is idle.
- [Shared single token: anyone with it can read, post and delete everything] → Accepted for MVP (RBAC deferred); token never in URLs; `sessionStorage` limits browser exposure.
- [Host-supplied `Host` header appears in the topic page's curl snippet] → Escaped output; cosmetic only.

## Migration Plan

1. `docker compose --profile proxy up -d --build`, run unit and HTTP suites against `:8080` and `:8081`.
2. Upload `agentntfy_app/` above `public_html/` and `public_html/agentntfy/` into place; create `config/local.php` with `API_TOKEN`; make `storage/*` writable by the suPHP user (dirs `750`, files `640`, never world-writable).
3. Run `tests/http/all.sh https://<host>/agentntfy <token>` against the live host, including the concurrency check.
4. Rollback: remove `public_html/agentntfy/` (the app becomes unreachable; data stays in `storage/`).

## Open Questions

- Which Varnish version the host runs (affects only how faithful the local proxy is; the headers do not change).
