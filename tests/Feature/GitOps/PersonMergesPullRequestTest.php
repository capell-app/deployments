<?php

declare(strict_types=1);

use Capell\Deployments\Actions\RefreshDeploymentPublicationStatusAction;
use Capell\Deployments\Enums\InstallPolicy;
use Capell\Deployments\Models\DeploymentConnection;
use Capell\Deployments\Models\DeploymentPublication;
use Capell\Deployments\Services\GitProvider\GitHubProvider;
use Capell\Deployments\Tests\Fixtures\Autoload\FakeComposerPublisher;
use Illuminate\Support\Facades\DB;

it('leaves an open pull request to a person when its checks pass', function (): void {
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

    expect($provider->autoMergedPullRequestIds)->toBe([])
        ->and($publication->refresh()->status)->toBe('success');
});

it('turns connections that merged by themselves into ones that wait for a person', function (): void {
    $merging = DeploymentConnection::factory()->github()->create(['install_policy' => InstallPolicy::PullRequestAutoMerge]);
    $direct = DeploymentConnection::factory()->gitlab()->create(['install_policy' => InstallPolicy::DirectCommit]);
    $migration = require dirname(__DIR__, 3) . '/database/migrations/2026_12_30_000001_open_pull_requests_by_default_in_deployments.php';

    $migration->up();
    DB::table('deployment_connections')->insert([
        'provider' => 'github', 'repo_owner' => 'acme', 'repo_name' => 'new', 'access_token_encrypted' => 'x',
    ]);

    expect($merging->refresh()->install_policy)->toBe(InstallPolicy::PullRequestManual)
        ->and($direct->refresh()->install_policy)->toBe(InstallPolicy::DirectCommit)
        ->and(DB::table('deployment_connections')->where('repo_name', 'new')->value('install_policy'))->toBe(InstallPolicy::PullRequestManual->value);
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
