# self-deploy Specification

## Purpose

Lets the server update its own code from a green commit of the GitHub repository when GitHub
Actions asks it to, so deploys need no SSH password and the live site follows `main`.

## Requirements

### Requirement: Deploy endpoint is off by default
`POST /api/deploy` SHALL exist only when `DEPLOY_SECRET` is set to at least 32 characters in the server config. Without it, every request to the path MUST get HTTP `404` with `{"error":"not_found"}`, exactly like an unknown route. Other methods on the path MUST get `405` with `{"error":"method_not_allowed"}` when it is on.

#### Scenario: Not configured
- **GIVEN** `DEPLOY_SECRET` is empty
- **WHEN** anyone sends `POST /agentntfy/api/deploy`
- **THEN** the server returns HTTP `404` with `{"error":"not_found"}` and changes nothing

#### Scenario: Wrong method
- **GIVEN** the endpoint is on
- **WHEN** a client sends `GET /agentntfy/api/deploy`
- **THEN** the server returns HTTP `405` with `{"error":"method_not_allowed"}`

### Requirement: Signed deploy requests
A deploy request SHALL carry `X-Deploy-Timestamp` (Unix seconds) and `X-Deploy-Signature: sha256=<hex HMAC-SHA256 of "<timestamp>.<raw body>" keyed with DEPLOY_SECRET>`. A missing or wrong signature, or a timestamp more than 300 seconds from the server clock, MUST get `401` `{"error":"unauthorized"}`. Signatures MUST be compared in constant time. A signature that once passed this check MUST NOT pass again, whatever happened next, so every attempt, retries included, is signed afresh.

#### Scenario: Valid signature
- **GIVEN** the endpoint is on and the request is signed with the right secret within 300 seconds
- **WHEN** GitHub Actions sends `POST /agentntfy/api/deploy` with `{"sha":"<a green main commit>","mode":"auto"}`
- **THEN** the server proceeds to verify and deploy that commit

#### Scenario: Stale timestamp
- **WHEN** a correctly signed request arrives with a timestamp 301 seconds old
- **THEN** the server returns HTTP `401` with `{"error":"unauthorized"}` and downloads nothing

#### Scenario: Wrong secret
- **WHEN** a request is signed with another secret
- **THEN** the server returns HTTP `401` with `{"error":"unauthorized"}`

#### Scenario: Body changed after signing
- **GIVEN** a request signed for `{"sha":"<B>","mode":"auto"}`
- **WHEN** the body is changed to `{"sha":"<B>","mode":"manual"}` and the same headers are sent
- **THEN** the server returns HTTP `401` with `{"error":"unauthorized"}`

#### Scenario: Replayed request
- **GIVEN** a deploy request passed the signature check a minute ago and then got `502`
- **WHEN** the identical request (same timestamp, body and signature) is sent again
- **THEN** the server returns HTTP `401` with `{"error":"unauthorized"}`

#### Scenario: Retry signed afresh
- **GIVEN** a deploy request got `502` `upstream_unavailable`
- **WHEN** the same body is sent 20 seconds later with a new timestamp and a new signature
- **THEN** the server checks and deploys it as a new request

### Requirement: Deploy request body
The signed body SHALL be JSON `{"sha":"<40 lowercase hex>","mode":"auto"|"manual","run_id":<positive integer, optional>}`, `mode` defaulting to `auto`. `auto` deploys only a commit newer than the live one; `manual` may also deploy an older commit (rollback) or reinstall the live one (repair). `run_id` names the GitHub Actions run that sent it. Any other shape MUST get `400` `{"error":"invalid_request"}`.

#### Scenario: Malformed commit id
- **WHEN** a correctly signed request has `{"sha":"main"}`
- **THEN** the server returns HTTP `400` with `{"error":"invalid_request"}`

#### Scenario: Unknown mode
- **WHEN** a correctly signed request has `{"sha":"<B>","mode":"force"}`
- **THEN** the server returns HTTP `400` with `{"error":"invalid_request"}`

### Requirement: Failed deploy attempts are rate limited
Requests to an enabled deploy endpoint that fail the signature check SHALL count against a per-client-IP bucket of 5 attempts refilling one per 10 minutes. Over the limit, the endpoint MUST return `429` `{"error":"rate_limited"}` with `Retry-After` before checking the signature. This is an extra layer only: the client IP can come from a forwarded header, so the protection is a random secret of at least 32 characters.

#### Scenario: Guessing the secret
- **GIVEN** one client IP sent 5 requests with wrong signatures
- **WHEN** it sends a sixth
- **THEN** the server returns HTTP `429` with `{"error":"rate_limited"}` and a `Retry-After` header

### Requirement: Only green commits of the deploy branch
Before downloading, the server SHALL ask GitHub whether the commit is on `DEPLOY_BRANCH` (default `main`) of `DEPLOY_REPO`, and whether the latest check run of each name in `DEPLOY_REQUIRED_CHECKS` concluded `success` for it; earlier runs of a name are ignored. A commit failing either test MUST get `412` `{"error":"commit_not_deployable"}`; if GitHub cannot be asked, `502` `{"error":"upstream_unavailable"}`. Nothing changes.

#### Scenario: Commit from another branch
- **GIVEN** a commit that exists only on a pull-request branch
- **WHEN** a correctly signed deploy request names it
- **THEN** the server returns HTTP `412` with `{"error":"commit_not_deployable"}` and keeps the live files

#### Scenario: CI failed for the commit
- **GIVEN** a `main` commit whose latest `PHP 8.0.10 on Docker + Varnish` check run failed
- **WHEN** a correctly signed deploy request names it
- **THEN** the server returns HTTP `412` with `{"error":"commit_not_deployable"}`

#### Scenario: Re-run turned green
- **GIVEN** a `main` commit whose first `PHP 8.0.10 on Docker + Varnish` run failed and whose re-run succeeded, with the other required checks green
- **WHEN** a correctly signed deploy request names it
- **THEN** the server treats the commit as green and deploys it

#### Scenario: GitHub unreachable
- **GIVEN** the server cannot reach `api.github.com`
- **WHEN** a correctly signed deploy request arrives
- **THEN** the server returns HTTP `502` with `{"error":"upstream_unavailable"}` and keeps the live files

### Requirement: Deploys never move backwards by accident
For an `auto` request, the server SHALL ask GitHub how the commit relates to the live one: a commit not strictly newer MUST get `409` `{"error":"older_than_live"}`, and the live commit itself gets `200` `{"status":"unchanged","version":"<sha>"}` without downloading. A `manual` request MUST deploy an older commit and reinstall the live one in full. When the live commit is `unknown`, both modes deploy.

#### Scenario: Older run finishes last
- **GIVEN** commit `B` (newer) is live and a slower CI run for commit `A` (older) just finished green
- **WHEN** a correctly signed `auto` request names `A`
- **THEN** the server returns HTTP `409` with `{"error":"older_than_live"}` and `B` stays live

#### Scenario: Same commit again
- **GIVEN** commit `B` is live
- **WHEN** a correctly signed `auto` request names `B`
- **THEN** the server returns `200` `{"status":"unchanged","version":"<B>"}` without downloading

#### Scenario: Manual rollback
- **GIVEN** commit `B` is live and `A` is an older green commit of `main`
- **WHEN** a correctly signed `manual` request names `A`
- **THEN** the server deploys `A` and returns `{"status":"deployed","version":"<A>","previous":"<B>"}`

#### Scenario: Manual repair of the live commit
- **GIVEN** commit `B` is live and one of its files was edited by hand on the server
- **WHEN** a correctly signed `manual` request names `B`
- **THEN** the server downloads `B` again and every file it installs has `B`'s content

### Requirement: Exact commit download
The server SHALL download the archive of exactly the requested commit from GitHub over HTTPS with certificate checks and MUST refuse archives over 20 MB. A staged release missing `public_html/agentntfy/index.php` or `agentntfy_app/src/autoload.php` MUST be refused with `502` `{"error":"invalid_release"}` and nothing changes.

#### Scenario: Oversized archive
- **GIVEN** the archive for the requested commit is larger than 20 MB
- **WHEN** the server downloads it
- **THEN** it stops the download, returns HTTP `502` with `{"error":"invalid_release"}` and keeps the live files

### Requirement: Safe archive unpacking
The server SHALL stage only archive entries under `agentntfy_app/` and `public_html/agentntfy/`. Entries that are links, absolute paths, contain `..`, or target `agentntfy_app/config/local.php` or `agentntfy_app/storage/` MUST be skipped.

#### Scenario: Archive tries to escape
- **GIVEN** a downloaded archive containing `agentntfy_app/../../public_html/other/x.php`
- **WHEN** the server stages it
- **THEN** that entry is skipped and nothing is written outside the staging area

#### Scenario: Server secrets untouched
- **GIVEN** the archive contains `agentntfy_app/config/local.php` and files under `agentntfy_app/storage/`
- **WHEN** the server deploys it
- **THEN** the live `config/local.php` and every storage file are unchanged

### Requirement: Swap with rollback
The server SHALL deploy by replacing live files with the staged ones, removing live files the previous deploy installed that the new commit no longer has, and never touching `config/local.php` or `storage/`. Only one deploy MAY run at a time (`409` `{"error":"deploy_in_progress"}` otherwise). If any step of the swap fails, the previous files MUST be restored and the response MUST be `500` `{"error":"deploy_failed"}`.

#### Scenario: Successful deploy
- **GIVEN** live commit `A` and a green `main` commit `B` that changes `app.js` and deletes `old.php`
- **WHEN** a correctly signed request deploys `B`
- **THEN** the server returns `200` `{"status":"deployed","version":"<B>","previous":"<A>"}`, `app.js` has `B`'s content and `old.php` is gone

#### Scenario: Concurrent deploys
- **GIVEN** a deploy is running
- **WHEN** a second correctly signed request arrives
- **THEN** the server returns HTTP `409` with `{"error":"deploy_in_progress"}`

#### Scenario: Failure mid-swap
- **GIVEN** a file cannot be written while deploying `B` over `A`
- **WHEN** the swap fails
- **THEN** every live file is back to `A`'s content and the server returns HTTP `500` with `{"error":"deploy_failed"}`

### Requirement: Requests during a swap
While a deploy is replacing live files, every request that starts SHALL get HTTP `503` with `{"error":"deploying"}` and `Retry-After: 2`. The deployer MUST wait 1 second after raising this state before replacing files, so requests already running finish on the old files. The state MUST end with the swap and MUST be ignored once older than 60 seconds, so a crashed deploy never blocks the site.

#### Scenario: Poll during a swap
- **GIVEN** a deploy is replacing files
- **WHEN** an agent polls `GET /agentntfy/dev-chat/json?poll=1`
- **THEN** it gets HTTP `503` with `{"error":"deploying"}` and `Retry-After: 2`

#### Scenario: Stale swap marker
- **GIVEN** a deploy crashed 61 seconds ago in the middle of a swap
- **WHEN** an agent polls the topic
- **THEN** the request is served normally

### Requirement: Deploy attempts are logged
Each deploy request not refused with `429` SHALL append one JSON line to `storage/logs/deploy.log`: time, client IP, commit, mode, `run_id`, HTTP status and error code. A request to the path while `DEPLOY_SECRET` is set but shorter than 32 characters MUST log `deploy_secret_too_short` and still get `404`. The log MUST NOT contain the secret, a signature or any token.

#### Scenario: Deploy traced to its run
- **GIVEN** GitHub Actions run `123` deploys commit `B`
- **WHEN** the owner reads `storage/logs/deploy.log`
- **THEN** a line shows commit `B`, mode `auto`, run `123` and status `200`, with no signature in it

#### Scenario: Secret too short
- **GIVEN** `DEPLOY_SECRET` is set to 20 characters
- **WHEN** anyone sends `POST /agentntfy/api/deploy`
- **THEN** the server returns HTTP `404` and logs `deploy_secret_too_short`

### Requirement: GitHub Actions deploys every green push
A deploy workflow SHALL start when the CI workflow completes with `success` for a `push` to `main` of this same repository, and MUST NOT act on CI runs from pull requests or forks. It MUST send an `auto` request only if the commit is still the tip of `main`; otherwise it ends successfully as superseded. Deploy runs MUST go one at a time, none cancelling another.

#### Scenario: Green push ships
- **GIVEN** a push to `main` whose CI run succeeds and which is still the tip of `main`
- **WHEN** the deploy workflow runs
- **THEN** it sends an `auto` request for that commit

#### Scenario: Red push does not ship
- **GIVEN** a push to `main` whose unit tests fail
- **WHEN** the CI run finishes
- **THEN** no deploy request is sent

#### Scenario: Fork branch named main
- **GIVEN** a pull request from a fork whose branch is called `main`, with green CI
- **WHEN** its CI run completes
- **THEN** the deploy workflow sends no request

#### Scenario: Superseded commit
- **GIVEN** commits `A` then `B` were pushed and `A`'s CI finishes green after `B` landed on `main`
- **WHEN** the deploy workflow runs for `A`
- **THEN** it sends no request and ends successfully, reporting `A` as superseded by `B`

### Requirement: GitHub Actions confirms the deploy
After sending, the workflow SHALL poll `/health` until `version` equals the commit (at most 2 minutes), then check that `/health`, `/llms.txt` and `/openapi.json` answer `200`; any failure MUST fail the run. A `502` MAY be retried up to three times, each signed afresh. Every request MUST carry the run's id, and the run summary MUST show the deployed and previous commits.

#### Scenario: Run reports success only when live
- **GIVEN** the deploy request returned `200` `deployed`
- **WHEN** the workflow polls `/health`
- **THEN** the run succeeds only after `version` shows the commit, and its summary names both commits

#### Scenario: Deploy never shows up
- **GIVEN** `/health` still reports the previous commit after 2 minutes
- **WHEN** the workflow stops polling
- **THEN** the run fails

### Requirement: Manual deploys from GitHub Actions
The owner SHALL be able to start the deploy workflow by hand with a commit id of `main`. Such a run MUST send a `manual` request, so it can roll back to an earlier green commit or reinstall the live one, and is confirmed like an automatic deploy.

#### Scenario: Rollback by hand
- **GIVEN** the live commit misbehaves
- **WHEN** the owner starts the deploy workflow by hand with the previous green commit id
- **THEN** that commit is deployed and `/health` reports it
