<?php

declare(strict_types=1);

use Capell\Deployments\Actions\RefreshDeploymentPublicationStatusAction;
use Capell\Deployments\Enums\InstallPolicy;
use Capell\Deployments\Models\DeploymentConnection;
use Capell\Deployments\Models\DeploymentPublication;
use Capell\Deployments\Services\GitProvider\GitHubProvider;
use Capell\Deployments\Tests\Fixtures\Autoload\FakeComposerPublisher;

it('requests auto merge when initially pending checks later pass and only once', function (): void {
    $provider = new FakeComposerPublisher;
    $provider->deployStatus = 'pending';
    app()->instance(GitHubProvider::class, $provider);
    $connection = DeploymentConnection::factory()->github()->create(['install_policy' => InstallPolicy::PullRequestAutoMerge]);
    $publication = DeploymentPublication::query()->create([
        'deployment_connection_id' => $connection->id,
        'provider' => $connection->provider,
        'repo_owner' => $connection->repo_owner,
        'repo_name' => $connection->repo_name,
        'composer_package' => 'capell/example',
        'commit_sha' => 'commit-sha',
        'pull_request_id' => 123,
        'status' => 'pending',
        'dry_run' => false,
    ]);

    RefreshDeploymentPublicationStatusAction::run($publication, $connection);
    expect($provider->autoMergedPullRequestIds)->toBe([]);
    $provider->deployStatus = 'success';
    $this->travel(6)->minutes();
    RefreshDeploymentPublicationStatusAction::run($publication->refresh(), $connection);
    RefreshDeploymentPublicationStatusAction::run($publication->refresh(), $connection);

    expect($provider->autoMergedPullRequestIds)->toBe([123])
        ->and($publication->refresh()->status)->toBe('success');
});

it('does not request auto merge for evidence belonging to a previous PR head', function (): void {
    $provider = new FakeComposerPublisher;
    app()->instance(GitHubProvider::class, $provider);
    $connection = DeploymentConnection::factory()->github()->create(['install_policy' => InstallPolicy::PullRequestAutoMerge]);
    $publication = DeploymentPublication::query()->create([
        'deployment_connection_id' => $connection->id, 'provider' => $connection->provider,
        'repo_owner' => $connection->repo_owner, 'repo_name' => $connection->repo_name,
        'composer_package' => 'capell/example', 'commit_sha' => 'old-head', 'pull_request_id' => 123,
        'status' => 'pending', 'dry_run' => false,
    ]);
    RefreshDeploymentPublicationStatusAction::run($publication, $connection);
    expect($provider->autoMergedPullRequestIds)->toBe([]);
});

it('refuses to poll or merge a publication from another connection', function (): void {
    $provider = new FakeComposerPublisher;
    app()->instance(GitHubProvider::class, $provider);
    $connection = DeploymentConnection::factory()->github()->create();
    $publication = new DeploymentPublication;
    $publication->forceFill(['deployment_connection_id' => $connection->id + 1, 'commit_sha' => 'commit-sha', 'status' => 'pending']);
    expect(fn () => RefreshDeploymentPublicationStatusAction::run($publication, $connection))->toThrow(LogicException::class);
    expect($provider->deployStatusCommitShas)->toBe([])->and($provider->autoMergedPullRequestIds)->toBe([]);
});
