# Automated PrestaShop Addons publishing and validator CI — design

## Intent

Publishing a release to the PrestaShop Addons marketplace is manual today, and problems found by the
official PrestaShop Validator only surface when someone runs it by hand. We want CI to run the official
validator on every change and to upload each release to Addons automatically once it is published on
GitHub, refusing to upload anything the validator rejects.

## Goals

- The official validator (validator.prestashop.com) runs on every PR and on `main`.
- Publishing the draft GitHub release uploads that release's `miguel.zip` to Addons, with the matching
  `CHANGELOG.md` section as the version changelog.
- Validator **errors** block the upload; **warnings** are shown but do not block.

## Non-goals

- Changing how the draft release is created (`release.yml` stays as is: tag `v*` → draft release with `miguel.zip`).
- Automating Addons moderation or editing the product page.
- Re-implementing the validator's rules locally.

## Anti-goals

- Uploading a zip that differs from the one attached to the GitHub release.
- Uploading a version whose tag, `miguel.php` version and changelog disagree.
- Failing a run (fork PRs, repos without the secret) just because the validator secret is not set.

## Constraints

- The validator has no documented API. The endpoint used by the websenso `validate-online` tool is
  `POST https://validator.prestashop.com/api/modules`, multipart fields `archive` (the zip), `key` (API
  key) and `compatibility_<version>` = true; it answers synchronously with JSON grouped by category.
  Undocumented, so it may change.
- Upload goes through PrestaShop's `prestashop/publish-on-marketplace` CLI (seller API); it needs the
  Addons API key (from the Addons seller dashboard), a metadata JSON, the changelog and the archive.
- Zip must be named `miguel.zip` with `miguel/` as its top folder — `build-zip.sh` already does this.

## Approaches

1. **Small scripts + workflows in this repo** — `curl` call to the validator, PrestaShop's upload CLI.
   Readable, one dependency, and it is PrestaShop's own. **Chosen.**
2. websenso `prestashop-module-devtools` — less code, but built for interactive use (prompts, config
   file) and puts a third-party package on the release path.
3. A reusable GitHub Action in its own repo — only pays off with several modules; overhead for one.

## Design

**Secrets:** `PRESTASHOP_VALIDATOR_API_KEY`, `PRESTASHOP_ADDONS_API_KEY`.

**`.github/scripts/validate.sh <zip>`** — posts the zip to the validator, prints a readable report
(categories and items), writes the raw JSON to a file for upload as a CI artifact, and exits non-zero
when the response contains errors.

**Missing validator secret:** wherever the validator runs (PR job and release workflow), if
`PRESTASHOP_VALIDATOR_API_KEY` is not set the validator step is skipped with a warning annotation and
the run continues — on release, the upload then goes ahead unvalidated.

**`php_tests.yml`** — new `validator` job: build the zip with `build-zip.sh`, run `validate.sh`, upload
the JSON report as an artifact.

**`.github/marketplace/metadata.json`** — committed: `id_product`, `technical_name: "miguel"`,
`display_name`, `channel: "stable"`, `product_type: "module"`, `compatible_from`.

**`.github/workflows/publish.yml`** — on `release: published` (plus `workflow_dispatch` with a `tag`
and a `dry_run` input, to retry a failed upload or rehearse one):

1. Download `miguel.zip` from that release (no rebuild).
2. Check consistency: tag `vX.Y.Z` = `$this->version` in `miguel.php` inside the zip, and `CHANGELOG.md`
   has a `## vX.Y.Z` section. Fail otherwise.
3. Run `validate.sh` on the zip (skipped with a warning if the secret is not set); stop on errors.
4. Extract the `## vX.Y.Z` section of `CHANGELOG.md` into a changelog file.
5. Install `prestashop/publish-on-marketplace` (pinned `^2.0`) and run
   `prestashop:marketplace:publish --archive … --metadata-json … --changelog-file …`
   with `MARKETPLACE_API_KEY` from the secret (`--dry-run` when requested).

## My calls (please check)

- `compatible_from` = `1.7.8.0` (the oldest version CI tests), not `1.7.0.0`.
- Validator is asked for compatibility with **1.7, 8 and 9** if the API accepts several
  `compatibility_*` fields; otherwise 9 only.
- Upload type always the tool's default (`updatemin`, minor update); a `workflow_dispatch` input can override it.

## Left to the builder

- Which response categories count as "errors" vs "warnings": first step of implementation is one real
  validator call with the key, then pin the blocking categories from the actual JSON.
- The exact `compatibility_*` field names the API accepts (check the validator web form).
- `id_product` value for `metadata.json` (from the Addons seller dashboard).
