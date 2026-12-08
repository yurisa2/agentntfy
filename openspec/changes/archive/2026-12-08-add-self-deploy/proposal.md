# Proposal

## Why

Every deploy today is a person typing the hosting account's SSH password so a hand-built SFTP
batch can upload files, and the login times out if the password is not entered quickly. CI
already proves each push to `main` green, but nothing ships it, so the live site drifts from
`main` until someone is at the keyboard. The account only allows SFTP (remote commands print
nothing), so a classic "SSH in and pull" pipeline is not available.

## What Changes

- **Self-deploy endpoint** `POST /api/deploy`: off unless `DEPLOY_SECRET` is set in the server's
  `config/local.php`. A request names one commit and is signed with HMAC-SHA256 over a fresh
  timestamp and the request body, which names the commit, a mode (`auto` from the pipeline,
  `manual` from the owner) and the GitHub Actions run id. Each attempt is signed afresh. The
  server then:
  - confirms with GitHub that the commit is on `main` of the configured repository and that
    the latest run of every required CI check passed for it;
  - in `auto` mode, refuses a commit that is not newer than the live one, so a slow CI run can
    never put an older commit back; `manual` mode may roll back or reinstall the live commit;
  - downloads that exact commit's archive from GitHub (the repository is public, so no
    credential leaves the server), size-capped, and unpacks only `agentntfy_app/` and
    `public_html/agentntfy/` into a staging area, refusing unsafe paths;
  - swaps the new files in, never touching `config/local.php` or `storage/`, removing files the
    new commit no longer has, and putting the previous files back if the swap fails;
  - records the deployed commit and the run that sent it, and logs every attempt (never the
    secret or signature). An `auto` deploy of the commit already live is a no-op.
- **`/health` reports `version`**, the deployed commit id (or `unknown` before the first
  automated deploy), so the pipeline and people can see what is live.
- **GitHub Actions deploy workflow** (`deploy.yml`): when CI finishes green for a push to `main`
  of this repository (never a pull request or fork), and the commit is still `main`'s tip, it
  signs and sends the deploy request with the `DEPLOY_SECRET` secret of a `production`
  environment, waits until `/health` reports the new commit, then smoke-tests public routes.
  One deploy at a time; a failure fails the run; the run summary shows both commits.
- **Manual redeploy/rollback:** the same workflow can be started by hand with any earlier green
  commit of `main`, or with the live one to repair it.
- One-time bootstrap documented: upload the deployer once over SFTP, add `DEPLOY_SECRET` to
  `config/local.php` and to GitHub secrets. After that, no password is needed to deploy.
- OpenAPI document, README and AGENTS.md describe the endpoint, the pipeline and the bootstrap.

Out of scope:
- Managing `config/local.php` or any secret from GitHub (production config stays on the server).
- Approval gates before deploy (every green push ships, by decision).
- Database or storage migrations; deploying other sites on the same hosting account.
- A cron-based poller (possible later as a fallback; not needed for this design).

## Capabilities

### New Capabilities
- `self-deploy`: the signed deploy endpoint, commit verification against GitHub, safe unpacking,
  the file swap and its protections, deployed-version tracking, and the CI deploy job.

### Modified Capabilities
- `messaging-api`: the health endpoint adds the deployed `version`.
- `api-docs`: the OpenAPI document lists `POST /api/deploy`.

## Impact

- New: `agentntfy_app/src/Controllers/DeployController.php`, `agentntfy_app/src/Deploy/`
  (signature check, GitHub client, archive unpacker, file swapper), deploy state under
  `agentntfy_app/storage/deploy/`.
- Changed: `Router.php` (route), `MessageController::health()`, `config/app.php` and
  `local.php.example` (`DEPLOY_SECRET`, `DEPLOY_REPO`, `DEPLOY_BRANCH`, `DEPLOY_REQUIRED_CHECKS`,
  optional `DEPLOY_GITHUB_TOKEN`), `public_html/agentntfy/index.php` (wiring),
  `agentntfy_app/openapi/openapi.json`, new `.github/workflows/deploy.yml` and
  `scripts/deploy-request.sh`, `README.md`, `AGENTS.md`, and the tests that pin the exact health
  body (`tests/http/ops.sh`, `tests/http/docker-modes.sh`) plus the README route table.
- Server needs PHP outbound HTTPS to `api.github.com` and `codeload.github.com` plus the `phar`
  and `zlib` extensions; this is checked first, before anything else is built.
- New GitHub repository secret `DEPLOY_SECRET`; no SSH key or password stored anywhere.
- Security: the endpoint can replace the running code, so a leaked secret is limited to deploying
  green commits of this public repository's `main` (including rolling back to an older one);
  failed signatures are rate limited as an extra layer.
- Outside monitors that match the exact `/health` body must allow the new `version` field.
