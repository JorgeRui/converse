---
name: package-generate-skill
description: "Use this skill when creating or updating the bundled Laravel Boost skill under resources/boost/skills from the package implementation and documentation. Trigger after public APIs, commands, config, routes, views, publish tags, README content, or examples change."
license: MIT
metadata:
  author: laravel
---

# Package Generate Skill

## Primary Goal

Keep the package's bundled Boost skill accurate, concise, and focused on helping Laravel applications adopt the package.

## Workflow

1. Inspect the package implementation before editing the Boost skill: service provider, public classes, commands, config, routes, migrations, events, views, publish tags, and tests.
2. Inspect package documentation: `README.md`, contributing docs, examples, and changelog entries that describe user-facing behavior.
3. Identify the public integration surface only. Include install, configure, publish, command, route, helper, middleware, event, and testing guidance only when the package actually exposes it.
4. Update `resources/boost/skills/*/SKILL.md` with practical adoption steps, references, examples, and anti-patterns for Laravel app developers using the package.
5. Preserve the front matter and the section structure: description, primary goal, workflow, references, examples, and anti-patterns.
6. Validate that the skill does not describe internals as public API and does not document features that are not implemented.

## Writing Rules

- Write for consumers installing the package in a Laravel application, not for maintainers changing package internals.
- Prefer short, task-oriented steps over broad explanations.
- Keep examples runnable and aligned with the documented config keys, commands, and publish tags.
- Rename the skill directory and the `name` front matter field to match the package when the template placeholders are replaced.
- Keep the skill small enough for an agent to load and apply quickly.

## References

- `resources/boost/skills/`
- `src/LaravelPackageServiceProvider.php`
- `src/Console/`
- `config/laravel-package.php`
- `routes/web.php`
- `README.md`

## Anti-Patterns

- Regenerating the Boost skill from documentation alone without checking the implementation.
- Documenting private classes, test helpers, or workbench-only routes as consumer API.
- Adding speculative examples for features the package does not provide.
- Leaving template placeholders in a shipped skill.
