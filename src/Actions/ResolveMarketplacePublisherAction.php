<?php

declare(strict_types=1);

namespace Capell\Deployments\Actions;

use Capell\Deployments\Models\DeploymentConnection;
use Capell\Deployments\Support\DeploymentsMarketplaceComposerChangePublisher;
use Illuminate\Database\QueryException;
use Lorisleiva\Actions\Concerns\AsFake;
use Lorisleiva\Actions\Concerns\AsObject;

/**
 * Offers the Marketplace publisher only while exactly one deployment
 * connection is active, so Marketplace reports deploy-time installs as
 * automated only when a publish could actually happen. With no connection,
 * several connections or no migrated table, Marketplace keeps showing the
 * Composer command.
 *
 * @method static DeploymentsMarketplaceComposerChangePublisher|null run()
 */
final class ResolveMarketplacePublisherAction
{
    use AsFake;
    use AsObject;

    public function handle(): ?DeploymentsMarketplaceComposerChangePublisher
    {
        try {
            $activeConnections = DeploymentConnection::query()->where('is_active', true)->count();
        } catch (QueryException) {
            return null;
        }

        return $activeConnections === 1 ? new DeploymentsMarketplaceComposerChangePublisher : null;
    }
}
