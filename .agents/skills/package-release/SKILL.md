---
name: package-release
description: "Use this skill when preparing Laravel package releases: CHANGELOG.md updates, release notes, tags, version branches, or release automation changes. Never publish autonomously."
license: MIT
metadata:
  author: laravel
---

# Package Release

## Primary Goal

Prepare a safe package release checklist and implementation without tagging, pushing, or publishing unless the user explicitly approves that action.

## Workflow

1. Review `CHANGELOG.md`, the release workflows, the open diff, and pending package changes.
2. Validate the release state with `composer test` before recommending a release.
3. Confirm the release branch matches the tag's major version: `update-changelog.yml` aborts when a `1.2.3` tag targets a branch whose major version differs from `1`.
4. Confirm whether version metadata needs to change; Laravel packages rely on Git tags rather than a hardcoded version, but `extra.branch-alias` in `composer.json` should match the current branch.
5. Do not tag, push, or publish without explicit user approval.

## References

- `CHANGELOG.md`
- `.github/workflows/update-changelog.yml`
- `.github/workflows/tests.yml`
- `composer.json`
- `.gitattributes` (controls what the dist archive contains)

## Examples

- Prepare a release by checking changelog coverage, running `composer test`, and drafting the tag command for user approval.
- Verify a dist archive before release with `composer archive --format=tar` and confirm no dev-only paths leaked past `.gitattributes`.

## Anti-Patterns

- Creating tags, pushing branches, or publishing releases without explicit approval.
- Skipping `composer test` before a release recommendation.
- Treating the auto-generated `CHANGELOG.md` entry as a substitute for meaningful release notes.
