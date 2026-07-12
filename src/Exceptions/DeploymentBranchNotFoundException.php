<?php

declare(strict_types=1);

namespace Capell\Deployments\Exceptions;

use RuntimeException;

final class DeploymentBranchNotFoundException extends RuntimeException
{
    public static function forBranch(string $branch): self
    {
        return new self("Deployment branch [{$branch}] was not found.");
    }
}
