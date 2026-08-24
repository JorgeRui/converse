---
name: package-testing
description: "Use this skill when writing, editing, fixing, or reviewing package tests with Pest 5 and Orchestra Testbench, including TDD, feature tests, unit tests, type coverage, arch tests, workbench behavior, commands, routes, config, and publishable resources."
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
4. Use `composer test:unit -- --filter ...` while iterating, `composer test:type-coverage` when type-sensitive code changed, and `composer test` before finishing.
5. Keep real package tests in the suite and remove only throwaway tests created for local scaffolding experiments.

## Package Specifics

- `tests/TestCase.php` registers `ConverseServiceProvider` and points the app at the `array` cache store and `sync` queue so state, locks, and jobs run in-process.
- `tests/Pest.php` binds the base test case to both `Feature` and `Unit`, and exposes a `payload('slack/app_mention')` helper that loads the webhook fixtures under `tests/Fixtures/`; `tests/ArchTest.php` runs in its own suite without it.
- Drive routing tests through `Converse::fake()` plus `Converse::incoming(...)`, and driver tests through `Http::fake()` with fixture payloads — never real platform APIs.
- Type coverage is gated at 100% by `composer test:type-coverage`, so every new `src` symbol needs native types. Command `$signature` and `$description` properties keep their `@var string` docblocks for this reason.
- Arch tests require `declare(strict_types=1)` in every `Laravel\Converse` class and forbid `env()` outside config files.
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
- Test the webhook with Testbench HTTP requests and `Bus::fake()`, commands with `$this->artisan(...)` assertions, and drivers by asserting the normalized events produced from `tests/Fixtures/` payloads.

## Anti-Patterns

- Deleting real package tests because they are inconvenient.
- Relying only on smoke tests when behavior needs assertions.
- Testing implementation details when observable package behavior is available.
- Lowering the type coverage threshold instead of typing new code.
