<?php

declare(strict_types=1);

namespace Capell\Deployments\Providers;

use Capell\Admin\Enums\DashboardEnum;
use Capell\Admin\Facades\CapellAdmin;
use Capell\Core\Enums\Install\InstallMode;
use Capell\Core\Support\Packages\AbstractPackageServiceProvider;
use Capell\Core\Support\Packages\RouteGroupIsolation;
use Capell\Deployments\Actions\ResolveMarketplacePublisherAction;
use Capell\Deployments\Actions\ResolveMarketplaceRemovalAuthorizerAction;
use Capell\Deployments\Console\Commands\SeedDeploymentsScreenshotFixtureCommand;
use Capell\Deployments\Console\Commands\SyncMarketplaceAwaitedPublicationsCommand;
use Capell\Deployments\Contracts\PublishesComposerChanges;
use Capell\Deployments\Filament\Pages\DeploymentConnectionPage;
use Capell\Deployments\Filament\Widgets\DeploymentConnectionFilamentWidget;
use Capell\Deployments\Http\Middleware\EnsureDeploymentsIsOn;
use Capell\Deployments\Support\DeploymentPublishHookRegistry;
use Capell\Deployments\Support\DeploymentsComposerChangePublisher;
use Capell\Deployments\Support\DeploymentsMarketplaceComposerChangePublisher;
use Capell\Deployments\Support\DeploymentsMarketplaceComposerRemovalAuthorizer;
use Capell\Marketplace\Contracts\MarketplaceComposerChangePublisher;
use Capell\Marketplace\Contracts\MarketplaceComposerRemovalAuthorizer;
use Illuminate\Console\Scheduling\Schedule;
use Illuminate\Contracts\Auth\Authenticatable;
use Illuminate\Routing\Router;
use Illuminate\Support\Facades\Gate;
use Override;
use Spatie\LaravelPackageTools\Package;

final class DeploymentsServiceProvider extends AbstractPackageServiceProvider
{
    public const string MARKETPLACE_PUBLISHER = 'capell-deployments.marketplace-composer-change-publisher';

    public const string MARKETPLACE_REMOVAL_AUTHORIZER = 'capell-deployments.marketplace-composer-removal-authorizer';

    public static string $name = 'capell-deployments';

    public static string $packageName = 'capell-app/deployments';

    #[Override]
    public function configurePackage(Package $package): void
    {
        $package
            ->name(self::$name)
            ->hasConfigFile()
            ->hasViews(self::$name)
            ->hasTranslations()
            ->hasCommand(SeedDeploymentsScreenshotFixtureCommand::class)
            ->hasCommand(SyncMarketplaceAwaitedPublicationsCommand::class)
            ->hasMigration('2026_07_12_000001_create_deployment_publication_authorizations_table')
            ->hasMigration('2026_10_22_000001_add_check_evidence_version_to_deployment_publications')
            ->hasMigration('2026_11_21_000001_add_marketplace_install_attempt_to_deployment_publications')
            ->hasMigration('2026_12_06_000001_shorten_prefixed_deployments_index_names')
            ->hasMigration('2026_12_30_000001_open_pull_requests_by_default_in_deployments');
    }

    #[Override]
    public function registeringPackage(): void
    {
        parent::registeringPackage();

        $this->app->singleton(DeploymentPublishHookRegistry::class);

        $this->app->bind(PublishesComposerChanges::class, DeploymentsComposerChangePublisher::class);
    }

    #[Override]
    public function packageBooted(): void
    {
        if (EnsureDeploymentsIsOn::routesAreBeingSaved()) {
            EnsureDeploymentsIsOn::guard($this->app->make(Router::class), $this->loadRoutes(...));
        }
    }

    #[Override]
    protected function bootInstalledRuntime(): void
    {
        $this->registerRoutes();

        // Not in the register phase: while Deployments is off, Marketplace must not publish through a connection it left behind.
        if (config('capell-deployments.enabled', true) === true) {
            // Resolved on every lookup: Marketplace sees a publisher only while
            // exactly one deployment connection is active.
            $this->app->bind(self::MARKETPLACE_PUBLISHER, static fn (): ?DeploymentsMarketplaceComposerChangePublisher => ResolveMarketplacePublisherAction::run());
            $this->app->tag([self::MARKETPLACE_PUBLISHER], MarketplaceComposerChangePublisher::TAG);
            // Same rule for taking a requirement back out after an uninstall.
            $this->app->bind(self::MARKETPLACE_REMOVAL_AUTHORIZER, static fn (): ?DeploymentsMarketplaceComposerRemovalAuthorizer => ResolveMarketplaceRemovalAuthorizerAction::run());
            $this->app->tag([self::MARKETPLACE_REMOVAL_AUTHORIZER], MarketplaceComposerRemovalAuthorizer::TAG);
            CapellAdmin::registerExtensionPage(self::$packageName, DeploymentConnectionPage::class);
            CapellAdmin::registerDashboardFilamentWidget(DeploymentConnectionFilamentWidget::class, DashboardEnum::SystemHealth);

            // A Marketplace install waiting for a publication fails as soon as
            // the publication cannot deploy, not when the wait window expires.
            $this->callAfterResolving(Schedule::class, static function (Schedule $schedule): void {
                $schedule->command('capell:deployments:sync-marketplace-publications')
                    ->everyFiveMinutes()
                    ->withoutOverlapping()
                    ->onOneServer();
            });
        }
    }

    private function registerRoutes(): void
    {
        // The routes ask the Gate for this permission. In an application's own panel Capell's roles answer it; in Capell's
        // own admin the role records have answered before this is asked.
        Gate::define('Manage:DeploymentConnectionPage', static fn (Authenticatable $user): bool => InstallMode::isEmbedded() && DeploymentConnectionPage::canManageConnections());

        // `route:cache` has already been given them by packageBooted(), whether or not the extension is on.
        if (! EnsureDeploymentsIsOn::routesAreBeingSaved()) {
            RouteGroupIsolation::run($this->app->make(Router::class), $this->loadRoutes(...));
        }
    }

    private function loadRoutes(): void
    {
        $this->loadRoutesFrom(__DIR__ . '/../../routes/oauth.php');
    }
}
