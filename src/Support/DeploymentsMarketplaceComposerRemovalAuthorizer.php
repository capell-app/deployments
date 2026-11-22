<?php

declare(strict_types=1);

namespace Capell\Deployments\Support;

use Capell\Deployments\Actions\AuthorizeComposerRemovalAction;
use Capell\Deployments\Actions\PublishMarketplaceComposerRequirementRemovalAction;
use Capell\Marketplace\Contracts\MarketplaceComposerRemovalAuthorizer;
use Capell\Marketplace\Data\MarketplaceComposerPublicationResultData;
use Capell\Marketplace\Data\MarketplaceComposerRemovalRequestData;
use Illuminate\Contracts\Auth\Authenticatable;
use Override;

/**
 * Lets Core Marketplace take an uninstalled extension out of the deployment
 * repository: approved at queue time by the signed-in actor, published by the
 * queue worker.
 */
final class DeploymentsMarketplaceComposerRemovalAuthorizer implements MarketplaceComposerRemovalAuthorizer
{
    #[Override]
    public function authorize(MarketplaceComposerRemovalRequestData $request, Authenticatable $actor): ?string
    {
        return AuthorizeComposerRemovalAction::run($request, $actor);
    }

    #[Override]
    public function remove(MarketplaceComposerRemovalRequestData $request): MarketplaceComposerPublicationResultData
    {
        return PublishMarketplaceComposerRequirementRemovalAction::run($request);
    }
}
