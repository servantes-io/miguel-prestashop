# Automated Addons Publishing and Validator CI Implementation Plan

> **For agentic workers:** REQUIRED SUB-SKILL: Use superpowers:subagent-driven-development (recommended) or superpowers:executing-plans to implement this plan task-by-task. Steps use checkbox (`- [ ]`) syntax for tracking.

**Goal:** CI runs the official PrestaShop Validator on every PR/`main`, and publishing a GitHub release uploads its `miguel.zip` to the PrestaShop Addons marketplace, blocked by validator errors.

**Architecture:** Small bash scripts in `.github/scripts/` do the work (validator call, report evaluation, release consistency check, changelog extraction); `php_tests.yml` gains a validator job and a job running the scripts' tests; a new `publish.yml` wires them together on `release: published`. Everything the upload uses (version, changelog) is read from inside the released zip.

**Tech Stack:** bash, curl, jq, unzip, GitHub Actions, `gh` CLI, `prestashop/publish-on-marketplace` ^2.0 (PHP CLI).

**Spec:** `docs/superpowers/specs/2026-11-20-marketplace-publish-design.md`

## Global Constraints

- Validator endpoint: `POST https://validator.prestashop.com/api/modules`, multipart fields `archive`, `key`, `compatibility_<version>=true`; overridable with `VALIDATOR_URL` (base URL) for tests.
- Secrets: `PRESTASHOP_VALIDATOR_API_KEY`, `PRESTASHOP_ADDONS_API_KEY` (passed to the upload CLI as env `MARKETPLACE_API_KEY`).
- Validator secret unset → validator step skipped with a GitHub `::warning::` annotation, exit 0 — on PRs **and** on release.
- Validator errors block (exit 1); warnings print but do not block.
- Archive name `miguel.zip`, top folder `miguel/` (existing `build-zip.sh`); `tests/` and `.github/` are already excluded from the zip.
- The uploaded zip is the release asset, never a rebuild.
- `metadata.json`: `technical_name: "miguel"`, `channel: "stable"`, `product_type: "module"`, `compatible_from: "1.7.8.0"`.
- Default `--update-type` is `updatemin`.
- Scripts must run on GitHub `ubuntu-latest` and on macOS (BSD sed/grep) — no GNU-only flags.
- Every new script carries no license header requirement (`.github` is excluded from header-stamp); `tests/ci/` is excluded too (`tests`).
- Git: commit on `feat/marketplace-publish`; integrate by merge commit (CLAUDE.md).

## Review Focus

1. Validator unreachable / HTTP error / non-JSON body while the key **is** set → fail with a clear message, never a silent pass. (Task 2: invalid-JSON test; Task 3: unreachable-URL test.)
2. A **pre-release** is published → nothing is uploaded to the stable channel. (Task 5: job-level `if`.)
3. Version lookalikes: `v1.5.1` vs `v1.5.10`, or the requested section being the last one in `CHANGELOG.md` → exact section only. (Task 4 tests.)
4. Tag/`miguel.php` mismatch or tag without `v` prefix → release check fails before validating or uploading. (Task 4 tests.)
5. Release published without a `miguel.zip` asset, or a manual retry for a tag that doesn't exist → workflow fails at download with the tag named. (Task 5: `gh release download` step, verified in the dry run.)

---

### Task 1: Capture a real validator response and pin the blocking rule

Discovery — needs the validator API key, which only the user has. Shell env does not persist between tool calls, so have the user run Step 2's command themselves with the `!` prefix and the key inline.

**Files:**
- Create: `tests/ci/fixtures/validator-real.json` (raw response for the current `miguel.zip`, key-free)
- Create: `tests/ci/fixtures/validator-clean.json`, `tests/ci/fixtures/validator-errors.json`, `tests/ci/fixtures/validator-warnings.json` (hand-trimmed from the real shape)
- Modify: this plan's Task 2 "Blocking rule" line and the spec's "Left to the builder" section with what was learned

**Interfaces:**
- Produces: the fixture files and a one-sentence blocking rule (e.g. "an item is an error when its `type` is `error`; string-only items in category X are errors") that Task 2 implements.

- [ ] **Step 1: Find the accepted compatibility field names.** `curl -s https://validator.prestashop.com/ | grep -o 'name="compatibility[^"]*"' | sort -u`. Expected: a list such as `compatibility_1.7`, `compatibility_8`, `compatibility_9`. Record it.
- [ ] **Step 2: Build the zip and call the validator once** (user runs, key in env):
  `make build-zip && curl -sS --fail-with-body -F archive=@miguel.zip -F key="$PRESTASHOP_VALIDATOR_API_KEY" -F compatibility_9=true <one -F per extra field from step 1> https://validator.prestashop.com/api/modules -o tests/ci/fixtures/validator-real.json`
  Expected: HTTP 200 and a JSON object of categories (the websenso client shows keys like `Structure`, `Licenses`, `Details`; items are strings, `{message,file,line,type}` objects, or `{messages:{…:{content:[…]}}}`).
- [ ] **Step 3: Confirm the fixture contains no secret** (`grep -c "$PRESTASHOP_VALIDATOR_API_KEY" tests/ci/fixtures/validator-real.json` → `0`) and decide the blocking rule from the real `type` values / categories. If several `compatibility_*` fields were rejected, record "9 only".
- [ ] **Step 4: Derive the three trimmed fixtures** — clean (no issues, `Details` only), errors (≥1 blocking item, including one nested `messages.content` item), warnings (only non-blocking items).
- [ ] **Step 5: Commit** — `git add tests/ci/fixtures docs/superpowers && git commit -m "test(ci): capture validator response fixtures"`

### Task 2: Validator report evaluator

**Files:**
- Create: `.github/scripts/validator-report.sh`
- Create: `tests/ci/lib.sh` (assert helpers), `tests/ci/test-validator-report.sh`, `tests/ci/run.sh` (runs every `tests/ci/test-*.sh`, non-zero if any fails)

**Interfaces:**
- Consumes: Task 1 fixtures and blocking rule.
- Produces: `validator-report.sh <response.json>` → prints `CATEGORY (n):` headers with `  • message (file:line) [type]` lines, then `Errors: N, warnings: M`; exit `0` (no errors), `1` (≥1 blocking item), `2` (file missing or not a JSON object — prints `Validator response is not valid JSON`). Each blocking item also emitted as `::error::<message>` (with `file=`/`line=` when present) so it annotates the PR. The `Details` category is never counted.
- Produces: `tests/ci/lib.sh` with `assert_exit <expected> <cmd…>` and `assert_contains <haystack> <needle>`.

**Blocking rule:** _(filled in by Task 1)_

- [ ] **Step 1: Write the failing tests** in `tests/ci/test-validator-report.sh`:
  - `clean` fixture → exit 0, output contains `Errors: 0`
  - `warnings` fixture → exit 0, output contains `Errors: 0, warnings: ` with a non-zero count
  - `errors` fixture → exit 1, output contains `::error::` and the nested item's message text
  - `real` fixture → exit matches what Task 1 observed
  - a file containing `<html>Bad gateway</html>` → exit 2, output contains `not valid JSON`
  - a missing path → exit 2
- [ ] **Step 2: Run** `bash tests/ci/run.sh` — expected FAIL (script missing).
- [ ] **Step 3: Implement `validator-report.sh`** with `jq`, flattening the three item shapes from Task 1 into `{category, message, file, line, type}` records, then applying the blocking rule.
- [ ] **Step 4: Run** `bash tests/ci/run.sh` — expected PASS.
- [ ] **Step 5: Commit** — `feat(ci): evaluate PrestaShop validator reports`

### Task 3: Validator call script and PR job

**Files:**
- Create: `.github/scripts/validate.sh`, `tests/ci/test-validate.sh`
- Modify: `.github/workflows/php_tests.yml` (two new jobs)

**Interfaces:**
- Consumes: `validator-report.sh <json>` (Task 2).
- Produces: `validate.sh <zip> [report-out=validator-report.json]` — env `PRESTASHOP_VALIDATOR_API_KEY`, optional `VALIDATOR_URL` (default `https://validator.prestashop.com`), optional `VALIDATOR_COMPATIBILITY` (space-separated versions, default from Task 1, e.g. `1.7 8 9`). Key empty → prints `::warning::PRESTASHOP_VALIDATOR_API_KEY is not set; skipping the PrestaShop validator` and exits 0. Zip missing → exit 1. curl failure/HTTP ≥400 → prints `::error::Validator request failed` with the HTTP status/body excerpt, exit 1. Otherwise saves the body to `report-out` and exits with `validator-report.sh`'s status (2 maps to 1).

- [ ] **Step 1: Write the failing tests** in `tests/ci/test-validate.sh`:
  - key unset → exit 0, output contains `::warning::` and `skipping`
  - key set, zip path missing → exit 1
  - key set, `VALIDATOR_URL=http://127.0.0.1:9` (refused), real small zip from a temp dir → exit 1, output contains `Validator request failed`
- [ ] **Step 2: Run** `bash tests/ci/run.sh` — expected FAIL.
- [ ] **Step 3: Implement `validate.sh`** (`curl -sS --fail-with-body`, one `-F compatibility_<v>=true` per entry, `--max-time 300`).
- [ ] **Step 4: Run** `bash tests/ci/run.sh` — expected PASS.
- [ ] **Step 5: Add jobs to `php_tests.yml`:**
  - `ci-scripts` ("CI script tests"): checkout, `bash tests/ci/run.sh`.
  - `validator` ("PrestaShop Validator"): checkout, `make build-zip`, `bash .github/scripts/validate.sh miguel.zip validator-report.json` with `env: PRESTASHOP_VALIDATOR_API_KEY: ${{ secrets.PRESTASHOP_VALIDATOR_API_KEY }}`, then `actions/upload-artifact` (current major, like the other pinned actions) of `validator-report.json` with `if: always()` and `if-no-files-found: ignore`.
- [ ] **Step 6: Lint** `actionlint .github/workflows/php_tests.yml` — expected no output.
- [ ] **Step 7: Commit** — `feat(ci): run the PrestaShop validator on PRs`

### Task 4: Release consistency check and changelog extraction

**Files:**
- Create: `.github/scripts/changelog-section.sh`, `.github/scripts/check-release.sh`
- Create: `tests/ci/test-changelog-section.sh`, `tests/ci/test-check-release.sh`, `tests/ci/fixtures/CHANGELOG.md` (sections `## v1.5.10`, `## v1.5.1`, `## v1.5.0`, last section `## v1.0.0`)

**Interfaces:**
- Produces: `changelog-section.sh <X.Y.Z> [changelog=CHANGELOG.md]` → prints the body between `## vX.Y.Z` (exact line match) and the next `## ` line or EOF, leading/trailing blank lines trimmed; exit 1 with `No CHANGELOG section for vX.Y.Z` if absent or empty.
- Produces: `check-release.sh <zip> <tag>` → requires tag `^v[0-9]+\.[0-9]+\.[0-9]+$`; unzips to a temp dir; requires `miguel/miguel.php` whose `$this->version = '…'` equals the tag without `v`; requires `changelog-section.sh` to succeed on `miguel/CHANGELOG.md` from the zip; prints `version=X.Y.Z` to stdout (for `$GITHUB_OUTPUT`); exit 1 with a message naming the mismatch otherwise.

- [ ] **Step 1: Write the failing tests:**
  - `changelog-section.sh 1.5.1 fixture` → contains v1.5.1's text, not v1.5.10's
  - `changelog-section.sh 1.0.0 fixture` (last section) → its text, exit 0
  - `changelog-section.sh 9.9.9 fixture` → exit 1, `No CHANGELOG section for v9.9.9`
  - `changelog-section.sh 1.5.0` on the repo's real `CHANGELOG.md` → starts with `Added:`
  - `check-release.sh`: test builds zips in a temp dir (`miguel/miguel.php` with `$this->version = '1.5.0';` + `miguel/CHANGELOG.md`): tag `v1.5.0` → exit 0, stdout `version=1.5.0`; tag `v1.5.1` → exit 1 mentioning both versions; tag `1.5.0` → exit 1; zip without a v1.5.0 changelog section → exit 1
- [ ] **Step 2: Run** `bash tests/ci/run.sh` — expected FAIL.
- [ ] **Step 3: Implement both scripts** (awk for the section; portable `sed -E`/`grep -E` only).
- [ ] **Step 4: Run** `bash tests/ci/run.sh` — expected PASS.
- [ ] **Step 5: Commit** — `feat(ci): check release version and extract its changelog`

### Task 5: Marketplace metadata and publish workflow

Needs the Addons `id_product` from the user (seller dashboard / product URL).

**Files:**
- Create: `.github/marketplace/metadata.json`
- Create: `.github/workflows/publish.yml`

**Interfaces:**
- Consumes: `check-release.sh` (Task 4), `changelog-section.sh` (Task 4), `validate.sh` (Task 3).

- [ ] **Step 1: Write `metadata.json`** — `{"id_product": "<from user>", "technical_name": "miguel", "display_name": "Miguel", "channel": "stable", "product_type": "module", "compatible_from": "1.7.8.0"}` (confirm `display_name` against the Addons listing).
- [ ] **Step 2: Write `publish.yml`:**
  - Triggers: `release: types: [published]`; `workflow_dispatch` inputs `tag` (string, required), `dry_run` (boolean, default `true`), `update_type` (string, default `updatemin`).
  - One job `publish`, `if: github.event_name == 'workflow_dispatch' || !github.event.release.prerelease`; `permissions: contents: read`; `concurrency: publish-<tag>`; `TAG` = `inputs.tag || github.event.release.tag_name`.
  - Steps: checkout (scripts from the workflow's ref) → `gh release download "$TAG" -p miguel.zip` (`GH_TOKEN: ${{ github.token }}`) → `check-release.sh miguel.zip "$TAG"` into `$GITHUB_OUTPUT` → `validate.sh miguel.zip` with the validator secret → unzip and `changelog-section.sh <version> miguel/CHANGELOG.md > changelog.txt` → `shivammathur/setup-php@v2` (PHP 8.2) → `composer global require prestashop/publish-on-marketplace:^2.0` → run `publish-on-marketplace prestashop:marketplace:publish --archive "$PWD/miguel.zip" --metadata-json "$PWD/.github/marketplace/metadata.json" --changelog-file "$PWD/changelog.txt" --update-type "$UPDATE_TYPE"` plus `--dry-run` when `inputs.dry_run` is true, env `MARKETPLACE_API_KEY: ${{ secrets.PRESTASHOP_ADDONS_API_KEY }}`; upload `validator-report.json` as an artifact (`if: always()`).
  - Missing `PRESTASHOP_ADDONS_API_KEY` → fail before upload with `::error::PRESTASHOP_ADDONS_API_KEY is not set`.
- [ ] **Step 3: Lint** `actionlint .github/workflows/publish.yml` — expected no output.
- [ ] **Step 4: Local dry run of the upload CLI** (Docker, user supplies the Addons key): `docker run --rm -v "$PWD":/app -w /app -e MARKETPLACE_API_KEY composer:2 sh -c 'composer global require -q prestashop/publish-on-marketplace:^2.0 && make build-zip && bash .github/scripts/changelog-section.sh 1.5.0 > /tmp/c.txt && ~/.composer/vendor/bin/publish-on-marketplace prestashop:marketplace:publish --dry-run --archive /app/miguel.zip --metadata-json /app/.github/marketplace/metadata.json --changelog-file /tmp/c.txt'` — expected: the tool lists the actions it would take and exits 0. Adjust the binary path to what `composer global config bin-dir --absolute` prints.
- [ ] **Step 5: Document** — README section "Releasing": tag → draft release → publish it → `publish.yml` validates and uploads; the two secrets; manual retry via "Run workflow" with `tag` and `dry_run`.
- [ ] **Step 6: Commit** — `feat(ci): publish releases to the PrestaShop Addons marketplace`

### After merge (not a task — needs `main`)

`workflow_dispatch` only appears once `publish.yml` is on the default branch: run it with `tag=v1.5.0`, `dry_run=true` and check the log (Review Focus 5: also run once with a non-existent tag).
