<?php

declare(strict_types=1);

use Capell\Deployments\Actions\RefreshDeploymentPublicationStatusAction;
use Capell\Deployments\Models\DeploymentConnection;
use Capell\Deployments\Models\DeploymentPublication;
use Capell\Deployments\Services\GitProvider\GitProviderFactory;
use Illuminate\Http\Client\RequestException;
use Illuminate\Support\Facades\Http;

it('requires affirmative complete repository check evidence', function (string $provider, array $body, string $expected): void {
    Http::preventStrayRequests();
    Http::fake(['*/status' => Http::response(['total_count' => 0, 'statuses' => []]), '*' => Http::response($body, 200, $provider === 'gitlab' ? ['X-Total' => (string) count($body)] : [])]);
    $connection = DeploymentConnection::factory()->{$provider}()->create();
    $publication = DeploymentPublication::query()->create([
        'provider' => $connection->provider,
        'repo_owner' => $connection->repo_owner,
        'repo_name' => $connection->repo_name,
        'composer_package' => 'capell/example',
        'dry_run' => false,
        'deployment_connection_id' => $connection->getKey(),
        'commit_sha' => 'evidence-sha',
        'status' => 'pending',
        'status_checked_at' => null,
    ]);

    expect(resolve(GitProviderFactory::class)->for($connection)->getDeployStatus($connection, 'evidence-sha'))->toBe($expected);
    RefreshDeploymentPublicationStatusAction::run($publication, $connection);
    expect($publication->refresh()->status)->toBe($expected);
})->with([
    'github absent' => ['github', [], 'pending'],
    'github empty' => ['github', ['check_runs' => []], 'pending'],
    'github cancelled' => ['github', ['check_runs' => [['status' => 'completed', 'conclusion' => 'cancelled']]], 'failure'],
    'github timed out' => ['github', ['check_runs' => [['status' => 'completed', 'conclusion' => 'timed_out']]], 'failure'],
    'github only skipped' => ['github', ['total_count' => 1, 'check_runs' => [['status' => 'completed', 'conclusion' => 'skipped']]], 'pending'],
    'github only neutral' => ['github', ['total_count' => 1, 'check_runs' => [['status' => 'completed', 'conclusion' => 'neutral']]], 'pending'],
    'github skipped and neutral beside a pass' => ['github', ['total_count' => 3, 'check_runs' => [['status' => 'completed', 'conclusion' => 'success'], ['status' => 'completed', 'conclusion' => 'skipped'], ['status' => 'completed', 'conclusion' => 'neutral']]], 'success'],
    'github action required' => ['github', ['check_runs' => [['status' => 'completed', 'conclusion' => 'action_required']]], 'failure'],
    'github unknown' => ['github', ['check_runs' => [['status' => 'completed', 'conclusion' => 'future_state']]], 'pending'],
    'github incomplete' => ['github', ['check_runs' => [['status' => 'queued', 'conclusion' => 'success']]], 'pending'],
    'github missing status' => ['github', ['check_runs' => [['conclusion' => 'success']]], 'pending'],
    'github unseen checks' => ['github', ['total_count' => 2, 'check_runs' => [['status' => 'completed', 'conclusion' => 'success']]], 'pending'],
    'github malformed item' => ['github', ['check_runs' => [['status' => 'completed', 'conclusion' => 'success'], 'unreadable']], 'pending'],
    'github missing count' => ['github', ['check_runs' => [['status' => 'completed', 'conclusion' => 'success']]], 'pending'],
    'github accepted' => ['github', ['total_count' => 1, 'check_runs' => [['status' => 'completed', 'conclusion' => 'success']]], 'success'],
    'gitlab empty' => ['gitlab', [], 'pending'],
    'gitlab cancelled' => ['gitlab', [['status' => 'canceled']], 'failure'],
    'gitlab only skipped' => ['gitlab', [['status' => 'skipped']], 'pending'],
    'gitlab skipped beside a pass' => ['gitlab', [['status' => 'success'], ['status' => 'skipped']], 'success'],
    'gitlab unknown' => ['gitlab', [['status' => 'future_state']], 'pending'],
    'gitlab incomplete' => ['gitlab', [['status' => 'running'], ['status' => 'success']], 'pending'],
    'gitlab malformed item' => ['gitlab', [['status' => 'success'], 'unreadable'], 'pending'],
    'gitlab accepted' => ['gitlab', [['status' => 'success']], 'success'],
    'bitbucket absent' => ['bitbucket', [], 'pending'],
    'bitbucket empty' => ['bitbucket', ['values' => []], 'pending'],
    'bitbucket stopped' => ['bitbucket', ['values' => [['state' => 'STOPPED']]], 'failure'],
    'bitbucket unknown' => ['bitbucket', ['values' => [['state' => 'future_state']]], 'pending'],
    'bitbucket incomplete' => ['bitbucket', ['values' => [['state' => 'INPROGRESS'], ['state' => 'SUCCESSFUL']]], 'pending'],
    'bitbucket unseen checks' => ['bitbucket', ['next' => 'https://example.test/next', 'values' => [['state' => 'SUCCESSFUL']]], 'pending'],
    'bitbucket malformed item' => ['bitbucket', ['values' => [['state' => 'SUCCESSFUL'], 'unreadable']], 'pending'],
    'bitbucket accepted' => ['bitbucket', ['size' => 1, 'values' => [['state' => 'SUCCESSFUL']]], 'success'],
]);

it('does not accept unavailable repository evidence', function (string $provider): void {
    Http::preventStrayRequests();
    Http::fake(['*' => Http::response([], 503)]);
    $connection = DeploymentConnection::factory()->{$provider}()->create();
    expect(fn (): string => resolve(GitProviderFactory::class)->for($connection)->getDeployStatus($connection, 'unavailable'))
        ->toThrow(RequestException::class);
})->with(['github', 'gitlab', 'bitbucket']);

it('does not accept unseen GitLab status pages', function (): void {
    Http::preventStrayRequests();
    Http::fake(['*' => Http::response([['status' => 'success']], 200, ['X-Next-Page' => '2'])]);
    $connection = DeploymentConnection::factory()->gitlab()->create();
    expect(resolve(GitProviderFactory::class)->for($connection)->getDeployStatus($connection, 'paginated'))->toBe('pending');
});

it('marks publications whose checks stay pending past the time limit as timed out', function (): void {
    config()->set('capell-deployments.pending_timeout_hours', 24);
    Http::fake(['api.github.com/*' => Http::response(['total_count' => 0, 'check_runs' => [], 'statuses' => []])]);

    $connection = DeploymentConnection::factory()->github()->create();
    $publication = DeploymentPublication::query()->create([
        'deployment_connection_id' => $connection->id,
        'provider' => $connection->provider,
        'repo_owner' => $connection->repo_owner,
        'repo_name' => $connection->repo_name,
        'composer_package' => 'capell/stuck',
        'commit_sha' => 'stuck-sha',
        'status' => 'pending',
        'dry_run' => false,
        'status_checked_at' => null,
    ]);

    RefreshDeploymentPublicationStatusAction::run($publication, $connection);
    expect($publication->refresh()->status)->toBe('pending');

    $this->travel(25)->hours();

    RefreshDeploymentPublicationStatusAction::run($publication, $connection);

    expect($publication->refresh()->status)->toBe('timed_out')
        ->and($publication->needsEvidenceRefresh())->toBeFalse()
        ->and($publication->statusLabel())->toBe(__('capell-deployments::plugins.deployment_connection.publish_statuses.timed_out'));
});
