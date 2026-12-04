<!--
Thanks for contributing to middag-io/wordpress!
Please fill in the sections below. PRs target the `main` branch.
-->

## Summary

<!-- What does this PR change, and why? Keep it focused on a single concern. -->

## Related issues

<!-- Link issues this PR addresses. Use "Closes #123" to auto-close on merge. -->

Closes #

## Type of change

<!-- Check all that apply. These mirror the Conventional Commit type used in your commit messages. -->

- [ ] `feat` — a new feature
- [ ] `fix` — a bug fix
- [ ] `refactor` — a code change that neither fixes a bug nor adds a feature
- [ ] `docs` — documentation only
- [ ] `test` — adding or correcting tests
- [ ] `chore` — tooling, build, or maintenance changes
- [ ] `perf` — a performance improvement
- [ ] `style` — formatting only (no behavior change)

## Breaking change

<!--
Does this PR change public API or the wire contract in a backward-incompatible
way? If so, describe the break below. The rules are in
https://docs.middag.dev/libraries/reference/versioning-and-compatibility/ (see
also CONTRIBUTING.md §Versioning): a break (`!` or a `BREAKING CHANGE:` footer)
needs an open MAJOR window and, where possible, a deprecation in an earlier
MINOR. Until then the PR waits; keep it current by merging `main` (never rebase
or force-push).
-->

- [ ] This PR introduces a breaking change (described above)
- [ ] The `php-version-family-check / check` job passes

## Checklist

- [ ] Targets the `main` branch
- [ ] `composer check` passes locally
- [ ] `composer test` passes locally
- [ ] Commits follow Conventional Commits
- [ ] No `Co-Authored-By` trailers in any commit
- [ ] Docs / `CHANGELOG.md` updated when relevant
- [ ] New behavior is covered by tests
