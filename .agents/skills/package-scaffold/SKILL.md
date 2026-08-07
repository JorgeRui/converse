---
name: package-scaffold
description: "Use this skill when adding Laravel package capabilities or wiring them through the service provider: commands, routes, config merges, drivers, publish tags, workbench files, or console-only behavior."
license: MIT
metadata:
  author: laravel
---

# Package Scaffold

## Primary Goal

Add package features in the right place and wire them through the service provider using explicit Laravel APIs, keeping package names, namespaces, config keys, and publish tags consistent.

## Workflow

1. Inspect the existing package structure, the current service provider, and the README setup notes before creating files.
2. Identify whether the request touches commands, routes, config, drivers, tests, documentation, compatibility, or the release flow.
3. Create the capability files under Laravel-native package paths and use the configured package names, namespaces, publish tags, URLs, and badges consistently.
4. Wire the capability through the service provider using the patterns in *Provider wiring* below.
5. Use `package-testing` for coverage, update the README when user-facing behavior changes, use `package-compatibility` for matrix-sensitive changes, and use `package-release` for release tasks.
6. Add only the files needed for the requested capability and validate with the narrowest relevant command before broader checks.

## Provider Wiring

1. Keep the `register()` / `boot()` split intact: container bindings and `mergeConfigFrom` in `register()`, route registration, bot-definition loading, and publishing in `boot()`.
2. Keep the `registerRoutes()`, `registerBots()`, `registerPublishing()`, and `registerCommands()` methods as the seams for new wiring rather than inlining everything into `boot()`.
3. Guard console-only publishing and command registration with an early `runningInConsole()` return before calling `publishes` or `commands`.
4. Name publish tags with the `converse-*` convention so consumers can target individual resource groups (`converse-config`, `converse-routes`).
5. `routes/converse.php` in the host app holds bot definitions, not HTTP routes; it is loaded broadcasting-style on every boot, even when routes are cached. The only HTTP route is the `POST /converse/{bot}` webhook.
6. New drivers live under `src/Drivers/{Platform}/`, extend `Laravel\Converse\Drivers\Driver`, declare the `Contracts\Supports*` capabilities their platform has, and are created by a `create{Platform}Driver` method on `ConverseManager` (built-in) or `Converse::extend` (third-party).
7. Register new package service providers in `testbench.yaml` under `providers`. Testbench does not auto-discover the package under development, so a provider that is missing there will silently publish nothing in the workbench.
8. Add tests for the observable provider behavior: merged config, loaded routes, publish tags, or command registration.

Provider wiring anti-patterns:

- Loading host app state too early during provider registration.
- Calling `env()` outside config files; use config values after `mergeConfigFrom` instead.
- Registering web-only concerns unconditionally when the package can run in console contexts.
- Reintroducing string controller references or route group `namespace` keys; use `[Controller::class, 'method']` or invokable controllers.
- Adding migrations or database tables; all package state belongs in the cache-backed `ConversationStore`.

## References

- `src/ConverseServiceProvider.php`
- `src/ConverseManager.php`, `src/BotRegistrar.php`
- `src/Drivers/`, `src/Cards/`, `src/Http/Controllers/`, `src/Console/`
- `config/converse.php`
- `routes/converse.php` (published stub)
- `workbench/`
- `tests/Feature/` and `tests/Unit/`

## Examples

- Add an Artisan command: create the class under `src/Console`, register it in the `commands` array inside `registerCommands()`, and add a feature test asserting the console output.
- Add a driver capability: give it its own `Contracts\Supports*` interface extending `Driver`, degrade gracefully at the call site for drivers that do not implement it, and cover it with an `Http::fake` feature test per driver.
- Add a config key: place it in `config/converse.php` with a cascading comment block and assert the merged default in `tests/Feature/ConverseTest.php`.

## Anti-Patterns

- Adding unused files because a package might need them later.
- Mixing package names, namespaces, config keys, or publish tags.
- Changing dependencies without approval.
- Reaching for `spatie/laravel-package-tools` or another helper abstraction instead of the explicit provider methods this package ships.
