<?php

declare(strict_types=1);

namespace Capell\Deployments\Actions;

use Capell\Deployments\Data\ComposerPublicationOperationData;
use Capell\Deployments\Data\ComposerRequirementData;
use Capell\Deployments\Models\DeploymentPublicationAuthorization;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Contracts\Auth\Authenticatable;
use Lorisleiva\Actions\Concerns\AsFake;
use Lorisleiva\Actions\Concerns\AsObject;

final class AuthorizeComposerPublicationAction
{
    use AsFake;
    use AsObject;

    public function handle(string $operationId, ComposerRequirementData $requirement): ComposerPublicationOperationData
    {
        $actor = auth()->user();
        throw_unless($actor instanceof Authenticatable && $actor->can('Manage:DeploymentConnectionPage'), AuthorizationException::class);

        $actorIdentifier = $actor->getAuthIdentifier();
        $applicationKey = config('app.key');

        throw_unless(is_int($actorIdentifier) || is_string($actorIdentifier), AuthorizationException::class);
        throw_unless(is_string($applicationKey), AuthorizationException::class);
        $actorId = (string) $actorIdentifier;
        $proof = hash_hmac('sha256', implode("\n", [
            $operationId, $actorId, $requirement->composerName, $requirement->versionConstraint,
            $requirement->repositoryUrl ?? '',
        ]), $applicationKey);

        DeploymentPublicationAuthorization::query()->create([
            'operation_id' => $operationId,
            'actor_id' => $actorId,
            'composer_package' => $requirement->composerName,
            'constraint' => $requirement->versionConstraint,
            'repository_url' => $requirement->repositoryUrl,
            'authorization_proof' => $proof,
            'authorized_at' => now(),
            'expires_at' => now()->addMinutes(5),
        ]);

        return new ComposerPublicationOperationData($operationId, $actorId, $requirement, $proof);
    }
}
