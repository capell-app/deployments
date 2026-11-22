<?php

declare(strict_types=1);

namespace Capell\Deployments\Actions;

use Capell\Deployments\Support\DeploymentsMarketplaceComposerRemovalAuthorizer;
use Lorisleiva\Actions\Concerns\AsFake;
use Lorisleiva\Actions\Concerns\AsObject;

/**
 * Offers the removal authoriser only while exactly one deployment connection
 * is active, so with none or several Marketplace shows the manual step
 * instead of publishing to a guessed repository.
 *
 * @method static DeploymentsMarketplaceComposerRemovalAuthorizer|null run()
 */
final class ResolveMarketplaceRemovalAuthorizerAction
{
    use AsFake;
    use AsObject;

    public function handle(): ?DeploymentsMarketplaceComposerRemovalAuthorizer
    {
        return AuthorizeComposerRemovalAction::soleActiveConnection() === null ? null : new DeploymentsMarketplaceComposerRemovalAuthorizer;
    }
}
