<?php

declare(strict_types=1);

namespace Capell\Deployments\Support;

use Capell\Deployments\Actions\PublishMarketplaceComposerRequirementAction;
use Capell\Marketplace\Contracts\MarketplaceComposerChangePublisher;
use Capell\Marketplace\Data\MarketplaceComposerPublicationRequestData;
use Capell\Marketplace\Data\MarketplaceComposerPublicationResultData;
use Override;

/**
 * Lets Core Marketplace hand queued installs to Deployments.
 */
final class DeploymentsMarketplaceComposerChangePublisher implements MarketplaceComposerChangePublisher
{
    #[Override]
    public function publish(MarketplaceComposerPublicationRequestData $request): MarketplaceComposerPublicationResultData
    {
        return PublishMarketplaceComposerRequirementAction::run($request);
    }
}
