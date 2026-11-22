<?php

declare(strict_types=1);

namespace Capell\Deployments\Actions;

use Capell\Deployments\Models\DeploymentConnection;
use Capell\Deployments\Models\DeploymentPublicationAuthorization;
use Capell\Marketplace\Data\MarketplaceComposerRemovalRequestData;
use Illuminate\Contracts\Auth\Authenticatable;
use Illuminate\Database\QueryException;
use Lorisleiva\Actions\Concerns\AsFake;
use Lorisleiva\Actions\Concerns\AsObject;

/**
 * Records a signed-in actor's approval to take packages out of the deployment
 * repository, at the moment they queue the uninstall.
 *
 * The queue worker has no signed-in actor, so the approval is made here and
 * bound to the attempt, the exact package list, the actor and the one
 * repository that is connected now. The approval id returned is a secret
 * proof only the worker can hand back; nothing is written to the repository
 * until it does. Without exactly one active connection, a permitted global
 * actor or a first approval for the attempt, no approval is issued and
 * Marketplace shows the manual step.
 *
 * @method static string|null run(MarketplaceComposerRemovalRequestData $request, Authenticatable $actor)
 */
final class AuthorizeComposerRemovalAction
{
    use AsFake;
    use AsObject;

    public const string OPERATION_PREFIX = 'marketplace-uninstall-attempt:';

    public const string REMOVAL_MARKER = 'remove';

    /** A queued uninstall can wait behind other operations, so the approval outlives an install's five minutes. */
    public const int LIFETIME_MINUTES = 60;

    /**
     * @param  list<string>  $names
     */
    public static function proof(string $operationId, string $actorId, array $names, string $target, string $applicationKey): string
    {
        return hash_hmac('sha256', implode("\n", [$operationId, $actorId, self::REMOVAL_MARKER, implode(',', $names), $target]), $applicationKey);
    }

    /** The repository the approval is for: provider and coordinate. */
    public static function target(DeploymentConnection $connection): string
    {
        return $connection->provider->value . '|' . mb_strtolower($connection->repoCoordinate());
    }

    /**
     * @param  array<array-key, mixed>  $names
     * @return list<string>
     */
    public static function normalisedNames(array $names): array
    {
        $names = array_values(array_unique(array_filter($names, is_string(...))));
        sort($names);

        return $names;
    }

    public static function soleActiveConnection(): ?DeploymentConnection
    {
        try {
            $connections = DeploymentConnection::query()->where('is_active', true)->limit(2)->get();
        } catch (QueryException) {
            return null;
        }

        return $connections->count() === 1 ? $connections->first() : null;
    }

    public function handle(MarketplaceComposerRemovalRequestData $request, Authenticatable $actor): ?string
    {
        $names = self::normalisedNames($request->composerNames);
        $connection = self::soleActiveConnection();
        $actorId = $actor->getAuthIdentifier();
        $applicationKey = config('app.key');

        if ($names === [] || ! $connection instanceof DeploymentConnection
            || ! (is_int($actorId) || is_string($actorId)) || ! is_string($applicationKey)
            || ! AuthorizeComposerPublicationAction::mayPublish($actor)) {
            return null;
        }

        $operationId = self::OPERATION_PREFIX . $request->operationId;
        $proof = self::proof($operationId, (string) $actorId, $names, self::target($connection), $applicationKey);

        try {
            DeploymentPublicationAuthorization::query()->create([
                'operation_id' => $operationId,
                'actor_id' => (string) $actorId,
                'composer_package' => implode(',', $names),
                'constraint' => self::REMOVAL_MARKER,
                'repository_url' => self::target($connection),
                'authorization_proof' => $proof,
                'authorized_at' => now(),
                'expires_at' => now()->addMinutes(self::LIFETIME_MINUTES),
            ]);
        } catch (QueryException) {
            // Already approved for this attempt: the operation id is unique.
            return null;
        }

        return $proof;
    }
}
