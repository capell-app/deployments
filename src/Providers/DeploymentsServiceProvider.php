<?php

declare(strict_types=1);

namespace Capell\Deployments\Providers;

use Capell\Admin\Enums\DashboardEnum;
use Capell\Admin\Facades\CapellAdmin;
use Capell\Core\Support\Packages\AbstractPackageServiceProvider;
use Capell\Deployments\Actions\PublishComposerRequirementAction;
use Capell\Deployments\Contracts\PublishesComposerChanges;
use Capell\Deployments\Data\ComposerPublicationOperationData;
use Capell\Deployments\Data\PublishComposerChangeResultData;
use Capell\Deployments\Filament\Pages\DeploymentConnectionPage;
use Capell\Deployments\Filament\Widgets\DeploymentConnectionFilamentWidget;
use Capell\Deployments\Models\DeploymentConnection;
use Capell\Deployments\Support\DeploymentMarketplaceComposerChangePublisher;
use Capell\Deployments\Support\DeploymentPublishHookRegistry;
use Capell\Marketplace\Contracts\MarketplaceComposerChangePublisher;
use LogicException;
use Spatie\LaravelPackageTools\Package;

final class DeploymentsServiceProvider extends AbstractPackageServiceProvider
{
    public static string $name = 'capell-deployments';

    public static string $packageName = 'capell-app/deployments';

    public function configurePackage(Package $package): void
    {
        $package
            ->name(self::$name)
            ->hasConfigFile()
            ->hasRoute('oauth')
            ->hasViews(self::$name)
            ->hasTranslations()
            ->hasMigration('2026_07_12_000001_create_deployment_publication_authorizations_table');
    }

    public function registeringPackage(): void
    {
        parent::registeringPackage();

        $this->app->singleton(DeploymentPublishHookRegistry::class);

        $this->app->scoped(DeploymentMarketplaceComposerChangePublisher::class);
        $this->app->tag(
            [DeploymentMarketplaceComposerChangePublisher::class],
            MarketplaceComposerChangePublisher::TAG,
        );

        $this->app->bind(PublishesComposerChanges::class, fn (): object => new class implements PublishesComposerChanges
        {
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
}
