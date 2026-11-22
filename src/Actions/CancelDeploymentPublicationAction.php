<?php

declare(strict_types=1);

namespace Capell\Deployments\Actions;

use Capell\Deployments\Models\DeploymentConnection;
use Capell\Deployments\Models\DeploymentPublication;
use Capell\Deployments\Services\GitProvider\GitProviderFactory;
use LogicException;
use Lorisleiva\Actions\Concerns\AsFake;
use Lorisleiva\Actions\Concerns\AsObject;

/**
 * @method static DeploymentPublication run(DeploymentPublication $publication, DeploymentConnection $connection)
 */
final class CancelDeploymentPublicationAction
{
    use AsFake;
    use AsObject;

    public function __construct(private readonly GitProviderFactory $factory) {}

    public function handle(DeploymentPublication $publication, DeploymentConnection $connection): DeploymentPublication
    {
        throw_if($publication->deployment_connection_id !== $connection->id, LogicException::class, 'Deployment publication does not belong to the selected deployment connection.');

        throw_if($publication->pull_request_id === null, LogicException::class, 'Only pull-request deployment publications can be cancelled.');

        if ($publication->dry_run
            || in_array($publication->status, ['cancelled', 'dry_run'], true)
            || ($publication->status === 'success' && ! $publication->hasUnverifiedSuccess())) {
            return $publication;
        }

        $this->factory->for($connection)->closePullRequest($connection, $publication->pull_request_id);

        $publication->forceFill([
            'status' => 'cancelled',
            'status_checked_at' => now(),
        ])->save();

        ReportDeploymentPublicationToMarketplaceAction::run($publication);

        return $publication->refresh();
    }
}
