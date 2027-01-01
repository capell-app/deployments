<?php

declare(strict_types=1);

namespace Capell\Deployments\Services\GitProvider;

use Capell\Deployments\Contracts\GitProviderContract;
use Capell\Deployments\Data\PullRequestData;
use Capell\Deployments\Data\RepoFile;
use Capell\Deployments\Exceptions\DeploymentBranchMovedException;
use Capell\Deployments\Exceptions\DeploymentBranchNotFoundException;
use Capell\Deployments\Models\DeploymentConnection;
use Illuminate\Http\Client\PendingRequest;
use Illuminate\Http\Client\RequestException;
use Override;
use RuntimeException;

final class GitHubProvider extends AbstractGitProvider implements GitProviderContract, VerifiesDeploymentRepositoryIdentity
{
    #[Override]
    public function repositoryIdentity(DeploymentConnection $connection): ?string
    {
        $response = $this->client($connection)
            ->withOptions(['allow_redirects' => false])
            ->retry(1, 0, throw: false)
            ->timeout(min(3, $this->httpTimeout()))
            ->connectTimeout(2)
            ->get('/repos/' . rawurlencode($connection->repo_owner) . '/' . rawurlencode($connection->repo_name));
        $id = $response->json('id');
        $coordinate = $response->json('full_name');

        return $response->successful() && is_int($id) && $id > 0
            && is_string($coordinate) && strcasecmp($coordinate, $connection->repoCoordinate()) === 0
            ? (string) $id
            : null;
    }

    public function getFile(DeploymentConnection $conn, string $path, ?string $ref = null): RepoFile
    {
        $response = $this->client($conn)
            ->retry(2, 200, throw: false)
            ->get(sprintf('/repos/%s/%s/contents/%s', $conn->repo_owner, $conn->repo_name, $path), $ref !== null ? ['ref' => $ref] : [])
            ->throw()
            ->json();

        $rawContent = str_replace(["\n", "\r", ' '], '', $response['content']);
        $decodedContent = base64_decode($rawContent, strict: true);

        return new RepoFile(
            path: $path,
            content: $decodedContent !== false ? $decodedContent : '',
            sha: $response['sha'],
        );
    }

    public function getBranchCommitSha(DeploymentConnection $conn, string $branch): string
    {
        try {
            $branchData = $this->client($conn)
                ->retry(2, 200, throw: false)
                ->get(sprintf('/repos/%s/%s/branches/%s', $conn->repo_owner, $conn->repo_name, $branch))
                ->throw()
                ->json();
        } catch (RequestException $requestException) {
            if ($requestException->response->status() === 404) {
                throw DeploymentBranchNotFoundException::forBranch($branch);
            }

            throw $requestException;
        }

        return (string) $branchData['commit']['sha'];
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
        $client = $this->client($conn);
        $owner = $conn->repo_owner;
        $repo = $conn->repo_name;

        if ($expectedHeadSha !== null) {
            // Build on the commit the files were read at. The ref update below
            // is not forced, so it fails if the branch has moved past it.
            $commitData = $client
                ->retry(2, 200, throw: false)
                ->get(sprintf('/repos/%s/%s/git/commits/%s', $owner, $repo, $expectedHeadSha))
                ->throw()
                ->json();

            $latestSha = $expectedHeadSha;
            $treeSha = data_get($commitData, 'tree.sha');

            throw_unless(is_string($treeSha), RuntimeException::class, 'GitHub returned no tree for the expected head commit.');
        } else {
            $branchData = $client
                ->retry(2, 200, throw: false)
                ->get(sprintf('/repos/%s/%s/branches/%s', $owner, $repo, $branch))
                ->throw()
                ->json();

            $latestSha = $branchData['commit']['sha'];
            $treeSha = $branchData['commit']['commit']['tree']['sha'];
        }

        $treeItems = [];

        foreach ($files as $repoFile) {
            $blobResponse = $client
                ->post(sprintf('/repos/%s/%s/git/blobs', $owner, $repo), [
                    'content' => $repoFile->content,
                    'encoding' => 'utf-8',
                ])
                ->throw()
                ->json();

            $treeItems[] = [
                'path' => $repoFile->path,
                'mode' => '100644',
                'type' => 'blob',
                'sha' => $blobResponse['sha'],
            ];
        }

        $newTree = $client
            ->post(sprintf('/repos/%s/%s/git/trees', $owner, $repo), [
                'base_tree' => $treeSha,
                'tree' => $treeItems,
            ])
            ->throw()
            ->json();

        $newCommit = $client
            ->post(sprintf('/repos/%s/%s/git/commits', $owner, $repo), [
                'message' => $commitMessage,
                'tree' => $newTree['sha'],
                'parents' => [$latestSha],
            ])
            ->throw()
            ->json();

        $commitSha = $newCommit['sha'];

        try {
            $client
                ->patch(sprintf('/repos/%s/%s/git/refs/heads/%s', $owner, $repo, $branch), [
                    'sha' => $commitSha,
                    'force' => false,
                ])
                ->throw();
        } catch (RequestException $requestException) {
            if ($expectedHeadSha !== null
                && $requestException->response->status() === 422
                && str_contains(mb_strtolower($requestException->response->body()), 'fast forward')) {
                throw DeploymentBranchMovedException::forBranch($branch, $requestException);
            }

            throw $requestException;
        }

        return $commitSha;
    }

    public function createBranch(DeploymentConnection $conn, string $branchName, string $fromCommitSha): void
    {
        $this->client($conn)
            ->post(sprintf('/repos/%s/%s/git/refs', $conn->repo_owner, $conn->repo_name), [
                'ref' => 'refs/heads/' . $branchName,
                'sha' => $fromCommitSha,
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
            ->post(sprintf('/repos/%s/%s/pulls', $conn->repo_owner, $conn->repo_name), [
                'title' => $title,
                'body' => $body,
                'head' => $headBranch,
                'base' => $conn->default_branch,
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
            ->get(sprintf('/repos/%s/%s/pulls', $conn->repo_owner, $conn->repo_name), [
                'state' => 'open',
                'head' => sprintf('%s:%s', $conn->repo_owner, $headBranch),
            ])
            ->throw()
            ->json();
        $preferred = $this->preferDefaultBase($this->responseList($response), 'base.ref', $conn->default_branch);

        return $preferred === null ? null : $this->pullRequestDataFromResponse($preferred);
    }

    public function enableAutoMerge(DeploymentConnection $conn, int|string $pullRequestId): void
    {
        $nodeIdQuery = <<<'GRAPHQL'
            query($owner: String!, $name: String!, $number: Int!) {
                repository(owner: $owner, name: $name) {
                    pullRequest(number: $number) {
                        id
                    }
                }
            }
            GRAPHQL;

        $nodeIdResponse = $this->graphqlClient($conn)
            ->post('/graphql', [
                'query' => $nodeIdQuery,
                'variables' => [
                    'owner' => $conn->repo_owner,
                    'name' => $conn->repo_name,
                    'number' => (int) $pullRequestId,
                ],
            ])
            ->throw()
            ->json();

        $this->assertNoGraphqlErrors($nodeIdResponse);

        $pullRequestNodeId = $nodeIdResponse['data']['repository']['pullRequest']['id'];

        $autoMergeMutation = <<<'GRAPHQL'
            mutation($id: ID!) {
                enablePullRequestAutoMerge(input: { pullRequestId: $id, mergeMethod: SQUASH }) {
                    pullRequest {
                        number
                    }
                }
            }
            GRAPHQL;

        $mutationResponse = $this->graphqlClient($conn)
            ->post('/graphql', [
                'query' => $autoMergeMutation,
                'variables' => [
                    'id' => $pullRequestNodeId,
                ],
            ])
            ->throw()
            ->json();

        $this->assertNoGraphqlErrors($mutationResponse);
    }

    public function getPullRequest(DeploymentConnection $conn, int|string $pullRequestId): PullRequestData
    {
        $response = $this->client($conn)
            ->retry(2, 200, throw: false)
            ->get(sprintf('/repos/%s/%s/pulls/%s', $conn->repo_owner, $conn->repo_name, $pullRequestId))
            ->throw()
            ->json();
        $response = $this->responseMap($response);

        return $this->pullRequestDataFromResponse($response);
    }

    public function closePullRequest(DeploymentConnection $conn, int|string $pullRequestId): void
    {
        $this->client($conn)
            ->patch(sprintf('/repos/%s/%s/pulls/%s', $conn->repo_owner, $conn->repo_name, $pullRequestId), [
                'state' => 'closed',
            ])
            ->throw();
    }

    #[Override]
    public function getDeployStatus(DeploymentConnection $conn, string $commitSha): string
    {
        $path = sprintf('/repos/%s/%s/commits/%s', $conn->repo_owner, $conn->repo_name, $commitSha);
        $checks = $this->evidencePages($this->client($conn), $path . '/check-runs', 'github', 'check_runs', 'total_count');
        $statuses = $this->evidencePages($this->client($conn), $path . '/status', 'github', 'statuses', 'total_count');

        foreach ($checks['items'] as $check) {
            if (in_array($check['conclusion'] ?? null, ['failure', 'cancelled', 'timed_out', 'action_required', 'stale', 'startup_failure'], true)) {
                return 'failure';
            }
        }

        foreach ($statuses['items'] as $status) {
            if (in_array($status['state'] ?? null, ['failure', 'error'], true)) {
                return 'failure';
            }
        }

        if (! $checks['complete'] || ! $statuses['complete'] || ($checks['items'] === [] && $statuses['items'] === [])) {
            return 'pending';
        }

        foreach ($checks['items'] as $check) {
            // GitHub treats neutral and skipped conclusions as passing for required
            // checks, so an optional or path-filtered check never blocks a merge.
            if (($check['status'] ?? null) !== 'completed' || ! in_array($check['conclusion'] ?? null, ['success', 'neutral', 'skipped'], true)) {
                return 'pending';
            }
        }

        foreach ($statuses['items'] as $status) {
            if (($status['state'] ?? null) !== 'success') {
                return 'pending';
            }
        }

        // Neutral and skipped checks never block, but they prove nothing either:
        // at least one check or status must actually have passed.
        $passed = array_filter($checks['items'], static fn (array $check): bool => $check['conclusion'] === 'success') !== []
            || $statuses['items'] !== [];

        return $passed ? 'success' : 'pending';
    }

    private function client(DeploymentConnection $conn): PendingRequest
    {
        return $this->http
            ->baseUrl('https://api.github.com')
            ->withToken($conn->usableAccessToken())
            ->withHeader('Accept', 'application/vnd.github+json')
            ->withHeader('X-GitHub-Api-Version', '2022-11-28')
            ->retry(2, 200, throw: false)
            ->timeout($this->httpTimeout())
            ->connectTimeout(5);
    }

    private function graphqlClient(DeploymentConnection $conn): PendingRequest
    {
        return $this->http
            ->baseUrl('https://api.github.com')
            ->withToken($conn->usableAccessToken())
            ->withHeader('Accept', 'application/vnd.github+json')
            ->withHeader('X-GitHub-Api-Version', '2022-11-28')
            ->retry(2, 200, throw: false)
            ->timeout($this->httpTimeout())
            ->connectTimeout(5);
    }

    /**
     * @param  array<string, mixed>  $json
     */
    private function assertNoGraphqlErrors(array $json): void
    {
        if (isset($json['errors']) && is_array($json['errors']) && $json['errors'] !== []) {
            $messages = array_map(
                static fn (array $error): string => (string) ($error['message'] ?? 'unknown error'),
                $json['errors'],
            );

            throw new RuntimeException('GitHub GraphQL error: ' . implode('; ', $messages));
        }
    }

    /** @param array<string, mixed> $response */
    private function pullRequestDataFromResponse(array $response): PullRequestData
    {
        return new PullRequestData(
            id: $response['number'],
            url: $response['html_url'],
            state: $response['state'],
            headBranch: $response['head']['ref'],
            baseBranch: $response['base']['ref'],
            headSha: $response['head']['sha'],
            // GitHub's list of pull requests has only the date of the merge.
            merged: (bool) ($response['merged'] ?? (($response['merged_at'] ?? null) !== null)),
        );
    }
}
