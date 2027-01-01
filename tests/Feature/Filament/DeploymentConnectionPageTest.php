<?php

declare(strict_types=1);

use Capell\Admin\Enums\NavigationGroupEnum;
use Capell\Deployments\Actions\ConnectDeploymentAction;
use Capell\Deployments\Enums\GitProviderType;
use Capell\Deployments\Filament\Pages\DeploymentConnectionPage;
use Capell\Deployments\Jobs\RefreshDeploymentPublicationStatusJob;
use Capell\Deployments\Models\DeploymentConnection;
use Capell\Deployments\Models\DeploymentPublication;
use Capell\Deployments\Services\GitProvider\GitHubProvider;
use Capell\Deployments\Tests\Fixtures\Autoload\FakeComposerPublisher;
use Capell\Deployments\Tests\Support\CreatesGlobalActor;
use Capell\Tests\Support\Concerns\CreatesAdminUser;
use Filament\Notifications\Notification;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Facades\Schema;
use Livewire\Livewire;
use Spatie\Permission\Models\Permission;
use Symfony\Component\HttpKernel\Exception\HttpException;

uses(CreatesAdminUser::class, CreatesGlobalActor::class);

function deploymentConnectionPageModelKey(Model $model): int
{
    $key = $model->getKey();

    if (! is_int($key)) {
        throw new RuntimeException('Expected deployment test model to have an integer key.');
    }

    return $key;
}

it('registers the deployment connection page at its public admin path', function (): void {
    expect(DeploymentConnectionPage::getSlug())->toBe('deployments/deployment-connection');
});

it('returns a Filament compatible navigation icon', function (): void {
    expect(DeploymentConnectionPage::getNavigationIcon())->not->toBeNull();
});

it('uses clear deployment repository navigation labels', function (): void {
    expect(DeploymentConnectionPage::getNavigationLabel())->toBe('Deployment Repository')
        ->and(DeploymentConnectionPage::getNavigationGroup())->toBe(NavigationGroupEnum::Developer)
        ->and((new DeploymentConnectionPage)->getTitle())->toBe('Deployment Repository');
});

it('builds provider oauth urls from named callback routes', function (): void {
    Permission::findOrCreate('Manage:DeploymentConnectionPage', 'web');
    test()->actingAs($this->globalActorWith('Manage:DeploymentConnectionPage'));

    config()->set('capell-deployments.oauth.github.client_id', 'github-client-id');
    config()->set('capell-deployments.oauth.gitlab.client_id', 'gitlab-client-id');
    config()->set('capell-deployments.oauth.bitbucket.client_id', 'bitbucket-client-id');

    $page = new DeploymentConnectionPage;
    $page->repoOwner = 'capell';
    $page->repoName = 'app';

    expect($page->getGitHubOAuthUrl())->toContain(urlencode(route('capell-deployments.oauth.github')))
        ->and($page->getGitLabOAuthUrl())->toContain(urlencode(route('capell-deployments.oauth.gitlab')))
        ->and($page->getBitbucketOAuthUrl())->toContain('client_id=bitbucket-client-id')
        ->and($page->getGitHubOAuthUrl())->toContain('state=')
        ->and($page->getGitLabOAuthUrl())->toContain('state=')
        ->and($page->getBitbucketOAuthUrl())->toContain('state=');
});

it('requires repository coordinates before building oauth urls', function (): void {
    Permission::findOrCreate('Manage:DeploymentConnectionPage', 'web');
    test()->actingAs($this->globalActorWith('Manage:DeploymentConnectionPage'));

    config()->set('capell-deployments.oauth.github.client_id', 'github-client-id');

    expect(fn (): string => (new DeploymentConnectionPage)->getGitHubOAuthUrl())
        ->toThrow(HttpException::class);
});

it('disables connect providers until repository and oauth client configuration are present', function (): void {
    Permission::findOrCreate('Manage:DeploymentConnectionPage', 'web');
    test()->actingAs($this->globalActorWith('Manage:DeploymentConnectionPage'));

    config()->set('capell-deployments.oauth.github.client_id', 'github-client-id');
    config()->set('capell-deployments.oauth.gitlab.client_id');
    config()->set('capell-deployments.oauth.bitbucket.client_id');

    $page = new DeploymentConnectionPage;

    expect(collect($page->getConnectProviders())->pluck('url')->all())->toBe([null, null, null]);

    $page->repoOwner = 'capell';
    $page->repoName = 'app';

    $providers = $page->getConnectProviders();

    expect($providers[0]['url'])->toContain('github.com/login/oauth/authorize')
        ->and($providers[1]['url'])->toBeNull()
        ->and($providers[1]['disabledReason'])->toContain('GitLab');
});

it('does not fail when the deployment connections table has not been migrated yet', function (): void {
    Schema::dropIfExists('deployment_connections');

    expect((new DeploymentConnectionPage)->getConnections())->toBe([]);
});

it('limits access to users with the deployment connection page permission', function (): void {
    Permission::findOrCreate('View:DeploymentConnectionPage', 'web');
    Permission::findOrCreate('Manage:DeploymentConnectionPage', 'web');

    expect(DeploymentConnectionPage::canAccess())->toBeFalse();

    test()->actingAsUser();

    expect(DeploymentConnectionPage::canAccess())->toBeFalse();

    test()->actingAs(test()->createUserWithPermission('View:DeploymentConnectionPage'));

    expect(DeploymentConnectionPage::canAccess())->toBeTrue();

    test()->actingAs($this->globalActorWith('Manage:DeploymentConnectionPage'));

    expect(DeploymentConnectionPage::canAccess())->toBeTrue()
        ->and(DeploymentConnectionPage::canManageConnections())->toBeTrue();
});

it('hides connection mutation controls from read-only viewers', function (): void {
    Permission::findOrCreate('View:DeploymentConnectionPage', 'web');
    $user = test()->createUserWithPermission('View:DeploymentConnectionPage');
    $connection = DeploymentConnection::factory()->github()->create(['is_active' => true]);

    test()->actingAs($user);

    Livewire::test(DeploymentConnectionPage::class)
        ->assertSee($connection->repoCoordinate())
        ->assertDontSee(__('capell-deployments::plugins.deployment_connection.connect_github'))
        ->assertDontSee(__('capell-deployments::plugins.deployment_connection.disconnect'));

    expect(function () use ($connection): void {
        (new DeploymentConnectionPage)->disconnect(deploymentConnectionPageModelKey($connection));
    })
        ->toThrow(HttpException::class);

    expect(DeploymentConnection::query()->whereKey($connection->getKey())->exists())->toBeTrue();
});

it('keeps a site-scoped manager from managing connections that belong to every site', function (): void {
    Permission::findOrCreate('Manage:DeploymentConnectionPage', 'web');
    $connection = DeploymentConnection::factory()->github()->create(['is_active' => true]);
    $siteManager = test()->createUserWithPermission('Manage:DeploymentConnectionPage');
    test()->actingAs($siteManager);

    expect(DeploymentConnectionPage::canManageConnections())->toBeFalse()
        ->and(DeploymentConnectionPage::canAccess())->toBeFalse()
        ->and(fn () => (new DeploymentConnectionPage)->disconnect(deploymentConnectionPageModelKey($connection)))->toThrow(HttpException::class)
        ->and(fn () => (new DeploymentConnectionPage)->saveConnectionSettings(deploymentConnectionPageModelKey($connection)))->toThrow(HttpException::class);

    expect(DeploymentConnection::query()->whereKey($connection->getKey())->where('is_active', true)->exists())->toBeTrue();
});

it('allows connection managers to disconnect active connections', function (): void {
    Permission::findOrCreate('Manage:DeploymentConnectionPage', 'web');
    $connection = DeploymentConnection::factory()->github()->create(['is_active' => true]);

    test()->actingAs($this->globalActorWith('Manage:DeploymentConnectionPage'));

    $publication = DeploymentPublication::query()->create([
        'deployment_connection_id' => $connection->id,
        'provider' => $connection->provider,
        'repo_owner' => $connection->repo_owner,
        'repo_name' => $connection->repo_name,
        'composer_package' => 'capell/kept-history',
        'commit_sha' => 'commit-sha',
        'status' => 'success',
        'dry_run' => false,
    ]);

    (new DeploymentConnectionPage)->disconnect(deploymentConnectionPageModelKey($connection));

    $disconnected = DeploymentConnection::query()->whereKey($connection->getKey())->first();

    expect($disconnected)->not->toBeNull()
        ->and($disconnected?->is_active)->toBeFalse()
        ->and($disconnected?->access_token_encrypted)->toBe('')
        ->and($disconnected?->refresh_token_encrypted)->toBeNull()
        ->and(DeploymentPublication::query()->whereKey($publication->getKey())->exists())->toBeTrue()
        ->and((new DeploymentConnectionPage)->getConnections())->toBe([]);
});

it('queues stale provider status refreshes instead of making provider requests while rendering', function (): void {
    Queue::fake();
    $connection = DeploymentConnection::factory()->github()->create(['is_active' => true]);
    $publication = DeploymentPublication::query()->create([
        'deployment_connection_id' => $connection->id,
        'provider' => $connection->provider,
        'repo_owner' => $connection->repo_owner,
        'repo_name' => $connection->repo_name,
        'composer_package' => 'capell/status-refresh',
        'commit_sha' => 'commit-sha',
        'status' => 'pending',
        'dry_run' => false,
        'status_checked_at' => null,
    ]);

    $publications = (new DeploymentConnectionPage)->getRecentPublications($connection);

    expect($publications->pluck('id')->all())->toBe([$publication->getKey()]);
    Queue::assertPushed(
        RefreshDeploymentPublicationStatusJob::class,
        fn (RefreshDeploymentPublicationStatusJob $job): bool => $job->publicationId === $publication->getKey(),
    );
});

it('allows connection managers to cancel unverified pull request publications', function (string $status): void {
    Permission::findOrCreate('Manage:DeploymentConnectionPage', 'web');
    $provider = new FakeComposerPublisher;
    app()->instance(GitHubProvider::class, $provider);
    $connection = DeploymentConnection::factory()->github()->create(['is_active' => true]);
    $publication = DeploymentPublication::query()->create([
        'deployment_connection_id' => $connection->id,
        'provider' => $connection->provider,
        'repo_owner' => $connection->repo_owner,
        'repo_name' => $connection->repo_name,
        'composer_package' => 'capell/cancel-me',
        'constraint' => '^0.0',
        'branch_name' => 'capell/add-extension-cancel-me',
        'commit_sha' => 'commit-sha',
        'pull_request_id' => 789,
        'pull_request_url' => 'https://github.test/pull/789',
        'status' => $status,
        'check_evidence_version' => null,
        'dry_run' => false,
        'status_checked_at' => null,
    ]);

    $this->actingAs($this->globalActorWith('Manage:DeploymentConnectionPage'));

    $page = new DeploymentConnectionPage;
    expect($page->canCancelPublication($publication))->toBeTrue();

    $page->cancelPublication(
        deploymentConnectionPageModelKey($connection),
        deploymentConnectionPageModelKey($publication),
    );

    expect($publication->refresh()->status)->toBe('cancelled')
        ->and($provider->closedPullRequestIds)->toBe([789]);
})->with(['pending', 'success']);

it('names repository check evidence separately from runtime deployment in the publication UI', function (): void {
    $this->actingAsAdmin();
    Queue::fake();
    DeploymentConnection::factory()->github()->create(['is_active' => true]);
    Livewire::test(DeploymentConnectionPage::class)
        ->assertSee(__('capell-deployments::plugins.deployment_connection.checks_evidence'));
});

it('queues legacy successes for revalidation and displays them as pending', function (): void {
    Queue::fake();
    $connection = DeploymentConnection::factory()->github()->create(['is_active' => true]);
    $publication = DeploymentPublication::query()->create([
        'deployment_connection_id' => $connection->id, 'provider' => $connection->provider,
        'repo_owner' => $connection->repo_owner, 'repo_name' => $connection->repo_name,
        'composer_package' => 'capell/legacy', 'commit_sha' => 'legacy-sha', 'status' => 'success',
        'dry_run' => false, 'status_checked_at' => now(),
    ]);
    $publications = (new DeploymentConnectionPage)->getRecentPublications($connection);
    expect($publications->first()?->statusLabel())->toBe(__('capell-deployments::plugins.deployment_connection.publish_statuses.pending'));
    Queue::assertPushed(RefreshDeploymentPublicationStatusJob::class, fn (RefreshDeploymentPublicationStatusJob $job): bool => $job->publicationId === $publication->getKey());
    $publication->forceFill(['check_evidence_version' => DeploymentPublication::CHECK_EVIDENCE_VERSION])->save();
    expect($publication->refresh()->statusLabel())->toBe(__('capell-deployments::plugins.deployment_connection.publish_statuses.success'))
        ->and($publication->needsEvidenceRefresh())->toBeFalse();
});

it('keeps terminal and dry-run publications unavailable for cancellation', function (string $status, ?int $evidenceVersion, bool $dryRun): void {
    Permission::findOrCreate('Manage:DeploymentConnectionPage', 'web');
    $this->actingAs($this->globalActorWith('Manage:DeploymentConnectionPage'));
    $publication = new DeploymentPublication([
        'pull_request_id' => 789,
        'status' => $status,
        'check_evidence_version' => $evidenceVersion,
        'dry_run' => $dryRun,
    ]);

    expect((new DeploymentConnectionPage)->canCancelPublication($publication))->toBeFalse();
})->with([
    'verified success' => ['success', DeploymentPublication::CHECK_EVIDENCE_VERSION, false],
    'cancelled' => ['cancelled', null, false],
    'dry-run status' => ['dry_run', null, true],
    'dry-run legacy success' => ['success', null, true],
    'dry-run pending' => ['pending', null, true],
]);

it('carries the chosen branch into the oauth state and refuses an unsafe branch name', function (): void {
    Permission::findOrCreate('Manage:DeploymentConnectionPage', 'web');
    test()->actingAs($this->globalActorWith('Manage:DeploymentConnectionPage'));
    config()->set('capell-deployments.oauth.github.client_id', 'github-client-id');

    $page = new DeploymentConnectionPage;
    $page->repoOwner = 'capell';
    $page->repoName = 'app';
    $page->defaultBranch = 'release/1.x';
    $page->getGitHubOAuthUrl();

    expect(session('capell-deployments.oauth_state.github.default_branch'))->toBe('release/1.x');

    foreach (['../main', 'bad branch', 'topic..x', '-delete', 'ends/', 'a.lock', 'a/.b', 'a.lock/b', 'a/.lock'] as $branch) {
        $page->defaultBranch = $branch;

        expect($page->getConnectProviders()[0]['url'])->toBeNull()
            ->and($page->getConnectProviders()[0]['disabledReason'])->toBe(__('capell-deployments::plugins.deployment_connection.branch_invalid'))
            ->and(fn (): string => $page->getGitHubOAuthUrl())->toThrow(HttpException::class);
    }
});

it('warns when more than one repository is connected', function (): void {
    $page = new DeploymentConnectionPage;

    expect($page->hasMultipleConnections())->toBeFalse();

    foreach (['one', 'two'] as $name) {
        Http::fake(['api.github.com/repos/capell/' . $name => Http::response(['id' => 1, 'full_name' => 'capell/' . $name])]);
        ConnectDeploymentAction::run(GitProviderType::GitHub, 'capell', $name, 'token-' . $name);
    }

    expect((new DeploymentConnectionPage)->hasMultipleConnections())->toBeTrue();
});

it('does not warn about a disconnected repository, because the publisher counts active connections only', function (): void {
    DeploymentConnection::factory()->github()->create(['is_active' => true]);
    DeploymentConnection::factory()->github()->create(['is_active' => false, 'repo_name' => 'retired']);

    expect((new DeploymentConnectionPage)->hasMultipleConnections())->toBeFalse();
});

it('is neither listed nor opened while deployments are switched off', function (): void {
    Permission::findOrCreate('Manage:DeploymentConnectionPage', 'web');
    test()->actingAs($this->globalActorWith('Manage:DeploymentConnectionPage'));
    expect(DeploymentConnectionPage::canAccess())->toBeTrue();

    config()->set('capell-deployments.enabled', false);

    expect(DeploymentConnectionPage::canAccess())->toBeFalse();
    Livewire::test(DeploymentConnectionPage::class)->assertForbidden();
});

it('says so when the Git host does not close the pull request of a cancelled publication', function (): void {
    Permission::findOrCreate('Manage:DeploymentConnectionPage', 'web');
    Http::fake(['api.github.com/*' => Http::response([], 500)]);
    $connection = DeploymentConnection::factory()->github()->create(['is_active' => true]);
    $publication = DeploymentPublication::query()->create([
        'deployment_connection_id' => $connection->id,
        'provider' => $connection->provider,
        'repo_owner' => $connection->repo_owner,
        'repo_name' => $connection->repo_name,
        'composer_package' => 'capell/cancel-me',
        'constraint' => '^0.0',
        'branch_name' => 'capell/add-extension-cancel-me',
        'commit_sha' => 'commit-sha',
        'pull_request_id' => 789,
        'pull_request_url' => 'https://github.test/pull/789',
        'status' => 'pending',
        'check_evidence_version' => null,
        'dry_run' => false,
        'status_checked_at' => null,
    ]);

    $this->actingAs($this->globalActorWith('Manage:DeploymentConnectionPage'));

    (new DeploymentConnectionPage)->cancelPublication(
        deploymentConnectionPageModelKey($connection),
        deploymentConnectionPageModelKey($publication),
    );

    Notification::assertNotified(__('capell-deployments::plugins.deployment_connection.cancel_failed'));
    expect($publication->refresh()->status)->toBe('pending');
});
