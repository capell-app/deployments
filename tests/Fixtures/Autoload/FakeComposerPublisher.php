<?php

declare(strict_types=1);

namespace Capell\Deployments\Tests\Fixtures\Autoload;

use Capell\Deployments\Contracts\GitProviderContract;
use Capell\Deployments\Data\PullRequestData;
use Capell\Deployments\Data\RepoFile;
use Capell\Deployments\Exceptions\DeploymentBranchNotFoundException;
use Capell\Deployments\Models\DeploymentConnection;
use Override;
use RuntimeException;

final class FakeComposerPublisher implements GitProviderContract
{
    /** @var list<array{branch: string, from: string}> */
    public array $branches = [];

    /** @var list<array{branch: string, message: string, files: array<int, RepoFile>}> */
    public array $commits = [];

    /** @var list<int|string> */
    public array $autoMergedPullRequestIds = [];

    /** @var list<int|string> */
    public array $closedPullRequestIds = [];

    /** @var list<string> */
    public array $deployStatusCommitShas = [];

    public string $deployStatus = 'success';

    public ?PullRequestData $existingPullRequest = null;

    public bool $failBranchLookup = false;

    public string $composerContent = '{"require":{"php":"^8.3"}}';

    #[Override]
    public function getFile(DeploymentConnection $conn, string $path): RepoFile
    {
        return new RepoFile(
            path: $path,
            content: $this->composerContent,
            sha: 'composer-sha',
        );
    }

    #[Override]
    public function getBranchCommitSha(DeploymentConnection $conn, string $branch): string
    {
        if ($this->failBranchLookup && $branch !== $conn->default_branch) {
            throw new RuntimeException('Provider branch lookup failed.');
        }

        if ($branch !== $conn->default_branch && collect($this->branches)->doesntContain('branch', $branch)) {
            throw DeploymentBranchNotFoundException::forBranch($branch);
        }

        return 'branch-commit-sha';
    }

    #[Override]
    public function commitFiles(DeploymentConnection $conn, string $branch, string $commitMessage, array $files): string
    {
        $this->commits[] = [
            'branch' => $branch,
            'message' => $commitMessage,
            'files' => $files,
        ];

        return 'commit-sha';
    }

    #[Override]
    public function createBranch(DeploymentConnection $conn, string $branchName, string $fromCommitSha): void
    {
        $this->branches[] = [
            'branch' => $branchName,
            'from' => $fromCommitSha,
        ];
    }

    #[Override]
    public function openPullRequest(DeploymentConnection $conn, string $headBranch, string $title, string $body): PullRequestData
    {
        return new PullRequestData(
            id: 123,
            url: 'https://github.test/pull/123',
            state: 'open',
            headBranch: $headBranch,
            baseBranch: $conn->default_branch,
            headSha: 'commit-sha',
            merged: false,
        );
    }

    #[Override]
    public function findOpenPullRequestForBranch(DeploymentConnection $conn, string $headBranch): ?PullRequestData
    {
        return $this->existingPullRequest;
    }

    #[Override]
    public function enableAutoMerge(DeploymentConnection $conn, int|string $pullRequestId): void
    {
        $this->autoMergedPullRequestIds[] = $pullRequestId;
    }

    #[Override]
    public function getPullRequest(DeploymentConnection $conn, int|string $pullRequestId): PullRequestData
    {
        return $this->existingPullRequest ?? new PullRequestData(
            id: $pullRequestId,
            url: 'https://github.test/pull/' . $pullRequestId,
            state: 'open',
            headBranch: 'capell/add-extension-test',
            baseBranch: $conn->default_branch,
            headSha: 'commit-sha',
            merged: false,
        );
    }

    #[Override]
    public function closePullRequest(DeploymentConnection $conn, int|string $pullRequestId): void
    {
        $this->closedPullRequestIds[] = $pullRequestId;
    }

    #[Override]
    public function getDeployStatus(DeploymentConnection $conn, string $commitSha): string
    {
        $this->deployStatusCommitShas[] = $commitSha;

        return $this->deployStatus;
    }
}
