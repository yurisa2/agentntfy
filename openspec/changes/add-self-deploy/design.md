# Design

## Context

- Hosting: Locaweb shared hosting, Apache 2.2 + suPHP behind Cloudflare (responses carry
  `server: cloudflare`). The account allows SFTP only: SSH commands run but print nothing. An
  `authorized_keys` file and a `cicd_tmp/` git clone from 2023 suggest key login once worked,
  but it is unconfirmed now.
- PHP runs as the account owner (suPHP), so PHP can write the app's own files. `index.php` sets
  `umask(0027)`, which suits private storage but would make new public assets unreadable by
  Apache (static files are served by Apache, not PHP).
- Layout: `agentntfy_app/` (code, `config/`, `storage/`) above the web root and
  `public_html/agentntfy/` (`index.php`, `.htaccess`, `assets/`). `config/local.php` and
  `storage/` exist only on the server.
- The repository is public, so GitHub serves any commit's archive and its check runs without a
  credential (unauthenticated API: 60 requests per hour per IP, and a shared host shares its IP).
  A commit's archive is about 218 KB.
- CI (`.github/workflows/ci.yml`) runs on `push` to `main` and on `pull_request`, with three
  jobs whose check runs are named `OpenSpec`, `Front end and API docs` and
  `PHP 8.0.10 on Docker + Varnish`. Its concurrency group `ci-<ref>` cancels an older run on
  the same ref when a newer push arrives.
- The client IP comes from a forwarded header on this host (`CLIENT_IP_HEADER`), which a client
  can set itself; the README already notes this.
- Unverified: whether PHP may open outbound HTTPS connections, whether `curl`, `phar` and
  `zlib` are loaded, and whether Cloudflare lets requests from GitHub-hosted runners through.
  Tasks 1.1 and 1.2 check these before any other work.

## Goals / Non-Goals

**Goals:**
- No password or SSH key involved in a deploy; one shared secret that can only ship green
  commits of `main`.
- A deploy either fully lands or leaves the previous files in place.
- The live site only moves forward unless the owner deliberately rolls back.
- GitHub Actions knows when the new commit is live, and fails loudly when it is not; every
  deploy on the server can be traced to the Actions run that sent it.

**Non-Goals:**
- Zero-downtime blue/green releases with directory switching (needs symlink support and a
  layout change on a host we cannot shell into).
- Keeping several old releases on disk (rollback is redeploying an earlier green commit).
- Approval gates (every green push ships, by decision).

## Decisions

### Pull-based self-deploy triggered by a signed request
GitHub Actions tells the server which commit to deploy; the server fetches it from GitHub
itself. *Alternatives:* GitHub pushing over SFTP with an SSH key (needs key login, and the key
opens the whole hosting account, every site in it); a cron poller (needs Locaweb cron, minutes
of lag). A signed pull keeps the blast radius of a leaked secret to "deploy a green commit of
`main`" and stores no credential on GitHub's side beyond that secret.

### Signature: HMAC-SHA256 over `"<timestamp>.<raw body>"`, 300-second window, no reuse
Same shape as webhook signatures (Stripe, GitHub); `hash_equals` for comparison. Signing the
whole raw body, not just the commit id, covers `mode` and `run_id` too, so a captured request
cannot be turned from `auto` into `manual`. Every signature that passes the check is stored in
`storage/deploy/seen.json` for 10 minutes (longer than the window) and never passes again, even
if the deploy then failed; the workflow therefore signs each attempt afresh, with a new
timestamp. *Alternative:* store only signatures of successful deploys. Rejected: a captured
request that hit a `502` could then be replayed later.

Failed signatures count against a `RateLimiter` bucket (`deploy:` + client IP, burst 5, refill
600 s). Because the client IP can be forged on this host, this is an extra layer against noisy
guessing, not the protection; the protection is a 64-hex-character secret
(`openssl rand -hex 32`), which cannot be guessed. With `DEPLOY_SECRET` shorter than 32
characters the route is not registered at all (`404`), and the attempt is logged as
`deploy_secret_too_short` so a misconfiguration is visible.

### Request modes: `auto` moves forward only, `manual` may go anywhere on `main`
Two GitHub Actions runs can finish out of order (push `A`, push `B`, `B`'s CI finishes first,
`A`'s run is re-run and finishes later). Two guards stop an older commit landing on a newer one:
1. The workflow only sends an `auto` request if the commit is still the tip of `main`
   (`gh api repos/{repo}/commits/main`). Otherwise it ends green, as "superseded".
2. The server, for `auto`, asks GitHub `compare/{live}...{sha}`: only `ahead` (the requested
   commit contains the live one) deploys; `identical` answers `unchanged`; anything else answers
   `409 older_than_live`. This holds even if guard 1 races with a new push.

`manual` (sent only by `workflow_dispatch`) skips the order check, so the owner can roll back,
and reinstalls the live commit in full instead of answering `unchanged`, so a hand-edited or
damaged file can be repaired. Both modes still require a green commit of `main`.

### Server-side verification with GitHub before download
`GET /repos/{repo}/compare/{branch}...{sha}`: status `behind` or `identical` means the commit
is in the branch history. `GET /repos/{repo}/commits/{sha}/check-runs?per_page=100`: group by
name, keep the most recent run of each (largest `started_at`, then `id`), and require
`conclusion: success` for every name in `DEPLOY_REQUIRED_CHECKS` (default: the three CI job
names). Taking the latest run means a commit whose first attempt failed and whose re-run
passed is green, and older runs from a pull request on the same commit do not matter.

This is defence in depth: the workflow only fires on green CI, but a leaked secret must not ship
arbitrary commits. A deploy costs up to three GitHub API calls (branch compare, check runs,
order compare). An optional `DEPLOY_GITHUB_TOKEN` (fine-grained, read-only, public repos) lifts
the shared-IP rate limit; without it, a `403`/`429` from GitHub becomes `502
upstream_unavailable` and the workflow retries up to three times, 20 seconds apart.

### Download and staging
`https://codeload.github.com/{repo}/tar.gz/{sha}` via the `curl` extension (HTTPS only,
certificate checks on, 30 s timeout, abort past 20 MB), saved under `storage/deploy/tmp/`.
A small tar reader of our own (`gzopen` plus 512-byte ustar headers, pax `path` records and GNU
long names) reads it, so links, devices and odd names are handled by our code rather than by
`PharData`'s path normalisation; checksums are verified, and the unpacked size is capped at
100 MB. The top-level `agentntfy-<sha>/` folder is stripped; only regular files
under `agentntfy_app/` and `public_html/agentntfy/` are written to `storage/deploy/staging/<sha>/`,
skipping links, absolute paths, `..`, `agentntfy_app/config/local.php` and
`agentntfy_app/storage/`. Staging lives in private storage, never under the web root.

### Swap: per-file rename under a lock, marker, backup and manifest
1. `flock` `storage/deploy/deploy.lock` without waiting (busy: `409`). `ignore_user_abort(true)`
   and `set_time_limit(120)` so a client timeout cannot cut a swap in half.
2. Load every class the deployer needs before touching files (the deployer replaces itself).
3. Write `storage/deploy/swapping` (marker). `index.php` checks it first and answers `503`
   `deploying` with `Retry-After: 2` unless the marker is older than 60 s. Then sleep 1 second,
   so requests that started before the marker (milliseconds each) finish on the old files.
   A request still running after that second could load a new file; the spec only promises
   that requests starting during the swap are held back.
4. For each staged file: copy the live file (if any) to `storage/deploy/backup/`, write the new
   content to `<target>.deploy-tmp` in the same directory, `chmod` (644 for files and 755 for
   directories under `public_html/`; 640 and 750 under `agentntfy_app/`), then `rename()` over
   the target. Per-file rename is atomic on one filesystem.
5. Delete files listed in the previous `storage/deploy/manifest.json` that the new release lacks.
   Files the deployer never installed are never deleted, so the first deploy deletes nothing.
6. Write the new manifest and `storage/deploy/current.json` (`sha`, `previous`, `mode`,
   `run_id`, `deployed_at`), remove the marker, release the lock.
On any failure in 4–5: restore every backed-up file, remove files that were new, remove the
marker, answer `500 deploy_failed`, log the cause. `current.json` keeps the old commit.

*Alternative:* directory switch (`releases/<sha>` plus a pointer). Rejected for now: the web
root path is fixed and `.htaccess` and assets must stay at `public_html/agentntfy/`.

### Deploy log
`storage/logs/deploy.log`, one JSON line per request that reaches the controller and is not
refused with `429` (so a flood of guesses cannot fill the disk): `time`, `ip`, `sha`, `mode`,
`run_id`, `status`, `error`, and on `500` a short cause. Never the secret, the signature, the
timestamp header or `DEPLOY_GITHUB_TOKEN`. It lives in private storage, next to the existing
logs, and is the server-side half of the trace back to a GitHub Actions run.

### Health reports the version from `current.json`
`MessageController::health()` reads `storage/deploy/current.json`; missing or unreadable means
`unknown`. The commit id of a public repository is not sensitive. The run id stays out of
`/health` (it is in the log and in `current.json`).

### GitHub Actions: a separate `deploy.yml` workflow
Triggered by `workflow_run` (workflow `CI`, type `completed`) and by `workflow_dispatch` with a
`sha` input. Runs in a `production` environment holding `DEPLOY_SECRET`, `concurrency: deploy`
with `cancel-in-progress: false`, `permissions: contents: read`. The shared script
`scripts/deploy-request.sh` builds the body, signs it with `openssl dgst -sha256 -hmac`, and
POSTs it; the secret reaches it through `env`, never a command line or log line.
*Alternative:* a job inside `ci.yml` with `needs`. Rejected: a manual rollback would rerun all
tests on the current head first, `ci.yml` also runs for pull requests, and `workflow_run` keeps
deploy permissions and the secret away from the test workflow.

### Correlation with GitHub Actions
How each GitHub Actions piece lines up with what the server does, and what proves the link:

| GitHub Actions | Value used | Server side | Why |
|---|---|---|---|
| `ci.yml` job names | check run names `OpenSpec`, `Front end and API docs`, `PHP 8.0.10 on Docker + Varnish` | `DEPLOY_REQUIRED_CHECKS` | The server checks the same jobs CI ran; renaming a job means updating the config. |
| `ci.yml` concurrency `ci-<ref>`, cancel in progress | an older `main` run ends `cancelled` | — | A quick second push usually cancels the first run, so it never triggers a deploy. |
| `workflow_run` trigger | `conclusion == 'success'`, `event == 'push'`, `head_branch == 'main'`, `head_repository.full_name == github.repository` | — | Only green pushes to this repository's `main` deploy; pull requests and forks (even a fork branch named `main`) never do. |
| `workflow_run.head_sha` | the commit CI tested | body `sha` | The server deploys exactly the tested commit, never "whatever `main` is now". |
| tip check, `gh api repos/{repo}/commits/main` with `GITHUB_TOKEN` | `main`'s current sha | `auto` order check (`compare/{live}...{sha}`) | Guard 1 in Actions, guard 2 on the server: no older commit lands by accident. |
| `workflow_dispatch` input `sha` | a commit of `main` chosen by the owner | `mode: "manual"` | Rollback and repair; still must be green and on `main`. |
| `github.run_id` | the deploy run | body `run_id`, `deploy.log`, `current.json` | Any deploy on the server points back to `https://github.com/{repo}/actions/runs/{run_id}`. |
| `production` environment | holds `DEPLOY_SECRET`; deployment branch rule `main`; URL `https://www.sa2.com.br/agentntfy/health` | `DEPLOY_SECRET` in `config/local.php` | Same secret on both ends, stored only in those two places; GitHub's Deployments page lists each deploy with a link to the live health check. |
| `concurrency: deploy`, no cancel | one deploy run at a time | `flock` on `deploy.lock` (`409`) | Two layers; the server lock also covers manual and automatic runs racing. |
| retry step | new timestamp and signature per attempt | `seen.json` replay store | Retries work; replays do not. |
| poll `/health` for `version`, smoke `/llms.txt` and `/openapi.json` | the commit | `current.json` | The run is green only once the commit is actually live. |
| `$GITHUB_STEP_SUMMARY` | `version`, `previous`, server status | response `{"status","version","previous"}` | The run page shows what changed on the server. |

Sequence for one push:

1. Push to `main` starts `CI` (three jobs; check runs on the commit).
2. `CI` completes `success` → `workflow_run` starts `Deploy` on the default branch.
3. `Deploy` checks the event filters, then that `head_sha` is still `main`'s tip.
4. `scripts/deploy-request.sh` POSTs `{"sha","mode":"auto","run_id"}`, signed.
5. Server: signature → body → `unchanged` short-circuit → GitHub branch and check-run test →
   order test → download → stage → swap → `current.json` → log line → `200 deployed`.
6. `Deploy` polls `/health` until `version` is the commit, smoke-tests, writes the summary.

### Bootstrap once by hand
The deployer must exist on the server before it can deploy itself: one last SFTP upload of the
change, then generate `DEPLOY_SECRET` (`openssl rand -hex 32`) straight into
`config/local.php` (uploaded over SFTP) and the `production` environment
(`gh secret set DEPLOY_SECRET --env production`), without printing it.

## Risks / Trade-offs

- [Outbound HTTPS from PHP blocked by the host] → Task 1.1 tests it first; if blocked, stop and
  revisit (fallback: GitHub uploading over SFTP with an SSH key, if key login works).
- [Cloudflare challenges requests from GitHub-hosted runners] → Task 1.2 sends real requests
  from a runner before building; if challenged, a Cloudflare WAF skip rule for
  `/agentntfy/api/deploy` and `/agentntfy/health` (the signature still protects the endpoint).
- [Shared-IP GitHub rate limit] → Optional read-only token; retries; a refused deploy changes
  nothing.
- [Code that rewrites code on a web server] → Off by default, 32+ character secret, signed body,
  time window and no reuse, GitHub-side proof that the commit is green on `main`, path
  filtering, never touching config or storage.
- [A leaked secret allows rollback] → Whoever holds it can deploy any older green commit of
  `main` in `manual` mode, including one with a known bug, but nothing that is not on `main` and
  green. Every attempt is logged with its IP; rotating the secret on both ends stops it.
- [Forged client IPs dodge the rate limit] → Accepted: the limit is an extra layer only.
- [Brief `503 deploying` during a swap (about a second)] → `Retry-After: 2`; agents already
  retry 5xx; the marker expires after 60 s.
- [A request still running after the 1-second wait sees mixed files] → Rare (requests take
  milliseconds); at worst one failed request, which the client retries.
- [A deploy that breaks the deployer itself] → GitHub Actions sees `/health` fail or keep the old
  version; recovery is a manual SFTP upload, as today.
- [Monitors matching the exact `/health` body] → The body gains `version`; the repository's own
  checks are updated in the same change, outside monitors must match on `status`.
- [Cloudflare caching assets] → Already handled: asset URLs carry `?v=<mtime>`, and each deploy
  writes new files with new modification times.

## Migration Plan

1. Implement and test locally (Docker), with GitHub calls replaced by fixtures in unit tests and
   a real deploy against the local stack from a published commit.
2. Upload the deployer over SFTP (last manual deploy), set `DEPLOY_SECRET` on the server and in
   the `production` environment, push: the first automated deploy should report `version` =
   that commit.
3. Rollback of the feature: delete `DEPLOY_SECRET` from `config/local.php` (endpoint returns
   `404` again) and disable the `deploy.yml` workflow; deploy by SFTP as before.

## Open Questions

- ~~Does Locaweb's PHP allow outbound HTTPS, and are `curl`, `phar` and `zlib` loaded?~~
  Answered by task 1.1 (2026-12-08): PHP 8.0.10 with `curl` (libcurl 7.29.0), `phar`, `zlib`
  and `openssl` loaded, `allow_url_fopen` on, `max_execution_time` 90, `set_time_limit` and
  `flock` available. HEAD requests with certificate checks to `api.github.com` and
  `codeload.github.com` both answered `200`. The deployer uses `curl`; because libcurl 7.29 is
  old, the 20 MB cap is enforced in a write callback rather than relying on
  `CURLOPT_MAXFILESIZE` (which does not stop chunked downloads).
- ~~Does Cloudflare pass POSTs and GETs from GitHub-hosted runners to the site?~~ Answered by
  task 1.2 (2026-12-08): from an `ubuntu-latest` runner, `GET /agentntfy/health` answered `200`
  with the JSON body and `POST /agentntfy/api/deploy` answered `404` `{"error":"not_found"}`;
  no challenge page, so no WAF rule is needed. The throwaway branch and its run were deleted.
