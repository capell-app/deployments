<?php

declare(strict_types=1);

namespace Capell\Deployments\Actions;

use Capell\Deployments\Jobs\RefreshDeploymentPublicationStatusJob;
use Capell\Deployments\Models\DeploymentPublication;
use Capell\Marketplace\Enums\MarketplaceInstallIntentStatus;
use Capell\Marketplace\Models\MarketplaceInstallAttempt;
use Lorisleiva\Actions\Concerns\AsFake;
use Lorisleiva\Actions\Concerns\AsObject;

/**
 * Keeps the publications Marketplace attempts are waiting for up to date
 * without anyone opening the deployment page: a publication that still needs
 * evidence is refreshed (which reports a failure as it is found), and one that
 * already cannot deploy is reported now.
 *
 * @method static int run()
 */
final class SyncMarketplaceAwaitedPublicationsAction
{
    use AsFake;
    use AsObject;

    public function handle(): int
    {
        $handled = 0;

        DeploymentPublication::query()
            ->whereNotNull('marketplace_install_attempt_id')
            ->whereIn('marketplace_install_attempt_id', MarketplaceInstallAttempt::query()
                ->select('id')
                ->where('status', MarketplaceInstallIntentStatus::AwaitingDeployment->value))
            ->orderBy('id')
            ->each(function (DeploymentPublication $publication) use (&$handled): void {
                if ($publication->needsEvidenceRefresh()) {
                    dispatch(new RefreshDeploymentPublicationStatusJob($publication->id));
                    $handled++;

                    return;
                }

                if (ReportDeploymentPublicationToMarketplaceAction::run($publication)) {
                    $handled++;
                }
            });

        return $handled;
    }
}
