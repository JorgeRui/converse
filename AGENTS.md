# Laravel Package

This repository is a first-party Laravel package. Keep it focused, idiomatic, and easy for Laravel developers to install, test, and maintain.

## Package Conventions

- Use Laravel-native package APIs and the existing service provider shape before adding abstractions.
- Keep package names, namespaces, Composer metadata, config keys, publish tags, and documentation aligned with `laravel/package-template`.
- Every class under `Laravel\Package` declares `declare(strict_types=1)` and carries native parameter, return, and property types. Type coverage is gated at 100%.
- Never call `env()` outside `config/`. Read configuration through `config('laravel-package.*')` after `mergeConfigFrom`.
- Add only the files and dependencies needed for the behavior being implemented.
- Keep tests focused on observable behavior through public APIs, service provider wiring, commands, routes, and published resources.

## Support Matrix

PHP `^8.4`, Laravel `^13.0`, Testbench `^11.0`. CI additionally runs PHP 8.5 and both `prefer-lowest` and `prefer-stable` dependency lanes.

## Quick Commands

- Full validation: `composer test`
- Static analysis: `composer analyse`
- Formatting check: `composer lint:check` (fix with `composer lint`)
- Type coverage: `composer test:types`
- Pest tests: `composer test:unit`
- Front-end build: `npm run build`
- Workbench build: `composer build`
- Workbench server: `composer serve`

## Local Skills

- `package-scaffold`: adding package capabilities or wiring them through the service provider — commands, migrations, routes, config, views, translations, assets, middleware, publish tags, and workbench files.
- `package-testing`: writing or changing tests with Pest 5 and Orchestra Testbench.
- `package-compatibility`: reviewing code, dependencies, or CI against the PHP and Laravel support matrix.
- `package-release`: changelog, release notes, tags, built assets, and release workflows.
- `package-generate-skill`: updating the bundled Boost skill under `resources/boost/skills`.
- `template-development`: changing this template repository itself — placeholders, starter defaults, and scaffold-wide conventions. Delete this skill once the template has been copied into a real package.
