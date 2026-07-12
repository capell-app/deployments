<?php

declare(strict_types=1);

namespace Capell\Deployments\Data;

use Spatie\LaravelData\Data;

final class ComposerPublicationOperationData extends Data
{
    public function __construct(
        public readonly string $operationId,
        public readonly string $actorId,
        public readonly ComposerRequirementData $requirement,
        public readonly string $authorizationProof,
    ) {}
}
