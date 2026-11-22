<?php

declare(strict_types=1);

namespace Capell\Deployments\Actions;

use Capell\Deployments\Contracts\GitProviderContract;
use Capell\Deployments\Data\ComposerPublicationOperationData;
use Capell\Deployments\Data\ComposerRequirementData;
use Capell\Deployments\Data\PublishComposerChangeResultData;
use Capell\Deployments\Data\PullRequestData;
use Capell\Deployments\Data\RepoFile;
use Capell\Deployments\Enums\InstallPolicy;
use Capell\Deployments\Events\DeploymentPublishFailed;
use Capell\Deployments\Events\DeploymentPublishSucceeded;
use Capell\Deployments\Exceptions\DeploymentBranchMovedException;
use Capell\Deployments\Exceptions\DeploymentBranchNotFoundException;
use Capell\Deployments\Models\DeploymentConnection;
use Capell\Deployments\Models\DeploymentPublicationAuthorization;
use Capell\Deployments\Services\GitProvider\GitProviderFactory;
use Capell\Deployments\Support\DeploymentPublishHookRegistry;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Contracts\Cache\LockProvider;
use Illuminate\Contracts\Cache\LockTimeoutException;
use Illuminate\Http\Client\RequestException;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Lorisleiva\Actions\Concerns\AsFake;
use Lorisleiva\Actions\Concerns\AsObject;
use RuntimeException;
use Throwable;

/**
 * @method static PublishComposerChangeResultData run(ComposerPublicationOperationData $operation, DeploymentConnection $connection, bool $dryRun = false)
 *
 * @phpstan-type StagedPublication array{result: PublishComposerChangeResultData, statusSha: string|null, status: string|null, autoMergePullRequestId: int|string|null}
 */
final class PublishComposerRequirementAction
{
    use AsFake;
    use AsObject;

    /**
     * Provider calls the locked stage can make in the worst case: an OAuth
     * token refresh (1), the default
     * branch head and composer.json (2), the pre-upgrade pull request lookup
     * and its composer.json (2), an open pull request and existence check for
     * every candidate branch (2 x MAX_BRANCH_CANDIDATES), creating the branch
     * (1), COMMIT_ATTEMPTS rounds of head, file and commit (7 each, five of
     * them for a GitHub commit) and opening the pull request (1).
     */
    private const int LOCKED_PROVIDER_CALLS = 1 + 2 + 2 + (2 * self::MAX_BRANCH_CANDIDATES) + 1 + (7 * self::COMMIT_ATTEMPTS) + 1;

    /** Each provider request is tried twice (retry(2, 200)). */
    private const int REQUEST_ATTEMPTS = 2;

    /** The providers' connectTimeout(5), added to the HTTP timeout for every attempt. */
    private const int CONNECT_TIMEOUT_SECONDS = 5;

    /** The 200 ms pause between attempts, rounded up to a second per call. */
    private const int RETRY_PAUSE_SECONDS = 1;

    private const int MINIMUM_LOCK_SECONDS = 120;

    /** Branch names tried for a new pull request: the base name, then -2 to -10. */
    private const int MAX_BRANCH_CANDIDATES = 10;

    /** Reads and commits retried when another change lands on the branch first. */
    private const int COMMIT_ATTEMPTS = 3;

    public function __construct(private readonly GitProviderFactory $factory) {}

    /**
     * The cache key that serialises publishes to one repository. Servers that
     * publish to the same repository must share the lock store.
     */
    public static function repositoryLockKey(DeploymentConnection $connection): string
    {
        return sprintf('capell-deployments:publish:%s', hash('sha256', $connection->provider->value . '|' . mb_strtolower($connection->repoCoordinate())));
    }

    public static function branchNameFor(ComposerRequirementData $requirement): string
    {
        // Readable, plus a hash of the exact Composer name: slugs alone map
        // vendor-a/seo, vendor/a-seo and vendor/a_seo to one branch.
        return sprintf(
            'capell/add-extension-%s-%s',
            str($requirement->composerName)->replace('/', '-')->slug()->toString(),
            mb_substr(hash('sha256', mb_strtolower($requirement->composerName)), 0, 8),
        );
    }

    /**
     * Long enough for the whole locked stage at the configured HTTP timeout.
     * Commits are also made against the head they were read at, so even an
     * expired lock cannot overwrite a requirement.
     */
    public static function lockSeconds(): int
    {
        $timeout = config('capell-deployments.http_timeout', 10);
        $timeout = is_numeric($timeout) ? max(1, (int) $timeout) : 10;

        return max(
            self::MINIMUM_LOCK_SECONDS,
            self::LOCKED_PROVIDER_CALLS * (self::REQUEST_ATTEMPTS * ($timeout + self::CONNECT_TIMEOUT_SECONDS) + self::RETRY_PAUSE_SECONDS),
        );
    }

    /**
     * The branch name used before names carried a hash. An open pull request
     * from before the upgrade is reused rather than duplicated.
     */
    public static function legacyBranchNameFor(ComposerRequirementData $requirement): string
    {
        return 'capell/add-extension-' . str($requirement->label ?? $requirement->composerName)->afterLast('/')->slug()->toString();
    }

    public function handle(
        ComposerPublicationOperationData $operation,
        DeploymentConnection $connection,
        bool $dryRun = false,
    ): PublishComposerChangeResultData {
        $requirement = $operation->requirement;
        $this->consumeAuthorization($operation);

        $hooks = resolve(DeploymentPublishHookRegistry::class);
        // Once the publication is recorded the operation is finished: a failing
        // after-publish hook or listener must not hand it back for a retry
        // that would record and announce it a second time.
        $recorded = false;

        try {
            $hooks->runBeforePublish($connection, $requirement);
            $provider = $this->factory->for($connection);
            $staged = $this->publishUnderRepositoryLock($provider, $requirement, $connection, $dryRun);

            $status = $staged['statusSha'] !== null
                ? $provider->getDeployStatus($connection, $staged['statusSha'])
                : $staged['status'];

            if (! $dryRun
                && $staged['autoMergePullRequestId'] !== null
                && $connection->install_policy === InstallPolicy::PullRequestAutoMerge
                && $status === 'success') {
                $provider->enableAutoMerge($connection, $staged['autoMergePullRequestId']);
            }

            RecordDeploymentPublicationAction::run(
                $connection,
                $requirement,
                $staged['result'],
                $status ?? 'pending',
                PublishMarketplaceComposerRequirementAction::attemptIdFrom($operation->operationId),
            );
            $recorded = true;
            event(new DeploymentPublishSucceeded($connection, $requirement, $staged['result'], $status));
            $hooks->runAfterPublish($connection, $requirement, $staged['result'], $status);

            return $staged['result'];
        } catch (Throwable $throwable) {
            // The provider may have stopped part-way (branch made, commit pushed,
            // pull request not opened). The operation is handed back for a
            // retry before it expires. Commits are never duplicated or lost, but
            // a branch created by a failed attempt is never deleted (branches are
            // only ever created), so the retry publishes on the next free name
            // and the left-over branch can be deleted in the repository.
            if (! $recorded) {
                $this->releaseAuthorization($operation);
            }

            $hooks->runPublishFailed($connection, $requirement, $throwable);
            event(DeploymentPublishFailed::fromThrowable($connection, $requirement, $throwable));

            throw $throwable;
        }
    }

    /**
     * Providers answer a protected-branch refusal with 400, 403, 409 or 422
     * and a message that names the protection.
     */
    private static function isBranchProtectionRefusal(RequestException $requestException): bool
    {
        $status = $requestException->response->status();

        // A 403 is also a rate limit or a missing scope, so the message must
        // name the protection too.
        return in_array($status, [400, 403, 409, 422], true)
            && str_contains(mb_strtolower($requestException->response->body()), 'protected');
    }

    /**
     * One publish per repository at a time: the pull request lookup, branch
     * creation and commit are check-then-act steps that race otherwise.
     *
     * @return StagedPublication
     */
    private function publishUnderRepositoryLock(
        GitProviderContract $provider,
        ComposerRequirementData $requirement,
        DeploymentConnection $connection,
        bool $dryRun,
    ): array {
        $lock = $this->lockStore()->lock(self::repositoryLockKey($connection), self::lockSeconds());

        try {
            /** @var StagedPublication $publication */
            $publication = $lock->block($this->lockWaitSeconds(), fn (): array => $this->stage($provider, $requirement, $connection, $dryRun));

            return $publication;
        } catch (LockTimeoutException $lockTimeoutException) {
            throw new RuntimeException((string) __('capell-deployments::plugins.deployment_connection.publish_lock_busy'), previous: $lockTimeoutException);
        } catch (RequestException $requestException) {
            if (self::isBranchProtectionRefusal($requestException)) {
                throw new RuntimeException((string) __('capell-deployments::plugins.deployment_connection.publish_branch_protected'), previous: $requestException);
            }

            throw $requestException;
        }
    }

    private function lockStore(): LockProvider
    {
        $configured = config('capell-deployments.publish_lock_store');
        $store = Cache::store(is_string($configured) && $configured !== '' ? $configured : null)->getStore();

        throw_unless($store instanceof LockProvider, RuntimeException::class, 'The configured Deployments publish lock store cannot hold locks.');

        return $store;
    }

    private function lockWaitSeconds(): int
    {
        $seconds = config('capell-deployments.publish_lock_wait_seconds', 15);

        return is_numeric($seconds) ? max(0, (int) $seconds) : 15;
    }

    private function releaseAuthorization(ComposerPublicationOperationData $operation): void
    {
        DeploymentPublicationAuthorization::query()
            ->where('operation_id', $operation->operationId)
            ->whereNotNull('consumed_at')
            ->where('expires_at', '>', now())
            ->update(['consumed_at' => null, 'updated_at' => now()]);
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
     * Writes the requirement while the repository lock is held. Check status,
     * auto-merge and recording happen after the lock is released.
     *
     * @return StagedPublication
     */
    private function stage(
        GitProviderContract $provider,
        ComposerRequirementData $requirement,
        DeploymentConnection $connection,
        bool $dryRun,
    ): array {
        if ($connection->install_policy === InstallPolicy::DirectCommit) {
            if ($dryRun) {
                $result = new PublishComposerChangeResultData(provider: $connection->provider, dryRun: true);
                $result->requirementPreview = PrepareComposerRequirementCommitAction::run($requirement, $provider->getFile($connection, 'composer.json'));

                return $this->staged($result);
            }

            $sha = $this->commitRequirement($provider, $connection, $connection->default_branch, $requirement);

            return $this->staged(new PublishComposerChangeResultData(provider: $connection->provider, commitSha: $sha), statusSha: $sha);
        }

        $defaultHeadSha = $provider->getBranchCommitSha($connection, $connection->default_branch);
        $defaultComposerJson = $provider->getFile($connection, 'composer.json', $defaultHeadSha);

        if (! $dryRun && $this->holdsRequirement($defaultComposerJson, $requirement)) {
            // Already on the default branch, for example after an earlier pull
            // request merged: there is nothing to propose.
            return $this->staged(
                new PublishComposerChangeResultData(provider: $connection->provider, commitSha: $defaultHeadSha),
                statusSha: $defaultHeadSha,
            );
        }

        [$pullRequest, $branchName] = $this->choosePullRequestBranch($provider, $connection, $requirement, $defaultComposerJson);

        if ($pullRequest instanceof PullRequestData) {
            if ($dryRun) {
                $ref = $pullRequest->headSha !== '' ? $pullRequest->headSha : $branchName;
                $result = new PublishComposerChangeResultData(
                    provider: $connection->provider,
                    pullRequestUrl: $pullRequest->url,
                    commitSha: $pullRequest->headSha !== '' ? $pullRequest->headSha : null,
                    pullRequestId: is_int($pullRequest->id) ? $pullRequest->id : null,
                    dryRun: true,
                    branchName: $branchName,
                );
                $result->requirementPreview = PrepareComposerRequirementCommitAction::run($requirement, $provider->getFile($connection, 'composer.json', $ref));

                return $this->staged($result, statusSha: $pullRequest->headSha !== '' ? $pullRequest->headSha : null, status: 'pending');
            }

            // The open pull request may hold another constraint for this
            // package, so make sure its branch carries this exact requirement.
            $sha = $this->commitRequirement($provider, $connection, $branchName, $requirement);

            return $this->staged(
                new PublishComposerChangeResultData(
                    provider: $connection->provider,
                    pullRequestUrl: $pullRequest->url,
                    commitSha: $sha,
                    pullRequestId: is_int($pullRequest->id) ? $pullRequest->id : null,
                    branchName: $branchName,
                ),
                statusSha: $sha,
                autoMergePullRequestId: $pullRequest->id,
            );
        }

        if ($dryRun) {
            $result = new PublishComposerChangeResultData(provider: $connection->provider, dryRun: true, branchName: $branchName);
            $result->requirementPreview = PrepareComposerRequirementCommitAction::run($requirement, $defaultComposerJson);

            return $this->staged($result);
        }

        $provider->createBranch($connection, $branchName, $defaultHeadSha);
        $commitSha = $this->commitRequirement($provider, $connection, $branchName, $requirement);

        $pr = $provider->openPullRequest(
            $connection,
            $branchName,
            sprintf('Add extension %s', $requirement->composerName),
            "Auto-generated by Capell.\n\nThis PR adds `{$requirement->composerName}` to your Capell instance.",
        );

        return $this->staged(
            new PublishComposerChangeResultData(
                provider: $connection->provider,
                pullRequestUrl: $pr->url,
                commitSha: $commitSha,
                pullRequestId: is_int($pr->id) ? $pr->id : null,
                branchName: $branchName,
            ),
            statusSha: $commitSha,
            autoMergePullRequestId: $pr->id,
        );
    }

    /**
     * Finds the pull request to update, or a free branch for a new one. No
     * branch is ever reset or deleted: a branch with no open pull request into
     * the default branch may hold someone's work or another pull request, so
     * the next free suffix is used instead.
     *
     * @return array{0: PullRequestData|null, 1: string}
     */
    private function choosePullRequestBranch(
        GitProviderContract $provider,
        DeploymentConnection $connection,
        ComposerRequirementData $requirement,
        RepoFile $defaultComposerJson,
    ): array {
        $legacyBranchName = self::legacyBranchNameFor($requirement);
        $legacyPullRequest = $provider->findOpenPullRequestForBranch($connection, $legacyBranchName);

        if ($legacyPullRequest instanceof PullRequestData
            && $legacyPullRequest->baseBranch === $connection->default_branch
            && $this->changesPackage($provider->getFile($connection, 'composer.json', $legacyPullRequest->headSha !== '' ? $legacyPullRequest->headSha : $legacyBranchName), $defaultComposerJson, $requirement)) {
            return [$legacyPullRequest, $legacyBranchName];
        }

        $baseName = self::branchNameFor($requirement);

        for ($candidate = 1; $candidate <= self::MAX_BRANCH_CANDIDATES; $candidate++) {
            $branchName = $candidate === 1 ? $baseName : sprintf('%s-%d', $baseName, $candidate);
            $pullRequest = $provider->findOpenPullRequestForBranch($connection, $branchName);

            if ($pullRequest instanceof PullRequestData) {
                if ($pullRequest->baseBranch === $connection->default_branch) {
                    return [$pullRequest, $branchName];
                }

                continue;
            }

            try {
                $provider->getBranchCommitSha($connection, $branchName);
            } catch (DeploymentBranchNotFoundException) {
                return [null, $branchName];
            }
        }

        throw new RuntimeException((string) __('capell-deployments::plugins.deployment_connection.publish_no_free_branch', [
            'branch' => $baseName,
            'count' => self::MAX_BRANCH_CANDIDATES,
        ]));
    }

    /**
     * True when the pull request's composer.json sets this package differently
     * from the default branch, so the pull request is the one for this package.
     */
    private function changesPackage(RepoFile $pullRequestComposerJson, RepoFile $defaultComposerJson, ComposerRequirementData $requirement): bool
    {
        $constraint = static function (RepoFile $file) use ($requirement): mixed {
            $composer = json_decode($file->content, associative: true);

            return is_array($composer) ? data_get($composer, ['require', $requirement->composerName]) : null;
        };

        $proposed = $constraint($pullRequestComposerJson);

        return $proposed !== null && $proposed !== $constraint($defaultComposerJson);
    }

    /**
     * Reads composer.json at the branch head and commits the requirement with
     * that head as the expected parent. When another change lands first the
     * provider refuses the commit, and the read is repeated from the new head.
     * Returns the head unchanged when the branch already holds the requirement.
     */
    private function commitRequirement(
        GitProviderContract $provider,
        DeploymentConnection $connection,
        string $branch,
        ComposerRequirementData $requirement,
    ): string {
        $moved = DeploymentBranchMovedException::forBranch($branch);

        for ($attempt = 1; $attempt <= self::COMMIT_ATTEMPTS; $attempt++) {
            $headSha = $provider->getBranchCommitSha($connection, $branch);
            $composerJson = $provider->getFile($connection, 'composer.json', $headSha);
            if ($this->holdsRequirement($composerJson, $requirement)) {
                return $headSha;
            }

            $patched = PrepareComposerRequirementCommitAction::run($requirement, $composerJson);

            try {
                return $provider->commitFiles($connection, $branch, 'Add extension ' . $requirement->composerName, [$patched], $headSha);
            } catch (DeploymentBranchMovedException $deploymentBranchMovedException) {
                $moved = $deploymentBranchMovedException;
            }
        }

        throw $moved;
    }

    /**
     * True when adding the requirement changes nothing but formatting, so a
     * retry or an up-to-date pull request makes no empty commit.
     */
    private function holdsRequirement(RepoFile $current, ComposerRequirementData $requirement): bool
    {
        $patched = PrepareComposerRequirementCommitAction::run($requirement, $current);

        return json_decode($current->content, associative: true) === json_decode($patched->content, associative: true);
    }

    /**
     * @return StagedPublication
     */
    private function staged(
        PublishComposerChangeResultData $result,
        ?string $statusSha = null,
        ?string $status = null,
        int|string|null $autoMergePullRequestId = null,
    ): array {
        return [
            'result' => $result,
            'statusSha' => $statusSha,
            'status' => $status,
            'autoMergePullRequestId' => $autoMergePullRequestId,
        ];
    }
}
