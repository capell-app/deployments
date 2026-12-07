<?php

declare(strict_types=1);

namespace Capell\Deployments\Services\GitProvider;

use Capell\Deployments\Actions\RefreshProviderTokenAction;
use Capell\Deployments\Contracts\GitProviderContract;
use Capell\Deployments\Data\PullRequestData;
use Capell\Deployments\Data\RepoFile;
use Capell\Deployments\Exceptions\DeploymentBranchMovedException;
use Capell\Deployments\Exceptions\DeploymentBranchNotFoundException;
use Capell\Deployments\Models\DeploymentConnection;
use Illuminate\Http\Client\PendingRequest;
use Illuminate\Http\Client\RequestException;
use Override;

final class GitLabProvider extends AbstractGitProvider implements GitProviderContract, VerifiesDeploymentRepositoryIdentity
{
    #[Override]
    public function repositoryIdentity(DeploymentConnection $connection): ?string
    {
        $response = $this->client($connection)
            ->withOptions(['allow_redirects' => false])
            ->retry(1, 0, throw: false)
            ->timeout(min(3, $this->httpTimeout()))
            ->connectTimeout(2)
            ->get('/projects/' . rawurlencode($connection->repoCoordinate()));
        $id = $response->json('id');
        $coordinate = $response->json('path_with_namespace');

        return $response->successful() && is_int($id) && $id > 0
            && is_string($coordinate) && strcasecmp($coordinate, $connection->repoCoordinate()) === 0
            ? (string) $id
            : null;
    }

    public function getFile(DeploymentConnection $conn, string $path, ?string $ref = null): RepoFile
    {
        $encodedProject = urlencode($conn->repoCoordinate());
        $encodedPath = rawurlencode($path);

        $response = $this->client($conn, retry: true)
            ->get(sprintf(
                '/projects/%s/repository/files/%s',
                $encodedProject,
                $encodedPath,
            ), ['ref' => $ref ?? $conn->default_branch])
            ->throw()
            ->json();

        $rawContent = str_replace(["\n", "\r", ' '], '', (string) $response['content']);
        $decoded = base64_decode($rawContent, strict: true);

        return new RepoFile(
            path: $path,
            content: $decoded !== false ? $decoded : '',
            sha: $response['blob_id'],
            lastCommitId: is_string($lastCommitId = data_get($response, 'last_commit_id')) ? $lastCommitId : null,
        );
    }

    public function getBranchCommitSha(DeploymentConnection $conn, string $branch): string
    {
        $encodedProject = urlencode($conn->repoCoordinate());
        $encodedBranch = rawurlencode($branch);

        try {
            $response = $this->client($conn, retry: true)
                ->get(sprintf('/projects/%s/repository/branches/%s', $encodedProject, $encodedBranch))
                ->throw()
                ->json();
        } catch (RequestException $requestException) {
            if ($requestException->response->status() === 404) {
                throw DeploymentBranchNotFoundException::forBranch($branch);
            }

            throw $requestException;
        }

        return (string) $response['commit']['id'];
    }

    /**
     * @param  array<int, RepoFile>  $files
     */
    public function commitFiles(
        DeploymentConnection $conn,
        string $branch,
        string $commitMessage,
        array $files,
        ?string $expectedHeadSha = null,
    ): string {
        $encodedProject = urlencode($conn->repoCoordinate());

        // GitLab refuses an update whose last_commit_id no longer matches the
        // file, so a change made since the read is never overwritten.
        $actions = array_map(fn (RepoFile $repoFile): array => array_filter([
            'action' => 'update',
            'file_path' => $repoFile->path,
            'content' => $repoFile->content,
            'last_commit_id' => $expectedHeadSha !== null ? $repoFile->lastCommitId : null,
        ], static fn (?string $value): bool => $value !== null), $files);

        try {
            $response = $this->client($conn)
                ->post(sprintf('/projects/%s/repository/commits', $encodedProject), [
                    'branch' => $branch,
                    'commit_message' => $commitMessage,
                    'actions' => $actions,
                ])
                ->throw()
                ->json();
        } catch (RequestException $requestException) {
            if ($expectedHeadSha !== null && in_array($requestException->response->status(), [400, 409], true)
                && str_contains(mb_strtolower($requestException->response->body()), 'changed since')) {
                throw DeploymentBranchMovedException::forBranch($branch, $requestException);
            }

            throw $requestException;
        }

        return $response['id'];
    }

    public function createBranch(DeploymentConnection $conn, string $branchName, string $fromCommitSha): void
    {
        $encodedProject = urlencode($conn->repoCoordinate());

        $this->client($conn)
            ->post(sprintf('/projects/%s/repository/branches', $encodedProject), [
                'branch' => $branchName,
                'ref' => $fromCommitSha,
            ])
            ->throw();
    }

    public function openPullRequest(
        DeploymentConnection $conn,
        string $headBranch,
        string $title,
        string $body,
    ): PullRequestData {
        $encodedProject = urlencode($conn->repoCoordinate());

        $response = $this->client($conn)
            ->post(sprintf('/projects/%s/merge_requests', $encodedProject), [
                'source_branch' => $headBranch,
                'target_branch' => $conn->default_branch,
                'title' => $title,
                'description' => $body,
                'remove_source_branch' => true,
            ])
            ->throw()
            ->json();
        $response = $this->responseMap($response);

        return $this->pullRequestDataFromResponse($response);
    }

    public function findOpenPullRequestForBranch(DeploymentConnection $conn, string $headBranch): ?PullRequestData
    {
        $encodedProject = urlencode($conn->repoCoordinate());

        $response = $this->client($conn, retry: true)
            ->get(sprintf('/projects/%s/merge_requests', $encodedProject), [
                'state' => 'opened',
                'source_branch' => $headBranch,
            ])
            ->throw()
            ->json();

        // Only merge requests from this project's own branch: a fork can use
        // the same branch name.
        $mergeRequests = array_values(array_filter(
            $this->responseList($response),
            static fn (array $mergeRequest): bool => ! isset($mergeRequest['source_project_id'], $mergeRequest['project_id'])
                || $mergeRequest['source_project_id'] === $mergeRequest['project_id'],
        ));

        $preferred = $this->preferDefaultBase($mergeRequests, 'target_branch', $conn->default_branch);

        return $preferred === null ? null : $this->pullRequestDataFromResponse($preferred);
    }

    public function enableAutoMerge(DeploymentConnection $conn, int|string $pullRequestId): void
    {
        $encodedProject = urlencode($conn->repoCoordinate());

        $this->client($conn)
            ->put(sprintf('/projects/%s/merge_requests/%s', $encodedProject, $pullRequestId), [
                'merge_when_pipeline_succeeds' => true,
            ])
            ->throw();
    }

    public function getPullRequest(DeploymentConnection $conn, int|string $pullRequestId): PullRequestData
    {
        $encodedProject = urlencode($conn->repoCoordinate());

        $response = $this->client($conn, retry: true)
            ->get(sprintf('/projects/%s/merge_requests/%s', $encodedProject, $pullRequestId))
            ->throw()
            ->json();
        $response = $this->responseMap($response);

        return $this->pullRequestDataFromResponse($response);
    }

    public function closePullRequest(DeploymentConnection $conn, int|string $pullRequestId): void
    {
        $encodedProject = urlencode($conn->repoCoordinate());

        $this->client($conn)
            ->put(sprintf('/projects/%s/merge_requests/%s', $encodedProject, $pullRequestId), [
                'state_event' => 'close',
            ])
            ->throw();
    }

    #[Override]
    public function getDeployStatus(DeploymentConnection $conn, string $commitSha): string
    {
        $evidence = $this->evidencePages($this->client($conn, retry: true), sprintf('/projects/%s/repository/commits/%s/statuses', urlencode($conn->repoCoordinate()), $commitSha), 'gitlab', null, null);
        $statuses = $evidence['items'];

        foreach ($statuses as $status) {
            if (in_array($status['status'] ?? null, ['failed', 'canceled'], true)) {
                return 'failure';
            }
        }

        if ($statuses === [] || ! $evidence['complete']) {
            return 'pending';
        }

        foreach ($statuses as $status) {
            // A job skipped by its rules does not fail the pipeline.
            if (! in_array($status['status'] ?? null, ['success', 'skipped'], true)) {
                return 'pending';
            }
        }

        // Skipped jobs never block, but at least one job must actually have passed.
        return array_filter($statuses, static fn (array $status): bool => $status['status'] === 'success') !== []
            ? 'success'
            : 'pending';
    }

    private function client(DeploymentConnection $conn, bool $retry = false): PendingRequest
    {
        $conn = RefreshProviderTokenAction::run($conn);

        $request = $this->http
            ->baseUrl('https://gitlab.com/api/v4')
            ->withHeader('PRIVATE-TOKEN', $conn->usableAccessToken())
            ->withHeader('Content-Type', 'application/json')
            ->timeout($this->httpTimeout())
            ->connectTimeout(5);

        if ($retry) {
            $request->retry(2, 200, throw: false);
        }

        return $request;
    }

    /** @param array<string, mixed> $response */
    private function pullRequestDataFromResponse(array $response): PullRequestData
    {
        return new PullRequestData(
            id: $response['iid'],
            url: $response['web_url'],
            state: $response['state'],
            headBranch: $response['source_branch'],
            baseBranch: $response['target_branch'],
            headSha: $response['sha'] ?? '',
            merged: $response['state'] === 'merged',
        );
    }
}
