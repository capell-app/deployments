<?php

declare(strict_types=1);

use Capell\Deployments\Data\PullRequestData;
use Capell\Deployments\Data\RepoFile;
use Capell\Deployments\Exceptions\DeploymentBranchMovedException;
use Capell\Deployments\Models\DeploymentConnection;
use Capell\Deployments\Services\GitProvider\GitLabProvider;
use Illuminate\Http\Client\Request;
use Illuminate\Http\Client\RequestException;
use Illuminate\Support\Facades\Http;

it('reads a file from GitLab repo', function (): void {
    $conn = DeploymentConnection::factory()->gitlab()->create([
        'repo_owner' => 'acme', 'repo_name' => 'app',
        'access_token_encrypted' => 'glpat_test',
    ]);

    Http::fake([
        'gitlab.com/api/v4/projects/*/repository/files/*' => Http::response([
            'blob_id' => 'abc123',
            'content' => base64_encode('{"name":"acme/app"}'),
            'encoding' => 'base64',
        ]),
    ]);

    $file = resolve(GitLabProvider::class)->getFile($conn, 'composer.json');

    expect($file)->toBeInstanceOf(RepoFile::class);
    expect($file->content)->toBe('{"name":"acme/app"}');
    expect($file->sha)->toBe('abc123');
});

it('retries transient GitLab API failures when reading files', function (): void {
    $conn = DeploymentConnection::factory()->gitlab()->create([
        'repo_owner' => 'acme',
        'repo_name' => 'app',
        'access_token_encrypted' => 'glpat_test',
    ]);

    Http::fake([
        'gitlab.com/api/v4/projects/*/repository/files/*' => Http::sequence()
            ->push(['message' => 'temporary upstream failure'], 500)
            ->push([
                'blob_id' => 'abc123',
                'content' => base64_encode('{"name":"acme/app"}'),
                'encoding' => 'base64',
            ]),
    ]);

    $file = resolve(GitLabProvider::class)->getFile($conn, 'composer.json');

    expect($file->content)->toBe('{"name":"acme/app"}');
});

it('throws after GitLab read retries are exhausted', function (): void {
    $conn = DeploymentConnection::factory()->gitlab()->create([
        'repo_owner' => 'acme',
        'repo_name' => 'app',
        'access_token_encrypted' => 'glpat_test',
    ]);

    Http::fake([
        'gitlab.com/api/v4/projects/*/repository/files/*' => Http::sequence()
            ->push(['message' => 'temporary upstream failure'], 500)
            ->push(['message' => 'temporary upstream failure'], 500),
    ]);

    try {
        resolve(GitLabProvider::class)->getFile($conn, 'composer.json');
    } catch (RequestException) {
        Http::assertSentCount(2);

        return;
    }

    throw new RuntimeException('Expected GitLab file read to throw after retry exhaustion.');
});

it('does not retry mutating GitLab API requests', function (): void {
    $conn = DeploymentConnection::factory()->gitlab()->create([
        'repo_owner' => 'acme',
        'repo_name' => 'app',
        'access_token_encrypted' => 'glpat_test',
    ]);

    Http::fake([
        'gitlab.com/api/v4/projects/*/repository/commits' => Http::sequence()
            ->push(['message' => 'commit accepted but response failed'], 500)
            ->push(['id' => 'duplicate-commit'], 200),
    ]);

    try {
        resolve(GitLabProvider::class)->commitFiles(
            $conn,
            'main',
            'Update package',
            [new RepoFile('composer.json', '{"name":"acme/app"}', 'abc123')],
        );
    } catch (RequestException) {
        Http::assertSentCount(1);

        return;
    }

    throw new RuntimeException('Expected mutating GitLab request to throw without retrying.');
});

it('opens a merge request on GitLab', function (): void {
    $conn = DeploymentConnection::factory()->gitlab()->create([
        'repo_owner' => 'acme', 'repo_name' => 'app', 'default_branch' => 'main',
    ]);

    Http::fake([
        'gitlab.com/api/v4/projects/*/merge_requests' => Http::response([
            'iid' => 7,
            'web_url' => 'https://gitlab.com/acme/app/-/merge_requests/7',
            'state' => 'opened',
            'source_branch' => 'capell-install-foo',
            'target_branch' => 'main',
            'sha' => 'def789',
        ]),
    ]);

    $pr = resolve(GitLabProvider::class)->openPullRequest(
        $conn,
        'capell-install-foo',
        'Install capell/foo',
        'Auto-generated.',
    );

    expect($pr)->toBeInstanceOf(PullRequestData::class);
    expect($pr->id)->toBe(7);
    expect($pr->merged)->toBeFalse();

    Http::assertSent(fn (Request $request): bool => $request->method() === 'POST'
        && str_ends_with($request->url(), '/merge_requests')
        && $request['source_branch'] === 'capell-install-foo'
        && $request['target_branch'] === 'main');
});

it('enables auto-merge on GitLab MR', function (): void {
    $conn = DeploymentConnection::factory()->gitlab()->create([
        'repo_owner' => 'acme', 'repo_name' => 'app',
    ]);

    Http::fake([
        'gitlab.com/api/v4/projects/*/merge_requests/*' => Http::response(['iid' => 7]),
    ]);

    resolve(GitLabProvider::class)->enableAutoMerge($conn, 7);

    Http::assertSent(fn ($req): bool => str_contains((string) $req->body(), 'merge_when_pipeline_succeeds'));
});

it('requires non-empty complete GitLab commit statuses before reporting success', function (array $statuses, string $expected): void {
    Http::preventStrayRequests();
    $connection = DeploymentConnection::factory()->gitlab()->create();
    Http::fake([
        'gitlab.com/api/v4/projects/*/repository/commits/*/statuses*' => Http::response($statuses, 200, ['X-Total' => (string) count($statuses)]),
    ]);

    expect(resolve(GitLabProvider::class)->getDeployStatus($connection, 'commit-sha'))->toBe($expected);
    Http::assertSentCount(1);
})->with([
    'empty statuses remain pending' => [[], 'pending'],
    'verified statuses pass' => [[['id' => 1, 'status' => 'success']], 'success'],
]);

it('commits the requested files to GitLab without changing their contents', function (): void {
    $conn = DeploymentConnection::factory()->gitlab()->create(['repo_owner' => 'acme', 'repo_name' => 'app']);
    Http::fake(['gitlab.com/api/v4/projects/*/repository/commits' => Http::response(['id' => 'new-sha'])]);

    $sha = resolve(GitLabProvider::class)->commitFiles($conn, 'feature/package', 'Install package', [
        new RepoFile('composer.json', '{"require":{"capell-app/search":"^1.0"}}'),
    ]);

    expect($sha)->toBe('new-sha');
    Http::assertSent(fn (Request $request): bool => $request->method() === 'POST'
        && $request['branch'] === 'feature/package'
        && $request['commit_message'] === 'Install package'
        && $request['actions'] === [[
            'action' => 'update', 'file_path' => 'composer.json', 'content' => '{"require":{"capell-app/search":"^1.0"}}',
        ]]);
    Http::assertSentCount(1);
});

it('creates a GitLab branch from the supplied commit and closes the selected merge request', function (): void {
    $conn = DeploymentConnection::factory()->gitlab()->create(['repo_owner' => 'acme', 'repo_name' => 'app']);
    Http::fake(['*' => Http::response([])]);
    $provider = resolve(GitLabProvider::class);

    $provider->createBranch($conn, 'feature/package', 'base-sha');
    $provider->closePullRequest($conn, 7);

    Http::assertSent(fn (Request $request): bool => $request->method() === 'POST'
        && str_ends_with($request->url(), '/repository/branches')
        && $request['branch'] === 'feature/package'
        && $request['ref'] === 'base-sha');
    Http::assertSent(fn (Request $request): bool => $request->method() === 'PUT'
        && str_ends_with($request->url(), '/merge_requests/7')
        && $request['state_event'] === 'close');
    Http::assertSentCount(2);
});

it('finds an existing GitLab merge request for the requested branch', function (bool $exists): void {
    $conn = DeploymentConnection::factory()->gitlab()->create(['repo_owner' => 'acme', 'repo_name' => 'app', 'default_branch' => 'main']);
    Http::fake(['*' => Http::response($exists ? [[
        'iid' => 7, 'web_url' => 'https://gitlab.com/acme/app/-/merge_requests/7',
        'state' => 'opened', 'source_branch' => 'feature/package', 'target_branch' => 'main', 'sha' => 'head-sha',
    ]] : [])]);

    $request = resolve(GitLabProvider::class)->findOpenPullRequestForBranch($conn, 'feature/package');

    if ($exists) {
        expect($request)->toBeInstanceOf(PullRequestData::class)
            ->and($request?->id)->toBe(7)
            ->and($request?->headBranch)->toBe('feature/package')
            ->and($request?->baseBranch)->toBe('main')
            ->and($request?->headSha)->toBe('head-sha');
    } else {
        expect($request)->toBeNull();
    }

    Http::assertSent(fn (Request $request): bool => $request->method() === 'GET'
        && $request['state'] === 'opened'
        && $request['source_branch'] === 'feature/package'
        && ! isset($request['target_branch']));
})->with(['existing merge request' => [true], 'no merge request' => [false]]);

it('reads merged GitLab merge request details', function (): void {
    $conn = DeploymentConnection::factory()->gitlab()->create(['repo_owner' => 'acme', 'repo_name' => 'app']);
    Http::fake(['gitlab.com/api/v4/projects/*/merge_requests/7' => Http::response([
        'iid' => 7, 'web_url' => 'https://gitlab.com/acme/app/-/merge_requests/7',
        'state' => 'merged', 'source_branch' => 'feature/package', 'target_branch' => 'main', 'sha' => 'merged-sha',
    ])]);

    $request = resolve(GitLabProvider::class)->getPullRequest($conn, 7);

    expect($request->merged)->toBeTrue()
        ->and($request->state)->toBe('merged')
        ->and($request->headSha)->toBe('merged-sha')
        ->and($request->url)->toBe('https://gitlab.com/acme/app/-/merge_requests/7');
});

it('aggregates GitLab pipeline status with failure taking precedence', function (array $statuses, string $expected): void {
    $conn = DeploymentConnection::factory()->gitlab()->create(['repo_owner' => 'acme', 'repo_name' => 'app']);
    Http::fake(['gitlab.com/api/v4/projects/*/repository/commits/head-sha/statuses*' => Http::response($statuses, 200, ['X-Total' => (string) count($statuses)])]);

    expect(resolve(GitLabProvider::class)->getDeployStatus($conn, 'head-sha'))->toBe($expected);
    Http::assertSentCount(1);
})->with([
    'failed alongside running' => [[['status' => 'running'], ['status' => 'failed']], 'failure'],
    'running alongside success' => [[['status' => 'success'], ['status' => 'running']], 'pending'],
    'queued pipeline' => [[['status' => 'pending']], 'pending'],
    'all successful' => [[['status' => 'success']], 'success'],
    'empty statuses remain pending' => [[], 'pending'],
]);

it('sends the last commit of each file and refuses a GitLab file changed since it was read', function (): void {
    $conn = DeploymentConnection::factory()->gitlab()->create(['repo_owner' => 'acme', 'repo_name' => 'app']);
    Http::fake(['gitlab.com/api/v4/projects/*/repository/commits' => Http::response(['message' => 'You are attempting to update a file that has changed since you started editing it.'], 400)]);

    expect(fn (): string => resolve(GitLabProvider::class)->commitFiles($conn, 'main', 'Install package', [
        new RepoFile('composer.json', '{"require":{}}', lastCommitId: 'file-commit'),
    ], 'read-sha'))->toThrow(DeploymentBranchMovedException::class);

    Http::assertSent(fn (Request $request): bool => data_get($request->data(), 'actions.0.last_commit_id') === 'file-commit');
});

it('reads a GitLab file at the requested ref with its last commit', function (): void {
    $conn = DeploymentConnection::factory()->gitlab()->create(['repo_owner' => 'acme', 'repo_name' => 'app']);
    Http::fake(['gitlab.com/api/v4/projects/*/repository/files/*' => Http::response(['content' => base64_encode('{}'), 'blob_id' => 'blob', 'last_commit_id' => 'file-commit'])]);

    $file = resolve(GitLabProvider::class)->getFile($conn, 'composer.json', 'read-sha');

    expect($file->lastCommitId)->toBe('file-commit');
    Http::assertSent(fn (Request $request): bool => str_contains($request->url(), 'ref=read-sha'));
});

it('ignores GitLab merge requests from a fork with the same branch name', function (): void {
    $conn = DeploymentConnection::factory()->gitlab()->create(['repo_owner' => 'acme', 'repo_name' => 'app', 'default_branch' => 'main']);
    $mergeRequest = static fn (int $iid, int $sourceProject): array => [
        'iid' => $iid, 'web_url' => 'https://gitlab.com/acme/app/-/merge_requests/' . $iid, 'state' => 'opened',
        'source_branch' => 'capell/x', 'target_branch' => 'main', 'sha' => 'sha-' . $iid,
        'project_id' => 10, 'source_project_id' => $sourceProject,
    ];
    Http::fake(['*' => Http::response([$mergeRequest(1, 99), $mergeRequest(2, 10)])]);

    expect(resolve(GitLabProvider::class)->findOpenPullRequestForBranch($conn, 'capell/x')?->id)->toBe(2);
});
