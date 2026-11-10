<?php

declare(strict_types=1);

namespace Capell\Deployments\Providers;

use Capell\Core\Support\Migration\MigrationRootRegistry;
use Illuminate\Support\ServiceProvider;
use Override;

final class MigrationMetadataServiceProvider extends ServiceProvider
{
    #[Override]
    public function register(): void
    {

        $this->callAfterResolving(MigrationRootRegistry::class, static function (MigrationRootRegistry $registry): void {
            $registry->register('capell-app/deployments', __DIR__ . '/../../database/migrations', [
                '2026_05_10_190845_01_create_deployment_connections_table' => 'deployment_connections',
                '2026_06_07_090000_02_create_deployment_publications_table' => 'deployment_publications',
                '2026_07_12_000001_create_deployment_publication_authorizations_table' => 'deployment_publication_authorizations',
            ]);
        });
    }
}
