<?php

declare(strict_types=1);

namespace Capell\Deployments\Services\GitProvider;

use Capell\Deployments\Models\DeploymentConnection;

interface VerifiesDeploymentRepositoryIdentity
{
    /** The immutable provider identifier at the configured coordinate, if verified. */
    public function repositoryIdentity(DeploymentConnection $connection): ?string;
}
