---
name: package-testing
description: "Use this skill when writing, editing, fixing, or reviewing package tests with Pest 5 and Orchestra Testbench, including TDD, feature tests, unit tests, type coverage, arch tests, workbench behavior, commands, routes, config, migrations, and publishable resources."
license: MIT
metadata:
  author: laravel
---

# Package Testing

## Primary Goal

Prove package behavior with Pest 5, Orchestra Testbench, and the local `tests/TestCase.php` setup before or alongside implementation.

## Workflow

1. Start with TDD: write the smallest failing package test for the requested behavior, then implement the smallest change that makes it pass.
2. Cover happy-path, unhappy-path, and edge-case behavior when the feature has meaningful failure modes.
3. Prefer focused feature tests for package integration behavior and arch tests for broad constraints.
4. Use `composer test:unit -- --filter ...` while iterating, `composer test:types` when type-sensitive code changed, and `composer test` before finishing.
5. Keep real package tests in the suite and remove only throwaway tests created for local scaffolding experiments.

## Template Specifics

- `tests/TestCase.php` registers `LaravelPackageServiceProvider`, calls `withoutVite()` so dashboard tests do not need a built manifest, and forces `LaravelPackage::$authUsing` to allow access. Reset that property in a test when asserting the unauthorized path.
- `tests/Pest.php` binds the base test case to both `Feature` and `Unit`; `tests/ArchTest.php` runs in its own suite without it.
- Type coverage is gated at 100% by `composer test:types`, so every new `src` symbol needs native types. Command `$signature` and `$description` properties keep their `@var string` docblocks for this reason.
- Arch tests require `declare(strict_types=1)` in every `Laravel\Package` class and forbid `env()` outside config files.
- Assert publish wiring through `ServiceProvider::$publishGroups` rather than running `vendor:publish`, which writes real files into the Testbench skeleton.

## References

- `tests/TestCase.php`
- `tests/Pest.php`
- `tests/ArchTest.php`
- `tests/Feature/` and `tests/Unit/`
- `phpunit.xml.dist`
- `testbench.yaml`
- `composer.json` scripts

## Examples

- Test config merge and config override by asserting the default package config, then overriding the host config value in the Testbench app.
- Test routes with Testbench HTTP requests, commands with `$this->artisan(...)` assertions, and migrations against the SQLite test database.
- Test workbench behavior after `npm run build && composer build` when the assertion depends on published assets.

## Anti-Patterns

- Deleting real package tests because they are inconvenient.
- Relying only on smoke tests when behavior needs assertions.
- Testing implementation details when observable package behavior is available.
- Lowering the type coverage threshold instead of typing new code.
