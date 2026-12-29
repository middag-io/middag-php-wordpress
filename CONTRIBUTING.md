# Contributing

Thanks for your interest in contributing to `middag-io/wordpress`, the WordPress
host adapter for the [MIDDAG framework](https://github.com/middag-io/middag-php-framework).

## Getting started

Requirements: PHP 8.3+ and Composer 2.

```bash
git clone https://github.com/middag-io/middag-php-wordpress
cd middag-php-wordpress
composer install
```

`composer install` registers the Git hooks (`core.hooksPath .githooks`); the
`commit-msg` hook enforces Conventional Commits.

## Dependency resolution

This adapter depends on the OSS `middag-io/framework` package (which transitively
brings in `middag-io/ui`). All dependencies are OSS or host-provided; no private
infrastructure is required.

- **Local development** can resolve `middag-io/framework` from a sibling path
  repository (`../middag-php-framework`, symlinked) declared in the
  **root/consumer** `composer.json` — this package's own
  `composer.json` carries no `repositories` entry. Clone the framework next to
  this repo if you want to edit both together. This is a development-only
  convenience and has no effect on published releases.
- `composer.lock` is **gitignored**. A local lock that references path or dev
  versions of the framework is expected development state — **not** a defect in
  the released package.
- CI and external consumers resolve the `middag-io/*` packages from Packagist —
  no private mirror and no credentials.

## Quality gates

Every change must pass:

```bash
composer check   # PHP-CS-Fixer (dry-run) + Rector (dry-run) + PHPStan (level 8)
composer test    # PHPUnit (includes the boundary guard test)
composer test:cov # PHPUnit with line coverage
```

- **PHPStan runs at level 8**, and `composer check:stan:ceiling` runs the same
  level against the top of the supported PHP range. The baseline
  (`phpstan-baseline.neon`) holds one thing only: the places where
  `php-stubs/wordpress-stubs` declares a parameter of a WordPress function
  more narrowly than a value the adapter receives at run time can be proved to
  be (`literal-string`, `non-falsy-string`, `lowercase-string`, `int<1, max>`).
  The file's header lists the families and the reason for each. A new error is
  fixed in the code; it goes in the baseline only when it is shown to belong to
  one of those families, and the header is updated with it.
- **Line coverage has a floor of 84.61%** in CI, measured once with PCOV on
  PHP 8.3 — 5777 of 6828 lines when the floor was set. A run under the
  floor fails the pull request, and a run exactly on it passes. Raise the floor
  when the real figure rises; never lower it to make a red run green. Measure
  locally with `composer test:cov`.
- **The floor is aggregate line coverage**, so a test carries no covers marker
  that narrows it: PHPUnit discards every line a test runs outside its marker.
  The `php_unit_test_class_requires_covers` rule of PHP-CS-Fixer, which adds
  one to each class, is off for that reason; do not turn it back on. Write
  `#[CoversNothing]` by hand, with the reason on the same line, only in a test
  that runs no line of `src/`: a scan of the source, of reflection or of the
  documents.
- **Compatibility check.** Every pull request compares the `@api` surface with
  the latest tag (`ci / bc-report`). It reports while that tag is a
  pre-release, and fails the pull request once it is a stable release.
- **Domains.** The `source-domains` job fails when a file names a domain that
  `.domain-allowlist` does not hold. An example uses a reserved name
  (`example.org`, `.test`, `.invalid`); a domain the code has to name is one
  line there, with its reason.

The container dump tests write real directories, never under a system
temporary directory (the dump refuses one): under the repository's
gitignored `.cache/`, or under `$HOME/.cache/middag-wordpress-tests` when the
checkout itself is under a temporary directory, which the tests remove again
once it is empty. Set `MIDDAG_TEST_DUMP_BASE` to an absolute path outside the
temporary directories to choose the place yourself.

A change to code that calls WordPress also runs the integration suite, on a
real WordPress and a real MySQL database
([`tests/Integration/README.md`](tests/Integration/README.md)):

```bash
composer test:integration
```

`tests/Cases` runs the cases of `middag-io/test-cases` on the same WordPress, with
`composer test:cases`. A fix that makes a known case pass takes it out of `known()`
in the same change. See [`tests/Cases/README.md`](tests/Cases/README.md).

Auto-fix style and Rector findings with:

```bash
composer fix
```

The `AdapterPluginIsolationTest` guard test (run as part of `composer test`)
enforces that `src/` names only the OSS MIDDAG namespaces (`Middag\WordPress`,
`Middag\Framework`, `Middag\Ui`), so the adapter stays consumable on its own.
The other guards are in `tests/Architecture/`.

## Commit and PR conventions

- [Conventional Commits](https://www.conventionalcommits.org/): `type(scope): description`.
  Types: `feat`, `fix`, `chore`, `docs`, `style`, `refactor`, `perf`, `test`,
  `build`, `ci`, `revert`.
- Keep pull requests focused. Update tests and docs alongside code.
- Releases are automated by [release-please](https://github.com/googleapis/release-please)
  from commits merged to `main`.

### Versioning

Releases are cut **exclusively** by release-please, never by a manual tag. Only
the MAJOR version is shared with the other `middag-php-*` libraries; MINOR and
PATCH are per library. `fix:` cuts a PATCH. `feat:` is accepted only while this
repository's 2.N window is open, and a MINOR is cut only by a `Release-As: 2.N.0`
commit; from `2.0.0` every other releasing commit bumps the PATCH
(always-bump-patch). `!` or `BREAKING CHANGE:` needs a MAJOR window. Give each
commit the type that matches the change. Every PR runs the version check `php-version-family-check / check`,
which fails a commit outside an open window: keep the PR current by merging
`main` (never rebase or force-push) until the window opens. The rules are in
[`API-STABILITY.md`](API-STABILITY.md#versioning-from-200) and on
[Versioning and compatibility](https://docs.middag.dev/libraries/reference/versioning-and-compatibility/) (see its Releases section).

## Code of conduct

This project has a [Code of Conduct](CODE_OF_CONDUCT.md). By participating you
agree to uphold it; the reporting contact is listed there.
