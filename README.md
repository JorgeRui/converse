<p align="center"><img src="/art/logo.svg" alt="Logo Laravel Package"></p>

<p align="center">
<a href="https://github.com/laravel/package-template/actions"><img src="https://github.com/laravel/package-template/workflows/tests/badge.svg" alt="Build Status"></a>
<a href="https://packagist.org/packages/laravel/package-template"><img src="https://img.shields.io/packagist/dt/laravel/package-template" alt="Total Downloads"></a>
<a href="https://packagist.org/packages/laravel/package-template"><img src="https://img.shields.io/packagist/v/laravel/package-template" alt="Latest Stable Version"></a>
<a href="https://packagist.org/packages/laravel/package-template"><img src="https://img.shields.io/packagist/l/laravel/package-template" alt="License"></a>
</p>

> This is a template repository for new Laravel packages. [Start a new repo with this](https://github.com/laravel/package-template/generate), clone it locally and search & replace the relevant things below:
>
> - `Laravel Package` with the package name (e.g. `Laravel Horizon`)
> - `laravel/package-template` references to the vendor name / GitHub url (e.g. `laravel/horizon`) (*)
> - `laravel-package` references to the publishing name (e.g. `horizon`) (*)
> - `Laravel\Package` references to the package namespace (e.g. `Laravel\Horizon`) (*)
> - `LaravelPackage` references to the short package name (e.g. `Horizon`) (*)
> - `LARAVEL_PACKAGE` references to the env variable names (e.g. `HORIZON`) (*)
>
> (*) Name cannot contain spaces.
>
> After replacing keywords, take the following steps:
>
> 1. Rename any `LaravelPackage` prefixes in `.php` file names in [`src`](./src) to the package name (e.g. `Horizon`)
> 2. Rename the bundled Boost skill directory [`resources/boost/skills/laravel-package`](./resources/boost/skills) to the publishing name
> 3. Remove things you don't need like migrations, routes, resources, the workbench app, etc
> 4. Fill the package short intro and keywords in the [composer.json](./composer.json) file
> 5. Set the same short intro and keywords in the GitHub repository sidebar and set the website url to the package docs
> 6. Fill out the package long introduction in the readme
> 7. Set the correct link to the docs in the readme
> 8. Replace the `art/logo.svg` with the new package logo
> 9. Replace the `public/favicon.png` with the new package favicon (optional)
> 10. Delete the `template-development` skill from [`.agents/skills`](./.agents/skills) and update [`AGENTS.md`](./AGENTS.md)
> 11. Remove this quote block from your readme
>
> All that's left for you is to start building your new package! 🛠

## Contributing

Thank you for considering contributing to LaravelPackage! The contribution guide can be found in the [Laravel documentation](https://laravel.com/docs/contributions).

## Code of Conduct

In order to ensure that the Laravel community is welcoming to all, please review and abide by the [Code of Conduct](https://laravel.com/docs/contributions#code-of-conduct).

## Security Vulnerabilities

Please review [our security policy](https://github.com/laravel/package-template/security/policy) on how to report security vulnerabilities.

## License

Laravel Package is open-sourced software licensed under the [MIT license](LICENSE.md).
