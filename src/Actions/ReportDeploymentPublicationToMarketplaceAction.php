<?php

declare(strict_types=1);

namespace Capell\Deployments\Actions;

use Capell\Deployments\Models\DeploymentPublication;
use Capell\Marketplace\Actions\RecordMarketplaceInstallDeploymentAction;
use Capell\Marketplace\Data\MarketplaceInstallDeploymentData;
use Capell\Marketplace\Enums\MarketplaceInstallIntentStatus;
use Capell\Marketplace\Models\MarketplaceInstallAttempt;
use Illuminate\Support\Facades\DB;
use Lorisleiva\Actions\Concerns\AsFake;
use Lorisleiva\Actions\Concerns\AsObject;

/**
 * Fails the Marketplace install attempt that waits for a publication which can
 * no longer deploy: its checks failed, they never finished, or its pull request
 * was closed. Without this the attempt holds its package until Marketplace's
 * deployment wait expires, days later, with no reason given.
 *
 * Only an attempt still awaiting its deploy is touched. The attempt row is
 * locked first, so a resume or cancel that lands at the same time is seen
 * before the failure is recorded.
 *
 * @method static bool run(DeploymentPublication $publication)
 */
final class ReportDeploymentPublicationToMarketplaceAction
{
    use AsFake;
    use AsObject;

    public function handle(DeploymentPublication $publication): bool
    {
        $attemptId = $publication->marketplace_install_attempt_id;

        if ($attemptId === null || ! $publication->cannotDeploy()) {
            return false;
        }

        return DB::transaction(function () use ($publication, $attemptId): bool {
            $attempt = MarketplaceInstallAttempt::query()->whereKey($attemptId)->lockForUpdate()->first();

            if (! $attempt instanceof MarketplaceInstallAttempt
                || $attempt->status !== MarketplaceInstallIntentStatus::AwaitingDeployment) {
                return false;
            }

            RecordMarketplaceInstallDeploymentAction::run($attempt, new MarketplaceInstallDeploymentData([
                ...($attempt->deployment ?? []),
                'status' => 'failed',
                'failure_reason' => (string) __('capell-deployments::plugins.deployment_connection.marketplace_publication_' . $publication->status, [
                    'reference' => $publication->pull_request_url ?? $publication->commit_sha ?? '',
                ]),
            ]));

            return true;
        });
    }
}
