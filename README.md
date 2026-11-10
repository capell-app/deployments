# Deployments

<!-- prettier-ignore-start -->

## What It Does

Deployments connects a GitHub, GitLab, or Bitbucket repository and publishes authorised Composer requirement changes through the selected repository policy.

- **Price and availability:** Check current availability and price on the [Capell Marketplace listing](https://capell.app/extensions/deployments).
- **Licence:** Check the licence terms on the [Capell Marketplace listing](https://capell.app/extensions/deployments).
- **Requires:** `PHP ^8.4`, `capell-app/admin ^1.0.66`, `capell-app/core ^1.0.75`, `capell-app/marketplace ^1.0`, `laravel/framework ^12.61.1|^13.12.0`, `lorisleiva/laravel-actions ^2.8`, `spatie/laravel-data ^4.5`, `spatie/laravel-package-tools ^1.14.1`.
- **Install:** `composer require capell-app/deployments`.

Operators connect and verify the repository, review publication history, and see connection health from the admin page and system health widget.

## Who It Is For

**For developers:** Provider adapters, OAuth state Actions, and typed publication data keep repository-specific behaviour behind a common contract.

**For teams:** Extension changes can follow a reviewed pull request, merge, or direct commit policy without requiring an operator to use the server shell.

## Quick Start

1. Install the package: `composer require capell-app/deployments`.
2. Open the package admin surface at `/admin/deployments/deployment-connection` and confirm Deployments is available.

## Configure

- **Configuration files:** `config/capell-deployments.php`.

## Limits And Pitfalls

- Install the required Capell packages at the versions in `composer.json`: `capell-app/admin ^1.0.66`, `capell-app/core ^1.0.75`, `capell-app/marketplace ^1.0`.
- Run migrations before opening package resources or public routes.
- Review middleware, throttling, signatures, and public-output safety in `routes/oauth.php` before exposing routes.

## Screens And Workflow

![Deployment connection page with a connected repository and recent publications](docs/screenshots/deployment-connection-page.png)

![Deployment connection page with a repository connected](docs/screenshots/deployment-connected-repository.png)

- Deployment connection page with a connected repository and recent publications (admin).
- Deployment connection page with a repository connected (admin).
- Deployment publication history (admin).
- Deployment connection dashboard widget (admin).
- Deployment connection page with a connected repository, recent publications, and admin sidebar menu open (admin).

## Install Impact

- Required packages: `capell-app/admin`, `capell-app/core`, `capell-app/marketplace`.
- Admin navigation: declares `admin-page: DeploymentsAdminPageContribution`; each Filament page or resource controls its own navigation visibility.
- Admin/editor extensions: `dashboard-widget: DeploymentsDashboardFilamentWidgetContribution`.
- Permissions: `View:DeploymentConnectionPage`, `Manage:DeploymentConnectionPage`.
- Public routes: loads `routes/oauth.php`; registers `DeploymentsRoutesContribution`.
- Database changes: package migrations are declared.
- Config: `config/capell-deployments.php`.
- Settings: no package settings declared.
- Queues or schedules: queue jobs `RefreshDeploymentPublicationStatusJob`.
- Cache tags: none declared.
- Commands: console command classes detected: `SeedDeploymentsScreenshotFixtureCommand`.

## Troubleshooting

| Symptom | Likely cause | Check | Fix |
| --- | --- | --- | --- |
| Package surface is missing after install | Provider or manifest is not loaded | Confirm `capell.json`, package `composer.json`, and provider registration | Reinstall the package, refresh Composer autoload, and clear host caches |
| Admin screen or command fails on missing table | Package migrations have not run | Check the tables listed in `Data Model` | Run host migrations and rerun the focused package test |
| Route returns unexpected output | Route cache, middleware, or signed URL setup does not match the package route file | Check the route files listed in `Technical Shape` | Clear route cache and verify middleware before exposing public routes |
| Background work does not run | Queue worker or declared schedule is not active | Check the jobs and scheduled commands listed in `Technical Shape` | Start the queue worker or host scheduler, then run the focused command or package test |

## Upgrading

No manual steps between minor versions.

Read [CHANGELOG.md](CHANGELOG.md) before upgrading.

## Next Steps

- [Package docs](docs/README.md)
- [Overview](docs/overview.md)
- [Worked extension examples](docs/extension-contracts.md)
- [Admin guide](docs/admin-guide.md)
- Configuration files: [`config/capell-deployments.php`](config/capell-deployments.php).
- [Troubleshooting](#troubleshooting)
- [Developer reference](docs/reference.md)
- [Marketplace assets](docs/assets/marketplace/)
- [Capell content language plan](../../docs/CONTENT_LANGUAGE_PLAN.md)
- [Capell documentation design system](../../docs/DESIGN_SYSTEM.md)
- [Capell and package ERD notes](../../docs/erd/capell-and-package-erds.md)

<!-- prettier-ignore-end -->
