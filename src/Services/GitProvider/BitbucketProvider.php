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
use Illuminate\Support\Facades\Log;
use Override;

final class BitbucketProvider extends AbstractGitProvider implements GitProviderContract, VerifiesDeploymentRepositoryIdentity
{
    #[Override]
    public function repositoryIdentity(DeploymentConnection $connection): ?string
    {
        $response = $this->client($connection)
            ->withOptions(['allow_redirects' => false])
            ->retry(1, 0, throw: false)
            ->timeout(min(3, $this->httpTimeout()))
            ->connectTimeout(2)
            ->get('/repositories/' . rawurlencode($connection->repo_owner) . '/' . rawurlencode($connection->repo_name));
        $id = $response->json('uuid');
        $coordinate = $response->json('full_name');

        return $response->successful() && is_string($id) && preg_match('/^\{[0-9a-f]{8}-(?:[0-9a-f]{4}-){3}[0-9a-f]{12}\}$/iD', $id) === 1
            && is_string($coordinate) && strcasecmp($coordinate, $connection->repoCoordinate()) === 0
            ? (string) $id
            : null;
    }

    public function getFile(DeploymentConnection $conn, string $path, ?string $ref = null): RepoFile
    {
        $content = $this->client($conn)
            ->retry(2, 200, throw: false)
            ->get(sprintf(
                '/repositories/%s/%s/src/%s/%s',
                $conn->repo_owner,
                $conn->repo_name,
                $ref ?? $conn->default_branch,
                $path,
            ))
            ->throw()
            ->body();

        return new RepoFile(
            path: $path,
            content: $content,
            sha: '',
        );
    }

    public function getBranchCommitSha(DeploymentConnection $conn, string $branch): string
    {
        try {
            $branchData = $this->client($conn)
                ->retry(2, 200, throw: false)
                ->get(sprintf('/repositories/%s/%s/refs/branches/%s', $conn->repo_owner, $conn->repo_name, $branch))
                ->throw()
                ->json();
        } catch (RequestException $requestException) {
            if ($requestException->response->status() === 404) {
                throw DeploymentBranchNotFoundException::forBranch($branch);
            }

            throw $requestException;
        }

        return (string) $branchData['target']['hash'];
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
        $owner = $conn->repo_owner;
        $repo = $conn->repo_name;

        $request = $this->client($conn)
            ->asMultipart()
            ->attach('message', $commitMessage)
            ->attach('branch', $branch);

        if ($expectedHeadSha !== null) {
            // Bitbucket answers 409 when the branch head is no longer this parent.
            $request = $request->attach('parents', $expectedHeadSha);
        }

        foreach ($files as $repoFile) {
            $request = $request->attach($repoFile->path, $repoFile->content);
        }

        try {
            $request->post(sprintf('/repositories/%s/%s/src', $owner, $repo))->throw();
        } catch (RequestException $requestException) {
            if ($expectedHeadSha !== null && $requestException->response->status() === 409) {
                throw DeploymentBranchMovedException::forBranch($branch, $requestException);
            }

            throw $requestException;
        }

        $branchData = $this->client($conn)
            ->retry(2, 200, throw: false)
            ->get(sprintf('/repositories/%s/%s/refs/branches/%s', $owner, $repo, $branch))
            ->throw()
            ->json();

        return $branchData['target']['hash'];
    }

    public function createBranch(DeploymentConnection $conn, string $branchName, string $fromCommitSha): void
    {
        $this->client($conn)
            ->post(sprintf('/repositories/%s/%s/refs/branches', $conn->repo_owner, $conn->repo_name), [
                'name' => $branchName,
                'target' => ['hash' => $fromCommitSha],
            ])
            ->throw();
    }

    public function openPullRequest(
        DeploymentConnection $conn,
        string $headBranch,
        string $title,
        string $body,
    ): PullRequestData {
        $response = $this->client($conn)
            ->post(sprintf('/repositories/%s/%s/pullrequests', $conn->repo_owner, $conn->repo_name), [
                'title' => $title,
                'description' => $body,
                'source' => ['branch' => ['name' => $headBranch]],
                'destination' => ['branch' => ['name' => $conn->default_branch]],
                'close_source_branch' => true,
            ])
            ->throw()
            ->json();
        $response = $this->responseMap($response);

        return $this->pullRequestDataFromResponse($response);
    }

    public function findOpenPullRequestForBranch(DeploymentConnection $conn, string $headBranch): ?PullRequestData
    {
        $response = $this->client($conn)
            ->retry(2, 200, throw: false)
            ->get(sprintf('/repositories/%s/%s/pullrequests', $conn->repo_owner, $conn->repo_name), [
                'q' => sprintf('source.branch.name="%s" AND state="OPEN"', $headBranch),
            ])
            ->throw()
            ->json();
        $response = $this->responseMap($response);

        // Only pull requests from this repository's own branch: a fork can use
        // the same branch name.
        $repository = mb_strtolower(sprintf('%s/%s', $conn->repo_owner, $conn->repo_name));
        $pullRequests = array_values(array_filter(
            $this->responseList($response['values'] ?? []),
            static fn (array $pullRequest): bool => ! is_string($fullName = data_get($pullRequest, 'source.repository.full_name'))
                || mb_strtolower($fullName) === $repository,
        ));

        $preferred = $this->preferDefaultBase($pullRequests, 'destination.branch.name', $conn->default_branch);

        return $preferred === null ? null : $this->pullRequestDataFromResponse($preferred);
    }

    public function enableAutoMerge(DeploymentConnection $conn, int|string $pullRequestId): void
    {
        Log::warning('BitbucketProvider: auto-merge is not natively supported by Bitbucket Cloud.', [
            'repo' => $conn->repoCoordinate(),
            'pull_request_id' => $pullRequestId,
        ]);
    }

    public function getPullRequest(DeploymentConnection $conn, int|string $pullRequestId): PullRequestData
    {
        $response = $this->client($conn)
            ->retry(2, 200, throw: false)
            ->get(sprintf('/repositories/%s/%s/pullrequests/%s', $conn->repo_owner, $conn->repo_name, $pullRequestId))
            ->throw()
            ->json();
        $response = $this->responseMap($response);

        return $this->pullRequestDataFromResponse($response);
    }

    public function closePullRequest(DeploymentConnection $conn, int|string $pullRequestId): void
    {
        $this->client($conn)
            ->post(sprintf('/repositories/%s/%s/pullrequests/%s/decline', $conn->repo_owner, $conn->repo_name, $pullRequestId))
            ->throw();
    }

    #[Override]
    public function getDeployStatus(DeploymentConnection $conn, string $commitSha): string
    {
        $evidence = $this->evidencePages($this->client($conn), sprintf('/repositories/%s/%s/commit/%s/statuses', $conn->repo_owner, $conn->repo_name, $commitSha), 'bitbucket', 'values', 'size');
        $statuses = $evidence['items'];

        foreach ($statuses as $status) {
            if (in_array($status['state'] ?? null, ['FAILED', 'STOPPED'], true)) {
                return 'failure';
            }
        }

        if ($statuses === [] || ! $evidence['complete']) {
            return 'pending';
        }

        foreach ($statuses as $status) {
            if (($status['state'] ?? null) !== 'SUCCESSFUL') {
                return 'pending';
            }
        }

        return 'success';
    }

    private function client(DeploymentConnection $conn): PendingRequest
    {
        $conn = RefreshProviderTokenAction::run($conn);

        return $this->http
            ->baseUrl('https://api.bitbucket.org/2.0')
            ->withToken($conn->usableAccessToken())
            ->retry(2, 200, throw: false)
            ->timeout($this->httpTimeout())
            ->connectTimeout(5);
    }

    /** @param array<string, mixed> $response */
    private function pullRequestDataFromResponse(array $response): PullRequestData
    {
        return new PullRequestData(
            id: $response['id'],
            url: $response['links']['html']['href'],
            state: strtolower((string) $response['state']),
            headBranch: $response['source']['branch']['name'],
            baseBranch: $response['destination']['branch']['name'],
            headSha: $response['source']['commit']['hash'],
            merged: $response['state'] === 'MERGED',
        );
    }
}
