<?php

declare(strict_types=1);

namespace Capell\Deployments\Actions;

use Capell\Admin\Support\Permissions\CapellAbility;
use Capell\Core\Support\Permissions\PermissionTeamContext;
use Capell\Core\Support\Permissions\SiteAccess;
use Capell\Deployments\Data\ComposerPublicationOperationData;
use Capell\Deployments\Data\ComposerRequirementData;
use Capell\Deployments\Models\DeploymentPublicationAuthorization;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Contracts\Auth\Authenticatable;
use Illuminate\Database\Eloquent\Model;
use Lorisleiva\Actions\Concerns\AsFake;
use Lorisleiva\Actions\Concerns\AsObject;

/**
 * Records the signed-in actor's one-time approval to publish a Composer
 * requirement. The change lands in the repository every site is deployed
 * from, so only a global actor holding the deployment permission outside any
 * site may approve it.
 */
final class AuthorizeComposerPublicationAction
{
    use AsFake;
    use AsObject;

    public const string PERMISSION = 'Manage:DeploymentConnectionPage';

    public static function mayPublish(Authenticatable $actor): bool
    {
        if (! SiteAccess::forActor($actor)->isGlobal()) {
            return false;
        }

        return PermissionTeamContext::run(
            null,
            fn (): bool => CapellAbility::allowsFor($actor, self::PERMISSION),
            $actor instanceof Model ? $actor : null,
        );
    }

    public function handle(string $operationId, ComposerRequirementData $requirement): ComposerPublicationOperationData
    {
        $actor = auth()->user();
        throw_unless($actor instanceof Authenticatable && self::mayPublish($actor), AuthorizationException::class);
        throw_if(
            DeploymentPublicationAuthorization::query()->where('operation_id', $operationId)->exists(),
            AuthorizationException::class,
            'Composer publication operation has already been authorised.',
        );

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
