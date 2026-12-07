<?php

declare(strict_types=1);

namespace Capell\Deployments\Providers;

use Capell\Admin\Enums\DashboardEnum;
use Capell\Admin\Facades\CapellAdmin;
use Capell\Core\Support\Packages\AbstractPackageServiceProvider;
use Capell\Deployments\Actions\ResolveMarketplacePublisherAction;
use Capell\Deployments\Actions\ResolveMarketplaceRemovalAuthorizerAction;
use Capell\Deployments\Console\Commands\SeedDeploymentsScreenshotFixtureCommand;
use Capell\Deployments\Console\Commands\SyncMarketplaceAwaitedPublicationsCommand;
use Capell\Deployments\Contracts\PublishesComposerChanges;
use Capell\Deployments\Filament\Pages\DeploymentConnectionPage;
use Capell\Deployments\Filament\Widgets\DeploymentConnectionFilamentWidget;
use Capell\Deployments\Support\DeploymentPublishHookRegistry;
use Capell\Deployments\Support\DeploymentsComposerChangePublisher;
use Capell\Deployments\Support\DeploymentsMarketplaceComposerChangePublisher;
use Capell\Deployments\Support\DeploymentsMarketplaceComposerRemovalAuthorizer;
use Capell\Marketplace\Contracts\MarketplaceComposerChangePublisher;
use Capell\Marketplace\Contracts\MarketplaceComposerRemovalAuthorizer;
use Illuminate\Console\Scheduling\Schedule;
use Illuminate\Routing\Router;
use Override;
use ReflectionProperty;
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
            ->hasRoute('oauth')
            ->hasViews(self::$name)
            ->hasTranslations()
            ->hasCommand(SeedDeploymentsScreenshotFixtureCommand::class)
            ->hasCommand(SyncMarketplaceAwaitedPublicationsCommand::class)
            ->hasMigration('2026_07_12_000001_create_deployment_publication_authorizations_table')
            ->hasMigration('2026_10_22_000001_add_check_evidence_version_to_deployment_publications')
            ->hasMigration('2026_11_21_000001_add_marketplace_install_attempt_to_deployment_publications')
            ->hasMigration('2026_12_06_000001_shorten_prefixed_deployments_index_names');
    }

    #[Override]
    public function registeringPackage(): void
    {
        parent::registeringPackage();

        $this->app->singleton(DeploymentPublishHookRegistry::class);

        $this->app->bind(PublishesComposerChanges::class, DeploymentsComposerChangePublisher::class);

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

    #[Override]
    protected function bootPackageRoutes(): self
    {
        if (! $this->isPackageInstalled()) {
            $this->registerRoutes();
        }

        return $this;
    }

    #[Override]
    protected function bootInstalledRuntime(): void
    {
        $this->registerRoutes();
    }

    private function registerRoutes(): void
    {
        $router = $this->app->make(Router::class);
        $groups = new ReflectionProperty(Router::class, 'groupStack');
        $previous = $groups->getValue($router);
        $groups->setValue($router, []);
        try {
            $this->loadRoutesFrom(__DIR__ . '/../../routes/oauth.php');
        } finally {
            $groups->setValue($router, $previous);
        }
    }
}
