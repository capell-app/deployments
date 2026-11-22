<?php

declare(strict_types=1);

namespace Capell\Deployments\Actions;

use Capell\Deployments\Contracts\GitProviderContract;
use Capell\Deployments\Data\PublishComposerChangeResultData;
use Capell\Deployments\Data\PullRequestData;
use Capell\Deployments\Data\RepoFile;
use Capell\Deployments\Enums\InstallPolicy;
use Capell\Deployments\Exceptions\DeploymentBranchMovedException;
use Capell\Deployments\Exceptions\DeploymentBranchNotFoundException;
use Capell\Deployments\Models\DeploymentConnection;
use Capell\Deployments\Services\GitProvider\GitProviderFactory;
use Illuminate\Contracts\Cache\LockProvider;
use Illuminate\Contracts\Cache\LockTimeoutException;
use Illuminate\Support\Facades\Cache;
use Lorisleiva\Actions\Concerns\AsFake;
use Lorisleiva\Actions\Concerns\AsObject;
use RuntimeException;

/**
 * Takes packages out of the deployment repository's composer.json.
 *
 * Shares the add flow's repository lock, and commits against the head the file
 * was read at (compare-and-swap): when another change lands first the provider
 * refuses the commit and the read is repeated from the new head, so a
 * concurrent change is never overwritten. After COMMIT_ATTEMPTS moves the
 * publish fails and nothing is written.
 *
 * @method static PublishComposerChangeResultData run(list<string> $composerNames, DeploymentConnection $connection)
 */
final class PublishComposerRequirementRemovalAction
{
    use AsFake;
    use AsObject;

    /** Reads and commits retried when another change lands on the branch first. */
    public const int COMMIT_ATTEMPTS = 3;

    private const int MAX_BRANCH_CANDIDATES = 10;

    public function __construct(private readonly GitProviderFactory $factory) {}

    public static function branchNameFor(string ...$composerNames): string
    {
        sort($composerNames);

        return sprintf(
            'capell/remove-extension-%s-%s',
            str($composerNames[0] ?? 'packages')->replace('/', '-')->slug()->toString(),
            mb_substr(hash('sha256', mb_strtolower(implode(',', $composerNames))), 0, 8),
        );
    }

    /**
     * @param  list<string>  $composerNames
     */
    public function handle(array $composerNames, DeploymentConnection $connection): PublishComposerChangeResultData
    {
        $provider = $this->factory->for($connection);
        $lock = $this->lockStore()->lock(PublishComposerRequirementAction::repositoryLockKey($connection), PublishComposerRequirementAction::lockSeconds());

        try {
            $staged = $lock->block($this->lockWaitSeconds(), fn (): PublishComposerChangeResultData => $this->stage($provider, $connection, $composerNames));
        } catch (LockTimeoutException $lockTimeoutException) {
            throw new RuntimeException((string) __('capell-deployments::plugins.deployment_connection.publish_lock_busy'), previous: $lockTimeoutException);
        }

        throw_unless($staged instanceof PublishComposerChangeResultData, RuntimeException::class, 'The repository lock returned no publication.');
        $result = $staged;

        if ($result->pullRequestId !== null && $result->commitSha !== null
            && $connection->install_policy === InstallPolicy::PullRequestAutoMerge
            && $provider->getDeployStatus($connection, $result->commitSha) === 'success') {
            $provider->enableAutoMerge($connection, $result->pullRequestId);
        }

        return $result;
    }

    /**
     * @param  list<string>  $composerNames
     */
    private function stage(GitProviderContract $provider, DeploymentConnection $connection, array $composerNames): PublishComposerChangeResultData
    {
        if ($connection->install_policy === InstallPolicy::DirectCommit) {
            $sha = $this->commitRemoval($provider, $connection, $connection->default_branch, $composerNames);

            return new PublishComposerChangeResultData(provider: $connection->provider, commitSha: $sha);
        }

        $defaultHead = $provider->getBranchCommitSha($connection, $connection->default_branch);

        if (! $this->holdsAny($provider->getFile($connection, 'composer.json', $defaultHead), $composerNames)) {
            // Already gone from the default branch, for example after an earlier pull request merged.
            return new PublishComposerChangeResultData(provider: $connection->provider, commitSha: $defaultHead);
        }

        [$pullRequest, $branchName, $branchExists] = $this->chooseBranch($provider, $connection, $composerNames, $defaultHead);

        if ($pullRequest instanceof PullRequestData) {
            $sha = $this->commitRemoval($provider, $connection, $branchName, $composerNames);

            return new PublishComposerChangeResultData(
                provider: $connection->provider,
                pullRequestUrl: $pullRequest->url,
                commitSha: $sha,
                pullRequestId: is_int($pullRequest->id) ? $pullRequest->id : null,
                branchName: $branchName,
            );
        }

        if (! $branchExists) {
            $provider->createBranch($connection, $branchName, $defaultHead);
        }

        $sha = $this->commitRemoval($provider, $connection, $branchName, $composerNames);
        $opened = $provider->openPullRequest(
            $connection,
            $branchName,
            'Remove extension ' . implode(', ', $composerNames),
            "Auto-generated by Capell.\n\nThis PR removes `" . implode('`, `', $composerNames) . '` from your Capell instance after it was uninstalled.',
        );

        return new PublishComposerChangeResultData(
            provider: $connection->provider,
            pullRequestUrl: $opened->url,
            commitSha: $sha,
            pullRequestId: is_int($opened->id) ? $opened->id : null,
            branchName: $branchName,
        );
    }

    /**
     * An open pull request into the default branch is reused. A branch without
     * one is reused only when an earlier attempt of this removal left it: still
     * at the default head, or already holding the removal. Any other branch is
     * never reset, so the next free name is used instead.
     *
     * @param  list<string>  $composerNames
     * @return array{0: PullRequestData|null, 1: string, 2: bool} The pull request, the branch name and whether the branch already exists.
     */
    private function chooseBranch(GitProviderContract $provider, DeploymentConnection $connection, array $composerNames, string $defaultHead): array
    {
        $baseName = self::branchNameFor(...$composerNames);

        for ($candidate = 1; $candidate <= self::MAX_BRANCH_CANDIDATES; $candidate++) {
            $branchName = $candidate === 1 ? $baseName : sprintf('%s-%d', $baseName, $candidate);
            $pullRequest = $provider->findOpenPullRequestForBranch($connection, $branchName);

            if ($pullRequest instanceof PullRequestData) {
                if ($pullRequest->baseBranch === $connection->default_branch) {
                    return [$pullRequest, $branchName, true];
                }

                continue;
            }

            try {
                $head = $provider->getBranchCommitSha($connection, $branchName);
            } catch (DeploymentBranchNotFoundException) {
                return [null, $branchName, false];
            }

            if ($head === $defaultHead || ! $this->holdsAny($provider->getFile($connection, 'composer.json', $head), $composerNames)) {
                return [null, $branchName, true];
            }
        }

        throw new RuntimeException((string) __('capell-deployments::plugins.deployment_connection.publish_no_free_branch', [
            'branch' => $baseName,
            'count' => self::MAX_BRANCH_CANDIDATES,
        ]));
    }

    /**
     * @param  list<string>  $composerNames
     */
    private function commitRemoval(GitProviderContract $provider, DeploymentConnection $connection, string $branch, array $composerNames): string
    {
        $moved = DeploymentBranchMovedException::forBranch($branch);

        for ($attempt = 1; $attempt <= self::COMMIT_ATTEMPTS; $attempt++) {
            $headSha = $provider->getBranchCommitSha($connection, $branch);
            $composerJson = $provider->getFile($connection, 'composer.json', $headSha);

            if (! $this->holdsAny($composerJson, $composerNames)) {
                return $headSha;
            }

            $patched = PrepareComposerRequirementRemovalCommitAction::run($composerNames, $composerJson);

            try {
                return $provider->commitFiles($connection, $branch, 'Remove extension ' . implode(', ', $composerNames), [$patched], $headSha);
            } catch (DeploymentBranchMovedException $deploymentBranchMovedException) {
                $moved = $deploymentBranchMovedException;
            }
        }

        throw $moved;
    }

    /**
     * @param  list<string>  $composerNames
     */
    private function holdsAny(RepoFile $composerJson, array $composerNames): bool
    {
        $composer = json_decode($composerJson->content, associative: true);
        $requirements = is_array($composer) && is_array($composer['require'] ?? null) ? $composer['require'] : [];

        return array_intersect_key($requirements, array_flip($composerNames)) !== [];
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
}
