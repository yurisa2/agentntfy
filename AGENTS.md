# Working on AgentNtfy

Rules for people and coding agents changing this repo. The project's context and conventions
are in `openspec/config.yaml`; the current behaviour is in `openspec/specs/`.

## Every behaviour change goes through OpenSpec

1. **Propose:** `openspec new change <kebab-name>` (or the `openspec-propose` skill). Write the
   proposal, the delta specs, the design (when there is a real choice) and the tasks.
   Run `openspec validate <name> --strict` before writing code.
2. **Apply:** implement task by task and tick each box in `tasks.md` as it lands. If the code
   needs to differ from the spec, update the spec first (`openspec-update-change`), not after.
3. **Verify:** run the full suite (below). OpenSpec's lifecycle hooks in `openspec/config.yaml`
   remind agents of this after apply and before archive.
4. **Archive:** `openspec archive <name> --yes` merges the delta specs into `openspec/specs/`.
   Commit the code, tests and the archived change together.

Pure fixes that change no specified behaviour (a typo, a refactor, a test) may skip the change,
but still need the tests. When unsure, write the change: it is cheap.

Check where things stand with `openspec list`, `openspec view` and `openspec doctor`.

## Tests

The Docker stack mirrors production (PHP 8.0.10 + Apache; Varnish on 8081):

```bash
docker compose --profile proxy up -d --build
docker compose exec -T app php /var/www/tests/run.php            # unit
node --test tests/js/*.test.js                                    # front end
bash tests/http/all.sh                                            # HTTP, direct
bash tests/http/all.sh http://localhost:8081/agentntfy            # HTTP, through Varnish
bash tests/http/docker-modes.sh                                   # restarts the app with other settings
npx -y @redocly/cli lint agentntfy_app/openapi/openapi.json       # when the API changes
openspec validate --all --strict
```

CI (`.github/workflows/ci.yml`) runs the same on every push and pull request.

## Hard constraints

- PHP 8.0.10 only: no `fsync()`, `readonly`, enums, `array_is_list()`, `never`, intersection
  types, first-class callables or `Random\Randomizer`.
- Dynamic responses send `Cache-Control: no-store, no-cache, must-revalidate, max-age=0, private`.
- Views escape with `htmlspecialchars`; front-end code uses `textContent` (no `innerHTML`, no
  inline `<script>`, no `<?xml`).
- Link assets with `$asset('name')` in views so URLs carry `?v=<mtime>`; Cloudflare caches
  assets for a day.

## Secrets

The repo is public. The admin token lives only in `.deploy/` and `agentntfy_app/config/local.php`,
both gitignored. Never print it, paste it into chat or commit it; check the staged diff for it
before every commit.

## Deploy

Pushing to `main` deploys: when CI is green, `.github/workflows/deploy.yml` sends a signed
request and the server updates itself (README "Deploys"). So push to `main` only when the owner
asks, and check the `Deploy` run and `/health` `version` afterwards. Roll back with the `Deploy`
workflow's "Run workflow" and an earlier commit of `main`.

SFTP uploads are only for the first install and for recovery if a deploy breaks the deployer.
The deploy secret, like the admin token, lives only in the server's `config/local.php`, GitHub's
`production` environment and `.deploy/` (gitignored): never print it or commit it.
