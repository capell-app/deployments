<?php

declare(strict_types=1);

namespace Capell\Deployments\Data;

use Spatie\LaravelData\Data;

final class DeploymentDisconnectResultData extends Data
{
    public function __construct(public readonly bool $providerRevoked) {}
}
