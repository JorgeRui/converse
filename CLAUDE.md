# Laravel Converse

This repository is `laravel/converse`, a first-party Laravel package for building chat bots on Slack, Telegram, and WhatsApp, with Socialite-style extensible drivers and optional `laravel/ai` agent support. Keep it focused, idiomatic, and easy for Laravel developers to install, test, and maintain.

## Package Conventions

- Use Laravel-native package APIs and the existing service provider shape before adding abstractions.
- Package name is `laravel/converse`, namespace `Laravel\Converse`, config file `config/converse.php`, publish tags `converse-*`, env prefix per platform (`SLACK_*`, `TELEGRAM_*`, `WHATSAPP_*`, `CONVERSE_*`).
- Every class under `Laravel\Converse` declares `declare(strict_types=1)` and carries native parameter, return, and property types. Type coverage is gated at 100%.
- No unnecessary comments. Code is self-documenting; a comment states only a non-obvious constraint the code cannot show, and never spans more than one line. Docblocks carry type annotations (`@param`, `@return`, `@var`, `@method`) only — no prose descriptions. Laravel's cascading section banners in `config/` are the one exception.
- Never call `env()` outside `config/`. Read configuration through `config('converse.*')` after `mergeConfigFrom`.
- Durable state (threads, the full message transcript, subscriptions, thread meta, agent-conversation pointers) lives in the database via migrations the user publishes with the `converse-migrations` tag; the package never loads or runs them itself. The cache holds coordination and expiring values: locks, dedupe markers, scheduling flags, the steer flag, action callbacks, approvals, and the Telegram listener offset.
- An agent conversation is linked to its Converse thread only through `agent_conversation_id`; the initial Laravel AI participant is opaque and continuations use that pointer.
- Webhooks acknowledge fast; work happens in the queued `HandleInboundEvent` job. Nothing inbound is discarded: a message arriving for a busy bot and thread is collected into the next turn, the newest message drives it, the ones it superseded reach the handler through `$message->skipped`, and in-flight agent runs are steered.
- Add only the files and dependencies needed for the behavior being implemented.
- Keep tests focused on observable behavior through public APIs, service provider wiring, commands, routes, and published resources.

## Support Matrix

PHP `^8.4`, Laravel `^13.0`, Testbench `^11.0`. CI additionally runs PHP 8.5 and both `prefer-lowest` and `prefer-stable` dependency lanes.

## Quick Commands

- Full validation: `composer test`
- Lint check: `composer test:lint` (fix with `composer lint`)
- Static analysis: `composer test:types`
- Type coverage: `composer test:type-coverage`
- Pest tests: `composer test:unit`
- Workbench build: `composer build`
- Workbench server: `composer serve` (the demo bot is registered in `workbench/routes/bot.php`; pair Telegram with `vendor/bin/testbench converse:listen demo`)

## Local Skills

- `package-testing`: writing or changing tests with Pest 5 and Orchestra Testbench.


MOST IMPORTANT THING - no need of unnecessary comments. Write self-documenting code; comment only to state a non-obvious constraint the code can't show. Never multi-linet. Docblocks carry type annotations (`@return`, `@param`, `@var`) only,
