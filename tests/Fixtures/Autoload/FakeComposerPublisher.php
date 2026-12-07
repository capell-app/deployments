<?php

declare(strict_types=1);

namespace Capell\Deployments\Tests\Fixtures\Autoload;

use Capell\Deployments\Contracts\GitProviderContract;
use Capell\Deployments\Data\PullRequestData;
use Capell\Deployments\Data\RepoFile;
use Capell\Deployments\Exceptions\DeploymentBranchMovedException;
use Capell\Deployments\Exceptions\DeploymentBranchNotFoundException;
use Capell\Deployments\Models\DeploymentConnection;
use Capell\Deployments\Services\GitProvider\VerifiesDeploymentRepositoryIdentity;
use Closure;
use GuzzleHttp\Psr7\Response as Psr7Response;
use Illuminate\Http\Client\RequestException;
use Illuminate\Http\Client\Response;
use Override;
use RuntimeException;
use Throwable;

final class FakeComposerPublisher implements GitProviderContract, VerifiesDeploymentRepositoryIdentity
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

    public ?string $remoteRepositoryIdentity = '42';

    public ?Throwable $repositoryIdentityFailure = null;

    public int $repositoryIdentityCalls = 0;

    public string $deployStatus = 'success';

    public ?PullRequestData $existingPullRequest = null;

    public bool $failBranchLookup = false;

    public int $openPullRequestFailures = 0;

    public string $composerContent = '{"require":{"php":"^8.3"}}';

    /** When true, a commit to the default branch replaces composer.json, as a real repository would. */
    public bool $keepsCommittedComposer = false;

    /** The default branch head while keepsCommittedComposer models a real repository. */
    public string $headSha = 'branch-commit-sha';

    /** @var array<string, string> head SHA of branches that already exist */
    public array $branchHeads = [];

    /** @var array<string, PullRequestData> pull requests opened through this fake, by head branch */
    public array $openedPullRequests = [];

    /** @var list<PullRequestData> open pull requests the repository already has */
    public array $otherOpenPullRequests = [];

    /** HTTP status the provider answers branch creation with, to model branch protection. */
    public ?int $createBranchRefusalStatus = null;

    public string $createBranchRefusalBody = '{"message":"Protected branch update failed"}';

    /** @var array<string, string> composer.json content at a branch name or commit SHA */
    public array $composerContentAtRef = [];

    /** Runs once, after the first read of composer.json, to interleave another publish. */
    public ?Closure $afterFirstRead = null;

    #[Override]
    public function repositoryIdentity(DeploymentConnection $connection): ?string
    {
        $this->repositoryIdentityCalls++;

        if ($this->repositoryIdentityFailure instanceof Throwable) {
            throw $this->repositoryIdentityFailure;
        }

        return $this->remoteRepositoryIdentity;
    }

    #[Override]
    public function getFile(DeploymentConnection $conn, string $path, ?string $ref = null): RepoFile
    {
        $file = new RepoFile(
            path: $path,
            content: $ref !== null && array_key_exists($ref, $this->composerContentAtRef) ? $this->composerContentAtRef[$ref] : $this->composerContent,
            sha: 'composer-sha',
        );

        if ($this->afterFirstRead instanceof Closure) {
            $afterFirstRead = $this->afterFirstRead;
            $this->afterFirstRead = null;
            $afterFirstRead();
        }

        return $file;
    }

    #[Override]
    public function getBranchCommitSha(DeploymentConnection $conn, string $branch): string
    {
        if ($this->existingPullRequest?->headBranch === $branch && $this->existingPullRequest->headSha !== '') {
            return $this->existingPullRequest->headSha;
        }

        if (array_key_exists($branch, $this->branchHeads)) {
            return $this->branchHeads[$branch];
        }

        if ($this->failBranchLookup && $branch !== $conn->default_branch) {
            throw new RuntimeException('Provider branch lookup failed.');
        }

        if ($branch !== $conn->default_branch && collect($this->branches)->doesntContain('branch', $branch)) {
            throw DeploymentBranchNotFoundException::forBranch($branch);
        }

        if ($branch === $conn->default_branch) {
            return $this->headSha;
        }

        return 'branch-commit-sha';
    }

    /** Lands another change on the default branch, as a second publisher or a person would. */
    public function landOnDefaultBranch(string $composerContent): void
    {
        $this->composerContent = $composerContent;
        $this->headSha = 'landed-sha-' . (count($this->commits) + 1);
    }

    #[Override]
    public function commitFiles(DeploymentConnection $conn, string $branch, string $commitMessage, array $files, ?string $expectedHeadSha = null): string
    {
        if ($this->keepsCommittedComposer && $branch === $conn->default_branch && $expectedHeadSha !== null && $expectedHeadSha !== $this->headSha) {
            throw DeploymentBranchMovedException::forBranch($branch);
        }

        $this->commits[] = [
            'branch' => $branch,
            'message' => $commitMessage,
            'files' => $files,
        ];

        if ($this->keepsCommittedComposer && $branch === $conn->default_branch) {
            foreach ($files as $file) {
                if ($file->path === 'composer.json' && is_string($file->content)) {
                    $this->composerContent = $file->content;
                }
            }

            $this->headSha = count($this->commits) === 1 ? 'commit-sha' : 'commit-sha-' . count($this->commits);

            return $this->headSha;
        }

        if ($branch !== $conn->default_branch) {
            // Pull request branches keep what was committed, as a real repository would.
            $sha = count($this->commits) === 1 ? 'commit-sha' : 'commit-sha-' . count($this->commits);
            $this->branchHeads[$branch] = $sha;

            foreach ($files as $file) {
                if ($file->path === 'composer.json') {
                    $this->composerContentAtRef[$sha] = $file->content;
                }
            }

            return $sha;
        }

        return 'commit-sha';
    }

    #[Override]
    public function createBranch(DeploymentConnection $conn, string $branchName, string $fromCommitSha): void
    {
        if ($this->createBranchRefusalStatus !== null) {
            throw new RequestException(new Response(new Psr7Response($this->createBranchRefusalStatus, [], $this->createBranchRefusalBody)));
        }

        $this->branches[] = [
            'branch' => $branchName,
            'from' => $fromCommitSha,
        ];
    }

    #[Override]
    public function openPullRequest(DeploymentConnection $conn, string $headBranch, string $title, string $body): PullRequestData
    {
        if ($this->openPullRequestFailures > 0) {
            $this->openPullRequestFailures--;

            throw new RuntimeException('Provider refused the pull request.');
        }

        $id = 123 + count($this->openedPullRequests);

        return $this->openedPullRequests[$headBranch] = new PullRequestData(
            id: $id,
            url: 'https://github.test/pull/' . $id,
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
        foreach ([$this->existingPullRequest, $this->openedPullRequests[$headBranch] ?? null, ...$this->otherOpenPullRequests] as $pullRequest) {
            if ($pullRequest instanceof PullRequestData && $pullRequest->headBranch === $headBranch) {
                return $pullRequest;
            }
        }

        return null;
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
