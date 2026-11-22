<?php

declare(strict_types=1);

namespace Capell\Deployments\Actions;

use Capell\Deployments\Enums\GitProviderType;
use Capell\Deployments\Enums\InstallPolicy;
use Capell\Deployments\Models\DeploymentConnection;
use Capell\Deployments\Models\DeploymentPublication;
use Capell\Deployments\Services\GitProvider\GitProviderFactory;
use Carbon\CarbonInterface;
use LogicException;
use Lorisleiva\Actions\Concerns\AsFake;
use Lorisleiva\Actions\Concerns\AsObject;

/**
 * @method static DeploymentPublication run(DeploymentPublication $publication, DeploymentConnection $connection)
 */
final class RefreshDeploymentPublicationStatusAction
{
    use AsFake;
    use AsObject;

    public function __construct(private readonly GitProviderFactory $factory) {}

    public function handle(DeploymentPublication $publication, DeploymentConnection $connection): DeploymentPublication
    {
        throw_if($publication->deployment_connection_id !== $connection->id, LogicException::class, 'Deployment publication does not belong to the selected deployment connection.');
        $commitSha = $publication->commit_sha;
        if ($commitSha === null || ! $publication->needsEvidenceRefresh()) {
            return $publication;
        }

        $provider = $this->factory->for($connection);
        $status = $provider->getDeployStatus($connection, $commitSha);

        if ($status === 'success'
            && $connection->is_active
            && $connection->provider !== GitProviderType::Bitbucket
            && $connection->install_policy === InstallPolicy::PullRequestAutoMerge
            && $publication->pull_request_id !== null) {
            // Never enable a newer PR head using evidence for an older publication.
            $pullRequest = $provider->getPullRequest($connection, $publication->pull_request_id);
            if ($pullRequest->state === 'open' && ! $pullRequest->merged
                && $pullRequest->headSha === $commitSha
                && $pullRequest->baseBranch === $connection->default_branch) {
                $provider->enableAutoMerge($connection, $publication->pull_request_id);
            }
        }

        if ($status === 'pending' && $this->pendingTooLong($publication)) {
            $status = 'timed_out';
        }

        $publication->forceFill([
            'status' => $status,
            'status_checked_at' => now(),
            'check_evidence_version' => DeploymentPublication::CHECK_EVIDENCE_VERSION,
        ])->save();

        ReportDeploymentPublicationToMarketplaceAction::run($publication);

        return $publication->refresh();
    }

    private function pendingTooLong(DeploymentPublication $publication): bool
    {
        $hours = config('capell-deployments.pending_timeout_hours', 24);
        $hours = is_numeric($hours) && (int) $hours > 0 ? (int) $hours : 24;

        return $publication->created_at instanceof CarbonInterface
            && $publication->created_at->lessThan(now()->subHours($hours));
    }
}
