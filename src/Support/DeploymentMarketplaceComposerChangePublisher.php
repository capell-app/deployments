<?php

declare(strict_types=1);

namespace Capell\Deployments\Support;

use Capell\Deployments\Actions\AuthorizeComposerPublicationAction;
use Capell\Deployments\Actions\PublishComposerRequirementAction;
use Capell\Deployments\Data\ComposerRequirementData;
use Capell\Deployments\Models\DeploymentConnection;
use Capell\Marketplace\Contracts\MarketplaceComposerChangePublisher;
use Capell\Marketplace\Data\MarketplaceComposerPublicationRequestData;
use Capell\Marketplace\Data\MarketplaceComposerPublicationResultData;
use Illuminate\Database\Eloquent\ModelNotFoundException;
use LogicException;

final class DeploymentMarketplaceComposerChangePublisher implements MarketplaceComposerChangePublisher
{
    public function publish(MarketplaceComposerPublicationRequestData $request): MarketplaceComposerPublicationResultData
    {
        $connections = DeploymentConnection::query()
            ->where('is_active', true)
            ->limit(2)
            ->get();

        throw_if($connections->count() > 1, LogicException::class, 'Deployments cannot choose a Composer publishing repository because multiple active deployment connections exist. Publish with PublishComposerRequirementAction and an explicit DeploymentConnection.');

        $connection = $connections->first();

        if (! $connection instanceof DeploymentConnection) {
            throw (new ModelNotFoundException)->setModel(DeploymentConnection::class);
        }

        $requirement = new ComposerRequirementData(
            composerName: $request->composerName,
            versionConstraint: $request->versionConstraint,
            repositoryUrl: $request->repositoryUrl,
            label: $request->label,
        );
        $operation = AuthorizeComposerPublicationAction::run($request->operationId, $requirement);
        $result = PublishComposerRequirementAction::run($operation, $connection);

        return new MarketplaceComposerPublicationResultData(
            pullRequestUrl: $result->pullRequestUrl,
            commitSha: $result->commitSha,
        );
    }
}
