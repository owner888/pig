# Releasing pig

Moved out of `AGENTS.md`, which goes into every request; this is read when a release is made.
Nothing is committed, tagged or pushed until the developer has reviewed the change and said to.

## Steps, in order

1. **Regenerate the model catalogue**, as upstream's `build` runs `generate-models` first:
   `php scripts/generate-models.php` (it ends by running `build-models.php`), its result in a commit
   of its own so models.dev's drift stays out of the release's real changes. Only when the
   catalogue changed, and only `vendor/bin/phpunit packages/ai/test` before that commit: the rest
   was tested as it was written, and CI runs the whole suite on the push and the tag — too late for
   a broken catalogue, which is out once the tag is. Also after porting anything that changes the
   generator's rules or `BuiltinCatalog.php`; not in between, since each run pulls whatever
   models.dev changed meanwhile.

   ```bash
   php scripts/generate-models.php
   git add -A packages/ai/data/models scripts/BuiltinCatalog.php
   git diff --cached --quiet || { vendor/bin/phpunit packages/ai/test && git commit -m "Regenerate the model catalogue from models.dev" || git restore --staged packages/ai/data/models scripts/BuiltinCatalog.php; }
   ```

   A failing test unstages the catalogue again, and the release stops there until it is fixed: left
   staged, it went into the next commit, which for 2.0.46 was the release itself — tagged and pushed
   with the failing test in it.
2. **Update the documentation before the tag**, without being reminded. Go over everything
   user-visible in the release (commands, options, settings, slash commands, file formats,
   defaults) and update, in order:
   1. `README.md` + `README.zh-CN.md`;
   2. the site docs, `../agc-server/app/Views/pig/docs/{en,zh-cn}/*.md` (formerly smart-book) (a new page also goes into
      `nav.json`) — pigagent.dev/docs serves them;
   3. `php scripts/sync-docs.php`, which copies the site's English pages into `docs/*.md`, the copy
      the package ships (`DocsTest` fails while they differ);
   4. `CHANGELOG.md`'s `## Unreleased` becomes `## [x.y.z] - date`, and the file is copied to
      `../agc-server/app/Views/pig/CHANGELOG.md`, which the site's banner version and /changelog
      page read.

   A purely internal refactor does 4 only. The release notes say what each of the four changed, or
   why one was not.
3. **Bump the patch version and tag it**: every release raises the version (`v0.2.3` → `v0.2.4`)
   and gets a new tag of its own; an existing tag is never overwritten (`git tag -f`, `git push -f`).

## Coordinated extension compatibility

A breaking extension API change must be released with matching independent packages. Check each
package's real remote `main` and tags (`git ls-remote`), not only `git describe`: installed git
packages can have shallow history and incomplete local tags, and their update mechanism can reset
an unpushed main to the remote. Verify the reviewed compatibility commits are still ancestors of
the local tip; recover a reset from the existing commit/reflog without discarding unrelated work.
Run the packages' fixture suites against the candidate core checkout, including web-search's
separate browser integration gate when relevant. Record the actual latest remote version before
choosing the next tag. Do not publish a breaking core tag ahead of its compatible packages.

Keep catalogue regeneration in its own reviewed commit. Release documentation must tell users to
update core and packages together (`pig update --all`). The website repository is shared: stage
only pig's documentation and changelog. A preflight check may prepare and verify an uncommitted
catalogue or docs change; it does not authorize a push, tag or release.

## CHANGELOG format

It matches upstream pi's exactly: `## [x.y.z] - YYYY-MM-DD` (e.g. `## [0.87.1] - 2026-09-22`), and
the items grouped under `### New Features` (major highlights, new model workflows), `### Added`
(new capabilities, options, APIs, tools), `### Changed` (behaviour, defaults, refactoring) and
`### Fixed` (bugs, crashes, protocol corrections). Only sections with items are included, and each
entry says what changed and why.

## Scripts

```bash
php test/live.php                 # the providers against the real endpoints — costs money, needs keys
                                  # `… google` for one provider, `… google/<model-id>` for one model
php scripts/generate-models.php   # rewrite the built-in rows (scripts/BuiltinCatalog.php) from models.dev,
                                  # then the pi-format catalogue Ai\Models reads (packages/ai/data/models/)
                                  # `--dry-run` prints them; `--from <file>` reads a saved api.json
php scripts/build-models.php      # rebuild packages/ai/data/models/ after editing BuiltinCatalog.php by hand
php scripts/bench-tui.php [session.jsonl] [regular|fullscreen] [cols] [rows]
                                  # ms and bytes per frame on a real conversation against a fake terminal
php scripts/eval.php [--json] [--keep] [name …] [-- <bin/pig options>]
                                  # the cases under evals/ through `bin/pig -p` — costs money
```

`test/AssertsThrows.php` adds `assertThrows()`, which asserts a throw mid-test and hands back the
exception (`expectException()` scopes to the whole method). PHPUnit 12 is the newest that runs on
PHP 8.3; 13 needs 8.4.
