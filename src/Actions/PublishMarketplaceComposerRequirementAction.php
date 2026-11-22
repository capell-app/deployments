<?php

declare(strict_types=1);

namespace Capell\Deployments\Actions;

use Capell\Deployments\Data\ComposerRequirementData;
use Capell\Marketplace\Data\MarketplaceComposerPublicationRequestData;
use Capell\Marketplace\Data\MarketplaceComposerPublicationResultData;
use Lorisleiva\Actions\Concerns\AsFake;
use Lorisleiva\Actions\Concerns\AsObject;

/**
 * Publishes the Composer requirement for a queued Marketplace install to the
 * single active deployment connection, as the signed-in actor.
 *
 * The connection is chosen before anything is authorised, so an install with
 * no connection records nothing and Marketplace shows the Composer command.
 * Each install attempt can be authorised once; a repeated handoff for the
 * same attempt is refused instead of publishing twice.
 *
 * @method static MarketplaceComposerPublicationResultData run(MarketplaceComposerPublicationRequestData $request)
 */
final class PublishMarketplaceComposerRequirementAction
{
    use AsFake;
    use AsObject;

    public const string OPERATION_PREFIX = 'marketplace-install-attempt:';

    /**
     * The Marketplace install attempt an operation was authorised for, or null
     * for a publish that did not come from Marketplace.
     */
    public static function attemptIdFrom(string $operationId): ?int
    {
        if (! str_starts_with($operationId, self::OPERATION_PREFIX)) {
            return null;
        }

        $id = substr($operationId, strlen(self::OPERATION_PREFIX));

        return ctype_digit($id) && (int) $id > 0 ? (int) $id : null;
    }

    public function handle(MarketplaceComposerPublicationRequestData $request): MarketplaceComposerPublicationResultData
    {
        $connection = ResolveComposerPublishingConnectionAction::run();

        $operation = AuthorizeComposerPublicationAction::run(
            self::OPERATION_PREFIX . $request->operationId,
            new ComposerRequirementData(
                composerName: $request->composerName,
                versionConstraint: $request->versionConstraint,
                repositoryUrl: $request->repositoryUrl,
                label: $request->label,
            ),
        );

        $result = PublishComposerRequirementAction::run($operation, $connection);

        return new MarketplaceComposerPublicationResultData(
            pullRequestUrl: $result->pullRequestUrl,
            commitSha: $result->commitSha,
        );
    }
}
