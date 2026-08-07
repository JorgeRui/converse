---
name: package-compatibility
description: "Use this skill when reviewing Laravel package compatibility across composer constraints, PHP versions, Laravel versions, Testbench versions, dependency stability lanes, or matrix-sensitive code and workflow changes."
license: MIT
metadata:
  author: laravel
---

# Package Compatibility

## Primary Goal

Keep package code, dependencies, and workflows compatible with the supported Laravel 13 and PHP 8.4+ matrix.

## Workflow

1. Read `composer.json` first to determine PHP, Laravel, and Testbench constraints.
2. Check changed code against Laravel 13 APIs and PHP 8.4+ syntax before adopting newer framework or language features.
3. Review `.github/workflows/tests.yml` for the PHP versions and dependency stability lanes actually covered.
4. When changing dependencies, confirm constraints still allow the intended Laravel and Testbench versions, and that `illuminate/*` requirements stay in sync with each other.
5. Validate with the smallest local command available, then rely on CI for the full matrix.

## Support Matrix

- PHP: `^8.4` (CI runs 8.4 and 8.5).
- Laravel: `^13.0` on the `illuminate/bus`, `illuminate/console`, `illuminate/contracts`, `illuminate/http`, `illuminate/queue`, `illuminate/routing`, and `illuminate/support` components.
- Testbench: `^11.0`, which is the Laravel 13 lane.
- Widening support to an older Laravel release means widening every `illuminate/*` constraint, the Testbench constraint, and the CI matrix together.

## Workflows

- `tests.yml` is defined in this repository and owns the PHP and stability matrix.
- `coding-standards.yml`, `static-analysis.yml`, `issues.yml`, `pull-requests.yml`, and `update-changelog.yml` call the shared `laravel/.github` reusable workflows. Behavior changes belong upstream; only the `php` input is set here, and it must track the minimum supported PHP version.
- The shared static analysis workflow runs `vendor/bin/phpstan`, so `phpstan.neon.dist` must work without extra flags.
- The shared coding standards workflow runs a globally installed `pint` against `pint.json` and commits the result.

## References

- `composer.json`
- `.github/workflows/`
- `phpstan.neon.dist`
- `tests/`
- `workbench/`

## Anti-Patterns

- Assuming the latest local dependency version represents the whole support matrix.
- Adding PHP syntax or Laravel APIs that exceed the `composer.json` constraints.
- Bumping the `php` input on one reusable workflow without bumping the others and `composer.json`.
- Removing dependency stability lanes because they are slower than a single happy path.
