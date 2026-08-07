---
name: laravel-package
description: >
  Install, configure, and apply the Laravel Package package in Laravel applications.
license: MIT
metadata:
  author: laravel
---

# Laravel Package

Use this skill when a Laravel application needs to integrate the `laravel/package-template` package.

## Primary Goal

- apply the package's public API in the smallest correct way

## Workflow

### 1. Install and publish

```bash
composer require laravel/package-template
php artisan laravel-package:install
```

Publish only what the application needs to customize:

```bash
php artisan vendor:publish --tag=laravel-package-config
php artisan vendor:publish --tag=laravel-package-migrations
php artisan vendor:publish --tag=laravel-package-views
php artisan vendor:publish --tag=laravel-package-lang
php artisan vendor:publish --tag=laravel-package-assets
```

The asset group is also tagged `laravel-assets`, so `php artisan vendor:publish --tag=laravel-assets` republishes it alongside other Laravel packages after an upgrade.

### 2. Configure

`config/laravel-package.php` exposes three keys, each backed by an environment variable:

- `domain` (`LARAVEL_PACKAGE_DOMAIN`) — subdomain for the dashboard, `null` to use the app domain
- `path` (`LARAVEL_PACKAGE_PATH`) — URI prefix for the dashboard, defaults to `laravel-package`
- `middleware` — middleware applied to every package route, defaults to `['web']`

### 3. Authorize dashboard access

The dashboard is only reachable in the `local` environment until the application defines a gate callback. Register one in `AppServiceProvider::boot()`:

```php
use Illuminate\Http\Request;
use Laravel\Package\LaravelPackage;

LaravelPackage::auth(fn (Request $request): bool => $request->user()?->isAdmin() ?? false);
```

Requests that fail the callback receive a `403` response.

## References

- `config/laravel-package.php` — published configuration
- `Laravel\Package\LaravelPackage` — the `auth()` and `check()` entry points

## Examples

- Move the dashboard to `/ops/laravel-package` by setting `LARAVEL_PACKAGE_PATH=ops/laravel-package`.
- Restrict the dashboard to authenticated admins by registering a `LaravelPackage::auth()` callback and adding `'auth'` to the `middleware` config array.

## Anti-patterns

- do not document package internals here; keep the skill focused on adoption in Laravel apps
- do not leave the dashboard on its environment-only default in production
