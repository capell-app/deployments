<?php

declare(strict_types=1);

namespace Capell\Deployments\Actions;

use Capell\Deployments\Models\DeploymentConnection;
use Capell\Deployments\Models\DeploymentPublication;
use Capell\Deployments\Services\GitProvider\GitProviderFactory;
use Lorisleiva\Actions\Concerns\AsFake;
use Lorisleiva\Actions\Concerns\AsObject;

/**
 * @method static DeploymentPublication run(DeploymentPublication $publication, DeploymentConnection $connection)
 */
final class RefreshDeploymentPublicationStatusAction
{
    use AsFake;
    use AsObject;

    public function __construct(private readonly GitProviderFactory $factory) {}

    public function handle(DeploymentPublication $publication, DeploymentConnection $connection): DeploymentPublication
    {
        $commitSha = $publication->commit_sha;
        if ($commitSha === null || ! $publication->needsEvidenceRefresh()) {
            return $publication;
        }

        $status = $this->factory->for($connection)->getDeployStatus($connection, $commitSha);

        $publication->forceFill([
            'status' => $status,
            'status_checked_at' => now(),
            'check_evidence_version' => DeploymentPublication::CHECK_EVIDENCE_VERSION,
        ])->save();

        return $publication->refresh();
    }
}
