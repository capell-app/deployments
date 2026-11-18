<?php

declare(strict_types=1);

namespace Capell\Deployments\Exceptions;

use RuntimeException;
use Throwable;

final class DeploymentConnectionNeedsReconnectException extends RuntimeException
{
    public function __construct(?Throwable $previous = null)
    {
        parent::__construct((string) __('capell-deployments::plugins.deployment_connection.needs_reconnect'), 0, $previous);
    }
}
