---
name: package-scaffold
description: "Use this skill when adding Laravel package capabilities or wiring them through the service provider: commands, migrations, routes, config merges, views, translations, assets, middleware, publish tags, workbench files, or console-only behavior."
license: MIT
metadata:
  author: laravel
---

# Package Scaffold

## Primary Goal

Add package features in the right place and wire them through the service provider using explicit Laravel APIs, keeping package names, namespaces, config keys, and publish tags consistent.

## Workflow

1. Inspect the existing package structure, the current service provider, and the README setup notes before creating files.
2. Identify whether the request touches commands, migrations, routes, config, views, translations, assets, middleware, tests, documentation, compatibility, or the release flow.
3. Create the capability files under Laravel-native package paths and use the configured package names, namespaces, publish tags, URLs, and badges consistently.
4. Wire the capability through the service provider using the patterns in *Provider wiring* below.
5. Use `package-testing` for coverage, update the README when user-facing behavior changes, use `package-compatibility` for matrix-sensitive changes, and use `package-release` for release tasks.
6. Add only the files needed for the requested capability and validate with the narrowest relevant command before broader checks.

## Provider Wiring

1. Keep the `register()` / `boot()` split intact: container bindings and `mergeConfigFrom` in `register()`, resource loading and publishing in `boot()`.
2. Keep the `registerRoutes()`, `registerResources()`, `registerPublishing()`, and `registerCommands()` methods as the seams for new wiring rather than inlining everything into `boot()`.
3. Load resources with Laravel-native APIs: `loadRoutesFrom`, `loadViewsFrom`, `loadTranslationsFrom`, `publishesMigrations`.
4. Guard console-only publishing and command registration with an early `runningInConsole()` return before calling `publishes`, `publishesMigrations`, or `commands`.
5. Name publish tags with the `laravel-package-*` convention so consumers can target individual resource groups, and keep `laravel-assets` on the asset group so `php artisan vendor:publish --tag=laravel-assets` picks the package up.
6. Route the dashboard through the `laravel-package.domain`, `laravel-package.middleware`, and `laravel-package.path` config values instead of hard-coded values.
7. Attach route-specific middleware in `routes/web.php` with `->middleware(...)`. Package controllers extend `Illuminate\Routing\Controller`, which already declares a non-static `middleware()` method, so they can implement neither `HasMiddleware` nor the removed constructor-based `$this->middleware()` API.
8. Register new package service providers in `testbench.yaml` under `providers`. Testbench does not auto-discover the package under development, so a provider that is missing there will silently publish nothing in the workbench.
9. Add tests for the observable provider behavior: merged config, loaded routes, publish tags, or command registration.

Provider wiring anti-patterns:

- Loading host app state too early during provider registration.
- Calling `env()` outside config files; use config values after `mergeConfigFrom` instead.
- Registering web-only concerns unconditionally when the package can run in console contexts.
- Reintroducing string controller references or route group `namespace` keys; use `[Controller::class, 'method']`.

## Frontend Assets

1. Front-end sources live in `resources/js` and `resources/css`; the Vite build writes to `public/build`, which is git-ignored.
2. The dashboard view loads assets with `@vite('resources/js/app.js', 'vendor/laravel-package/build')`, which resolves against the published `public/vendor/laravel-package` directory.
3. Run `npm run build` before `composer build` or `composer serve` when the dashboard needs real assets, and see `package-release` for shipping built assets in a tag.
4. Tailwind is v4 and CSS-first: register template paths with `@source` directives in `resources/css/app.css` rather than a `tailwind.config.js`.

## References

- `src/LaravelPackageServiceProvider.php`
- `src/Http/Controllers/`, `src/Http/Middleware/`, `src/Console/`
- `config/laravel-package.php`
- `routes/web.php`
- `resources/views/`, `resources/js/`, `resources/css/`
- `lang/en/`
- `database/migrations/`, `database/factories/`
- `workbench/`
- `tests/Feature/` and `tests/Unit/`

## Examples

- Add an Artisan command: create the class under `src/Console`, register it in the `commands` array inside `registerCommands()`, and add a feature test asserting the console output.
- Add a publishable migration: place it in `database/migrations`, wire it through `publishesMigrations` with the `laravel-package-migrations` tag, and assert the tag is registered.
- Add a dashboard route: register it in `routes/web.php` before the catch-all route, since the catch-all matches `/{view?}` with `(.*)`.

## Anti-Patterns

- Adding unused files because a package might need them later.
- Mixing package names, namespaces, config keys, or publish tags.
- Changing dependencies without approval.
- Reaching for `spatie/laravel-package-tools` or another helper abstraction instead of the explicit provider methods this template ships.
