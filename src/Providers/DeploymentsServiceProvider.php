<?php

declare(strict_types=1);

namespace Capell\Deployments\Providers;

use Capell\Admin\Enums\DashboardEnum;
use Capell\Admin\Facades\CapellAdmin;
use Capell\Core\Support\Packages\AbstractPackageServiceProvider;
use Capell\Deployments\Actions\PublishComposerRequirementAction;
use Capell\Deployments\Console\Commands\SeedDeploymentsScreenshotFixtureCommand;
use Capell\Deployments\Contracts\PublishesComposerChanges;
use Capell\Deployments\Data\ComposerPublicationOperationData;
use Capell\Deployments\Data\PublishComposerChangeResultData;
use Capell\Deployments\Filament\Pages\DeploymentConnectionPage;
use Capell\Deployments\Filament\Widgets\DeploymentConnectionFilamentWidget;
use Capell\Deployments\Models\DeploymentConnection;
use Capell\Deployments\Support\DeploymentPublishHookRegistry;
use Illuminate\Routing\Router;
use LogicException;
use Override;
use ReflectionProperty;
use Spatie\LaravelPackageTools\Package;

final class DeploymentsServiceProvider extends AbstractPackageServiceProvider
{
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
            ->hasMigration('2026_07_12_000001_create_deployment_publication_authorizations_table')
            ->hasMigration('2026_10_22_000001_add_check_evidence_version_to_deployment_publications');
    }

    #[Override]
    public function registeringPackage(): void
    {
        parent::registeringPackage();

        $this->app->singleton(DeploymentPublishHookRegistry::class);

        $this->app->bind(PublishesComposerChanges::class, fn (): object => new class implements PublishesComposerChanges
        {
            #[Override]
            public function publish(ComposerPublicationOperationData $operation): PublishComposerChangeResultData
            {
                $connections = DeploymentConnection::query()
                    ->where('is_active', true)
                    ->limit(2)
                    ->get();

                throw_if($connections->count() > 1, LogicException::class, 'Deployments cannot choose a Composer publishing repository because multiple active deployment connections exist. Publish with PublishComposerRequirementAction and an explicit DeploymentConnection.');

                $connection = $connections->firstOrFail();

                return PublishComposerRequirementAction::run($operation, $connection);
            }
        });

        if (config('capell-deployments.enabled', true) === true) {
            CapellAdmin::registerExtensionPage(self::$packageName, DeploymentConnectionPage::class);
            CapellAdmin::registerDashboardFilamentWidget(DeploymentConnectionFilamentWidget::class, DashboardEnum::SystemHealth);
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
