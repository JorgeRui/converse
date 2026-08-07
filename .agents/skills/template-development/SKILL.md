---
name: template-development
description: "Use this skill when changing this package template repository itself: placeholder tokens, starter defaults, root guidance, local skills, or scaffold-wide conventions. Do not use for ordinary package feature work after the template has been copied and renamed."
license: MIT
metadata:
  author: laravel
---

# Template Development

## Primary Goal

Evolve the template without making it less useful for the next package that starts from it.

## Workflow

1. Preserve the placeholder tokens exactly as the README documents them, so a search & replace still configures a new package in one pass:
   - `Laravel Package` — the human-readable package name
   - `laravel/package-template` — the vendor and repository name
   - `laravel-package` — the publishing name, config file, route prefix, view namespace, and publish tag prefix
   - `Laravel\Package` — the PHP namespace
   - `LaravelPackage` — the short class-name prefix
   - `LARAVEL_PACKAGE` — the environment variable prefix
2. Never introduce a *new* spelling of the package name that is not one of those tokens. If a new form is unavoidable, add it to the README list in the same change.
3. Keep the starter scaffolding minimal: one command, one controller, one middleware, one config file, one migration, one factory, one lang file, one view. Anything a package would delete is scaffolding the template should not ship.
4. Keep the three guidance surfaces in sync when capabilities change: `AGENTS.md`, the local skills under `.agents/skills`, and `README.md`.
5. Run `composer test` after changing template code, and confirm the README's checklist still describes the files that exist.

## Placeholder Checklist

After any structural change, verify the tokens still resolve cleanly:

```bash
grep -ril 'laravel-package\|LaravelPackage\|Laravel\\Package\|LARAVEL_PACKAGE' \
  --exclude-dir=vendor --exclude-dir=node_modules --exclude-dir=.git .
```

Every hit should be replaceable by the README's search & replace list without breaking the file.

## References

- `README.md` (the search & replace contract)
- `AGENTS.md`
- `.agents/skills/`
- `composer.json`
- `.gitattributes` (dev-only paths must be `export-ignore`d)

## Anti-Patterns

- Adding a dependency the average package would not use.
- Adding files that most packages would immediately delete.
- Introducing package-name spellings outside the documented token list.
- Letting `AGENTS.md`, the skills, and the README describe different structures.
