<?php

declare(strict_types=1);

namespace Capell\Deployments\Support;

use Capell\Deployments\Actions\PublishComposerRequirementAction;
use Capell\Deployments\Actions\ResolveComposerPublishingConnectionAction;
use Capell\Deployments\Contracts\PublishesComposerChanges;
use Capell\Deployments\Data\ComposerPublicationOperationData;
use Capell\Deployments\Data\PublishComposerChangeResultData;
use Override;

/**
 * Publishes to the single active deployment connection. With none, or with
 * several, ResolveComposerPublishingConnectionAction refuses, so callers must
 * name one through PublishComposerRequirementAction.
 */
final class DeploymentsComposerChangePublisher implements PublishesComposerChanges
{
    #[Override]
    public function publish(ComposerPublicationOperationData $operation): PublishComposerChangeResultData
    {
        return PublishComposerRequirementAction::run($operation, ResolveComposerPublishingConnectionAction::run());
    }
}
