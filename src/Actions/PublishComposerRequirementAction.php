<?php

declare(strict_types=1);

namespace Capell\Deployments\Actions;

use Capell\Deployments\Contracts\GitProviderContract;
use Capell\Deployments\Data\ComposerPublicationOperationData;
use Capell\Deployments\Data\ComposerRequirementData;
use Capell\Deployments\Data\PublishComposerChangeResultData;
use Capell\Deployments\Data\PullRequestData;
use Capell\Deployments\Enums\InstallPolicy;
use Capell\Deployments\Events\DeploymentPublishFailed;
use Capell\Deployments\Events\DeploymentPublishSucceeded;
use Capell\Deployments\Exceptions\DeploymentBranchNotFoundException;
use Capell\Deployments\Models\DeploymentConnection;
use Capell\Deployments\Models\DeploymentPublicationAuthorization;
use Capell\Deployments\Services\GitProvider\GitProviderFactory;
use Capell\Deployments\Support\DeploymentPublishHookRegistry;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Support\Facades\DB;
use Lorisleiva\Actions\Concerns\AsFake;
use Lorisleiva\Actions\Concerns\AsObject;
use Throwable;

/**
 * @method static PublishComposerChangeResultData run(ComposerPublicationOperationData $operation, DeploymentConnection $connection, bool $dryRun = false)
 */
final class PublishComposerRequirementAction
{
    use AsFake;
    use AsObject;

    public function __construct(private readonly GitProviderFactory $factory) {}

    public function handle(
        ComposerPublicationOperationData $operation,
        DeploymentConnection $connection,
        bool $dryRun = false,
    ): PublishComposerChangeResultData {
        $requirement = $operation->requirement;
        $this->consumeAuthorization($operation);

        $hooks = resolve(DeploymentPublishHookRegistry::class);

        try {
            $hooks->runBeforePublish($connection, $requirement);
            $publication = $this->publish($requirement, $connection, $dryRun);
            $hooks->runAfterPublish($connection, $requirement, $publication['result'], $publication['status']);

            return $publication['result'];
        } catch (Throwable $throwable) {
            $hooks->runPublishFailed($connection, $requirement, $throwable);
            event(DeploymentPublishFailed::fromThrowable($connection, $requirement, $throwable));

            throw $throwable;
        }
    }

    private function consumeAuthorization(ComposerPublicationOperationData $operation): void
    {
        DB::transaction(function () use ($operation): void {
            $authorization = DeploymentPublicationAuthorization::query()
                ->where('operation_id', $operation->operationId)
                ->lockForUpdate()
                ->first();

            throw_unless(
                $authorization instanceof DeploymentPublicationAuthorization
                && $authorization->consumed_at === null
                && $authorization->expires_at->isFuture()
                && hash_equals((string) $authorization->authorization_proof, $operation->authorizationProof)
                && (string) $authorization->actor_id === $operation->actorId
                && (string) $authorization->composer_package === $operation->requirement->composerName
                && (string) $authorization->constraint === $operation->requirement->versionConstraint
                && $authorization->repository_url === $operation->requirement->repositoryUrl,
                AuthorizationException::class,
                'Composer publication operation is missing, consumed, expired, or does not match its authorization.',
            );

            $updated = DeploymentPublicationAuthorization::query()
                ->whereKey($authorization->getKey())
                ->whereNull('consumed_at')
                ->where('expires_at', '>', now())
                ->update(['consumed_at' => now(), 'updated_at' => now()]);

            throw_unless($updated === 1, AuthorizationException::class, 'Composer publication operation was already consumed.');
        });
    }

    /**
     * @return array{result: PublishComposerChangeResultData, status: string|null}
     */
    private function publish(
        ComposerRequirementData $requirement,
        DeploymentConnection $connection,
        bool $dryRun,
    ): array {
        $provider = $this->factory->for($connection);
        $slug = str($requirement->label ?? $requirement->composerName)->afterLast('/')->slug()->toString();

        $composerJson = $provider->getFile($connection, 'composer.json');
        $patched = PrepareComposerRequirementCommitAction::run($requirement, $composerJson);

        if ($connection->install_policy === InstallPolicy::DirectCommit) {
            if ($dryRun) {
                $result = new PublishComposerChangeResultData(provider: $connection->provider, dryRun: true);
                $result->requirementPreview = $patched;

                RecordDeploymentPublicationAction::run($connection, $requirement, $result);
                event(new DeploymentPublishSucceeded($connection, $requirement, $result));

                return ['result' => $result, 'status' => null];
            }

            $sha = $provider->commitFiles(
                $connection,
                $connection->default_branch,
                'Add extension ' . $requirement->composerName,
                [$patched],
            );

            $result = new PublishComposerChangeResultData(provider: $connection->provider, commitSha: $sha);
            $status = $provider->getDeployStatus($connection, $sha);

            RecordDeploymentPublicationAction::run($connection, $requirement, $result, $status);
            event(new DeploymentPublishSucceeded($connection, $requirement, $result, $status));

            return ['result' => $result, 'status' => $status];
        }

        $branchName = 'capell/add-extension-' . $slug;
        $existingPullRequest = $provider->findOpenPullRequestForBranch($connection, $branchName);

        if ($existingPullRequest instanceof PullRequestData) {
            $status = $existingPullRequest->headSha !== ''
                ? $provider->getDeployStatus($connection, $existingPullRequest->headSha)
                : 'pending';

            if (! $dryRun && $connection->install_policy === InstallPolicy::PullRequestAutoMerge && $status === 'success') {
                $provider->enableAutoMerge($connection, $existingPullRequest->id);
            }

            $result = new PublishComposerChangeResultData(
                provider: $connection->provider,
                pullRequestUrl: $existingPullRequest->url,
                commitSha: $existingPullRequest->headSha !== '' ? $existingPullRequest->headSha : null,
                pullRequestId: is_int($existingPullRequest->id) ? $existingPullRequest->id : null,
                dryRun: $dryRun,
                branchName: $branchName,
            );

            $result->requirementPreview = $dryRun ? $patched : null;

            RecordDeploymentPublicationAction::run($connection, $requirement, $result, $status);
            event(new DeploymentPublishSucceeded($connection, $requirement, $result, $status));

            return ['result' => $result, 'status' => $status];
        }

        if ($dryRun) {
            $result = new PublishComposerChangeResultData(provider: $connection->provider, dryRun: true, branchName: $branchName);
            $result->requirementPreview = $patched;

            RecordDeploymentPublicationAction::run($connection, $requirement, $result);
            event(new DeploymentPublishSucceeded($connection, $requirement, $result));

            return ['result' => $result, 'status' => null];
        }

        $this->ensureBranchExists($provider, $connection, $branchName);
        $commitSha = $provider->commitFiles($connection, $branchName, 'Add extension ' . $requirement->composerName, [$patched]);

        $pr = $provider->openPullRequest(
            $connection,
            $branchName,
            sprintf('Add extension %s', $requirement->composerName),
            "Auto-generated by Capell.\n\nThis PR adds `{$requirement->composerName}` to your Capell instance.",
        );

        $status = $provider->getDeployStatus($connection, $commitSha);

        $result = new PublishComposerChangeResultData(
            provider: $connection->provider,
            pullRequestUrl: $pr->url,
            commitSha: $commitSha,
            pullRequestId: is_int($pr->id) ? $pr->id : null,
            branchName: $branchName,
        );

        if ($connection->install_policy === InstallPolicy::PullRequestAutoMerge && $status === 'success') {
            $provider->enableAutoMerge($connection, $pr->id);
        }

        RecordDeploymentPublicationAction::run($connection, $requirement, $result, $status);
        event(new DeploymentPublishSucceeded($connection, $requirement, $result, $status));

        return ['result' => $result, 'status' => $status];
    }

    private function ensureBranchExists(GitProviderContract $provider, DeploymentConnection $connection, string $branchName): void
    {
        try {
            $provider->getBranchCommitSha($connection, $branchName);

            return;
        } catch (DeploymentBranchNotFoundException) {
            $provider->createBranch($connection, $branchName, $provider->getBranchCommitSha($connection, $connection->default_branch));
        }
    }
}
