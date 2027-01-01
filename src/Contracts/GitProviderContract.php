<?php

declare(strict_types=1);

namespace Capell\Deployments\Contracts;

use Capell\Deployments\Data\PullRequestData;
use Capell\Deployments\Data\RepoFile;
use Capell\Deployments\Models\DeploymentConnection;

interface GitProviderContract
{
    /**
     * Reads a file at a branch name or commit SHA; the default branch when
     * no ref is given.
     */
    public function getFile(DeploymentConnection $conn, string $path, ?string $ref = null): RepoFile;

    public function getBranchCommitSha(DeploymentConnection $conn, string $branch): string;

    /**
     * Commits the files to the branch. With an expected head SHA (the commit
     * the files were read at), the commit is refused with
     * DeploymentBranchMovedException when the branch has moved past it, so a
     * concurrent change is never overwritten.
     *
     * @param  array<int, RepoFile>  $files
     */
    public function commitFiles(
        DeploymentConnection $conn,
        string $branch,
        string $commitMessage,
        array $files,
        ?string $expectedHeadSha = null,
    ): string;

    public function createBranch(DeploymentConnection $conn, string $branchName, string $fromCommitSha): void;

    public function openPullRequest(
        DeploymentConnection $conn,
        string $headBranch,
        string $title,
        string $body,
    ): PullRequestData;

    /** The open pull request from this head branch, whatever its base branch. */
    public function findOpenPullRequestForBranch(DeploymentConnection $conn, string $headBranch): ?PullRequestData;

    /** Capell does not call this: a person merges each pull request. */
    public function enableAutoMerge(DeploymentConnection $conn, int|string $pullRequestId): void;

    public function getPullRequest(DeploymentConnection $conn, int|string $pullRequestId): PullRequestData;

    public function closePullRequest(DeploymentConnection $conn, int|string $pullRequestId): void;

    /** Returns 'success', 'failure', or 'pending' */
    public function getDeployStatus(DeploymentConnection $conn, string $commitSha): string;
}
