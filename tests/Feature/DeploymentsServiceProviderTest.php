<?php

declare(strict_types=1);

use Capell\Admin\Enums\DashboardEnum;
use Capell\Admin\Facades\CapellAdmin;
use Capell\Core\Facades\CapellCore;
use Capell\Deployments\Contracts\PublishesComposerChanges;
use Capell\Deployments\Filament\Pages\DeploymentConnectionPage;
use Capell\Deployments\Filament\Widgets\DeploymentConnectionFilamentWidget;
use Capell\Deployments\Providers\DeploymentsServiceProvider;
use Capell\Deployments\Support\DeploymentMarketplaceComposerChangePublisher;
use Capell\Marketplace\Contracts\MarketplaceComposerChangePublisher;
use Illuminate\Support\Facades\Route;

it('registers the deployments package metadata', function (): void {
    expect(CapellCore::hasPackage(DeploymentsServiceProvider::$packageName))->toBeTrue()
        ->and(CapellCore::getPackage(DeploymentsServiceProvider::$packageName)->serviceProviderClass)
        ->toBe(DeploymentsServiceProvider::class);
});

it('registers the deployment connections admin page', function (): void {
    expect(CapellAdmin::getAdminSurfaceRegistry()->pages())->toContain(DeploymentConnectionPage::class)
        ->and(CapellAdmin::getDashboardFilamentWidgets(DashboardEnum::SystemHealth))->toContain(DeploymentConnectionFilamentWidget::class)
        ->and(DeploymentConnectionPage::getNavigationLabel())->toBe('Deployment Repository')
        ->and(app()->bound(PublishesComposerChanges::class))->toBeTrue();
});

it('contributes an Octane-safe marketplace composer publisher', function (): void {
    $publishers = collect(app()->tagged(MarketplaceComposerChangePublisher::TAG));
    $publisher = $publishers->first();

    expect($publishers)->toHaveCount(1)
        ->and($publisher)->toBeInstanceOf(DeploymentMarketplaceComposerChangePublisher::class)
        ->and(resolve(DeploymentMarketplaceComposerChangePublisher::class))->toBe($publisher);

    app()->forgetScopedInstances();

    expect(resolve(DeploymentMarketplaceComposerChangePublisher::class))->not->toBe($publisher);
});

it('registers authenticated oauth callback routes', function (): void {
    foreach ([
        'capell-deployments.oauth.github',
        'capell-deployments.oauth.gitlab',
        'capell-deployments.oauth.bitbucket',
    ] as $routeName) {
        $route = Route::getRoutes()->getByName($routeName);

        expect($route)->not->toBeNull()
            ->and($route?->gatherMiddleware())->toContain('web', 'auth');
    }
});
