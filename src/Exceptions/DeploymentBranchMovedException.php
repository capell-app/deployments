<?php

declare(strict_types=1);

namespace Capell\Deployments\Exceptions;

use RuntimeException;
use Throwable;

/**
 * The branch head moved after its files were read, so a commit built from
 * that read would overwrite the newer change. Read again and retry.
 */
final class DeploymentBranchMovedException extends RuntimeException
{
    public static function forBranch(string $branch, ?Throwable $previous = null): self
    {
        return new self("Deployment branch [{$branch}] moved while the commit was being prepared.", previous: $previous);
    }
}
