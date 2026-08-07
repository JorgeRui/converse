# Laravel Converse

This repository is `laravel/converse`, a first-party Laravel package that connects AI agents (via `laravel/ai`) to chat platforms — Slack, Telegram, and Discord — with Socialite-style extensible drivers. Keep it focused, idiomatic, and easy for Laravel developers to install, test, and maintain.

## Package Conventions

- Use Laravel-native package APIs and the existing service provider shape before adding abstractions.
- Package name is `laravel/converse`, namespace `Laravel\Converse`, config file `config/converse.php`, publish tags `converse-*`, env prefix per platform (`SLACK_*`, `TELEGRAM_*`, `DISCORD_*`, `CONVERSE_*`).
- Every class under `Laravel\Converse` declares `declare(strict_types=1)` and carries native parameter, return, and property types. Type coverage is gated at 100%.
- No unnecessary comments. Code is self-documenting; a comment states only a non-obvious constraint the code cannot show, and never spans more than one line. Docblocks carry type annotations (`@param`, `@return`, `@var`, `@method`) only — no prose descriptions. Laravel's cascading section banners in `config/` are the one exception.
- Never call `env()` outside `config/`. Read configuration through `config('converse.*')` after `mergeConfigFrom`.
- All package state lives in the configurable cache store (`ConversationStore`) — no migrations.
- Webhooks acknowledge fast; work happens in the queued `HandleInboundEvent` job.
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
- Workbench build: `composer build`
- Workbench server: `composer serve` (a Telegram demo bot is defined in `workbench/app/Providers/WorkbenchServiceProvider.php`; pair with `vendor/bin/testbench converse:poll demo`)

## Local Skills

- `package-scaffold`: adding package capabilities or wiring them through the service provider — commands, routes, config, publish tags, and workbench files.
- `package-testing`: writing or changing tests with Pest 5 and Orchestra Testbench.
- `package-compatibility`: reviewing code, dependencies, or CI against the PHP and Laravel support matrix.
- `package-release`: changelog, release notes, tags, and release workflows.
- `package-generate-skill`: updating the bundled Boost skill under `resources/boost/skills`.


MOST IMPORTANT THING - no need of unnecessary comments. Write self-documenting code; comment only to state a non-obvious constraint the code can't show. Never multi-linet. Docblocks carry type annotations (`@return`, `@param`, `@var`) only,