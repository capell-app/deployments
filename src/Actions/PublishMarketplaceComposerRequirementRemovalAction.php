<?php

declare(strict_types=1);

namespace Capell\Deployments\Actions;

use Capell\Deployments\Data\ComposerRequirementData;
use Capell\Deployments\Models\DeploymentConnection;
use Capell\Deployments\Models\DeploymentPublicationAuthorization;
use Capell\Marketplace\Data\MarketplaceComposerPublicationResultData;
use Capell\Marketplace\Data\MarketplaceComposerRemovalRequestData;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use Lorisleiva\Actions\Concerns\AsFake;
use Lorisleiva\Actions\Concerns\AsObject;
use SensitiveParameter;
use Throwable;

/**
 * Publishes the removal of an uninstalled Marketplace extension from the
 * deployment repository, on the approval its actor gave when they queued the
 * uninstall.
 *
 * Before anything is written the approval must exist, be unexpired and
 * unconsumed, match the attempt, the exact package list and the repository
 * connected now, and its actor must still hold the deployment permission.
 * It is consumed once: a repeated handoff for the same attempt is refused
 * instead of publishing twice. When the repository write itself fails the
 * approval is released, so a retry within its lifetime is possible.
 *
 * @method static MarketplaceComposerPublicationResultData run(MarketplaceComposerRemovalRequestData $request)
 */
final class PublishMarketplaceComposerRequirementRemovalAction
{
    use AsFake;
    use AsObject;

    public function handle(MarketplaceComposerRemovalRequestData $request): MarketplaceComposerPublicationResultData
    {
        $connection = ResolveComposerPublishingConnectionAction::run();
        $names = AuthorizeComposerRemovalAction::normalisedNames($request->composerNames);
        $operationId = AuthorizeComposerRemovalAction::OPERATION_PREFIX . $request->operationId;

        $this->consumeApproval($operationId, $names, $connection, $request->approvalId);

        try {
            $result = PublishComposerRequirementRemovalAction::run($names, $connection);
        } catch (Throwable $throwable) {
            // Nothing reached the repository, so the approval can be used again before it expires.
            DeploymentPublicationAuthorization::query()
                ->where('operation_id', $operationId)
                ->whereNotNull('consumed_at')
                ->where('expires_at', '>', now())
                ->update(['consumed_at' => null, 'updated_at' => now()]);

            throw $throwable;
        }

        // Once the repository holds the removal the approval stays consumed, so a
        // failure while recording it can never publish the removal a second time.
        foreach ($names as $name) {
            RecordDeploymentPublicationAction::run(
                $connection,
                new ComposerRequirementData(composerName: $name, versionConstraint: AuthorizeComposerRemovalAction::REMOVAL_MARKER, label: $request->label),
                $result,
                'pending',
            );
        }

        return new MarketplaceComposerPublicationResultData(
            pullRequestUrl: $result->pullRequestUrl,
            commitSha: $result->commitSha,
        );
    }

    /**
     * @param  list<string>  $names
     */
    private function consumeApproval(string $operationId, array $names, DeploymentConnection $connection, #[SensitiveParameter] ?string $approvalId): void
    {
        $applicationKey = config('app.key');
        // Asked of the provider outside the lock: a renamed, transferred or recreated repository answers with another id.
        $target = AuthorizeComposerRemovalAction::target($connection);

        DB::transaction(function () use ($operationId, $names, $approvalId, $applicationKey, $target): void {
            $authorization = DeploymentPublicationAuthorization::query()
                ->where('operation_id', $operationId)
                ->lockForUpdate()
                ->first();

            throw_unless(
                $authorization instanceof DeploymentPublicationAuthorization
                && is_string($approvalId) && $approvalId !== ''
                && is_string($applicationKey)
                && $target !== null
                && $authorization->consumed_at === null
                && $authorization->expires_at->isFuture()
                && $authorization->constraint === AuthorizeComposerRemovalAction::REMOVAL_MARKER
                && $authorization->composer_package === implode(',', $names)
                && $authorization->repository_url === $target
                && hash_equals((string) $authorization->authorization_proof, $approvalId)
                && hash_equals(AuthorizeComposerRemovalAction::proof($operationId, $authorization->actor_id, $names, $target, $applicationKey), $approvalId)
                && $this->actorMayStillPublish($authorization->actor_id),
                AuthorizationException::class,
                'Composer removal is missing, consumed, expired, revoked, or does not match its approval.',
            );

            $updated = DeploymentPublicationAuthorization::query()
                ->whereKey($authorization->getKey())
                ->whereNull('consumed_at')
                ->where('expires_at', '>', now())
                ->update(['consumed_at' => now(), 'updated_at' => now()]);

            throw_unless($updated === 1, AuthorizationException::class, 'Composer removal was already consumed.');
        });
    }

    private function actorMayStillPublish(string $actorId): bool
    {
        $actor = Auth::guard()->getProvider()->retrieveById($actorId);

        return $actor !== null && AuthorizeComposerPublicationAction::mayPublish($actor);
    }
}
