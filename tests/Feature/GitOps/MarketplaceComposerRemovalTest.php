<?php

declare(strict_types=1);

use Capell\Admin\Data\Extensions\ExtensionRemovalRequestData;
use Capell\Core\Actions\RemovePackageAction;
use Capell\Core\Enums\PackageTypeEnum;
use Capell\Core\Facades\CapellCore;
use Capell\Deployments\Actions\PrepareComposerRequirementRemovalCommitAction;
use Capell\Deployments\Actions\PublishComposerRequirementRemovalAction;
use Capell\Deployments\Data\RepoFile;
use Capell\Deployments\Enums\InstallPolicy;
use Capell\Deployments\Models\DeploymentConnection;
use Capell\Deployments\Models\DeploymentPublication;
use Capell\Deployments\Models\DeploymentPublicationAuthorization;
use Capell\Deployments\Services\GitProvider\GitHubProvider;
use Capell\Deployments\Support\DeploymentsMarketplaceComposerRemovalAuthorizer;
use Capell\Deployments\Tests\Fixtures\Autoload\FakeComposerPublisher;
use Capell\Marketplace\Actions\RunPostOperationHealthCheckAction;
use Capell\Marketplace\Contracts\MarketplaceComposerRunner;
use Capell\Marketplace\Data\MarketplaceComposerRemovalRequestData;
use Capell\Marketplace\Data\MarketplaceHealthCheckResultData;
use Capell\Marketplace\Enums\MarketplaceHealthProbeOutcome;
use Capell\Marketplace\Jobs\RunMarketplaceUninstallAttemptJob;
use Capell\Marketplace\Models\MarketplaceInstallAttempt;
use Capell\Marketplace\Support\MarketplaceComposerChangePublisherRegistry;
use Capell\Marketplace\Support\MarketplaceExtensionRemovalCoordinator;
use Capell\Tests\Fixtures\Models\User;
use Capell\Tests\Support\Concerns\CreatesAdminUser;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Support\Facades\Notification;
use Illuminate\Support\Facades\Queue;
use Spatie\Permission\Models\Permission;
use Spatie\Permission\Models\Role;

uses(CreatesAdminUser::class);

const REMOVAL_PACKAGE = 'capell-app/removal-example';

beforeEach(function (): void {
    Permission::findOrCreate('Manage:DeploymentConnectionPage', 'web');
    Role::findOrCreate('super_admin', 'web');

    $this->gitProvider = new FakeComposerPublisher;
    $this->gitProvider->keepsCommittedComposer = true;
    $this->gitProvider->composerContent = json_encode(['require' => ['php' => '^8.3', REMOVAL_PACKAGE => '^1.0', 'capell-app/other' => '^2.0']], JSON_THROW_ON_ERROR);
    app()->instance(GitHubProvider::class, $this->gitProvider);

    CapellCore::registerPackage(REMOVAL_PACKAGE, PackageTypeEnum::Plugin, version: '1.0.0');
    CapellCore::markPackageInstalled(REMOVAL_PACKAGE);
    RemovePackageAction::mock()->shouldReceive('handle')->andReturnUsing(fn (string $name): array => [
        'package' => $name, 'status' => 'removed', 'message' => 'removed', 'output' => '', 'cache_cleared' => true,
    ]);
    // The real health check boots a fresh `artisan` subprocess, which this suite does not ask about; Core's Marketplace tests stub it the same way.
    app()->instance(RunPostOperationHealthCheckAction::class, new class
    {
        public function handle(int $budgetSeconds): MarketplaceHealthCheckResultData
        {
            return new MarketplaceHealthCheckResultData(
                bootProbe: MarketplaceHealthProbeOutcome::Passed,
                httpProbe: MarketplaceHealthProbeOutcome::Skipped,
            );
        }
    });
    Notification::fake();
    config()->set('capell.release_root_mode', 'mutable');
    // A host that can uninstall extensions itself, which is what queues an uninstall at all.
    config()->set('capell.server_side_tooling', true);
    // The release-root guards refuse a root reached through a symlink. The attestation sweep runs this suite in a skeleton
    // copy under the system temporary directory, which macOS reaches through /var; resolve it so the location cannot matter.
    $releaseRoot = realpath(base_path());
    throw_unless(is_string($releaseRoot), RuntimeException::class, 'The test application root cannot be resolved.');
    app()->setBasePath($releaseRoot);
    config()->set('queue.connections.deployments_test_queue', ['driver' => 'null', 'retry_after' => 900]);
    config()->set('capell-marketplace.marketplace.operations_queue_connection', 'deployments_test_queue');
});

function removalActor(): User
{
    $user = User::factory()->create();
    $user->givePermissionTo('Manage:DeploymentConnectionPage');
    $user->assignRole('super_admin');

    return $user;
}

/**
 * Queues a real Marketplace uninstall as the signed-in actor, then drops the
 * session as a queue worker would have none.
 *
 * @return array{MarketplaceInstallAttempt, RunMarketplaceUninstallAttemptJob}
 */
function queueExtensionUninstall(User $actor): array
{
    test()->actingAs($actor);
    $queue = Queue::fake()->serializeAndRestore();
    $outcome = (new MarketplaceExtensionRemovalCoordinator)->queue(new ExtensionRemovalRequestData(
        composerName: REMOVAL_PACKAGE,
        packageNames: [REMOVAL_PACKAGE],
        deletePackage: true,
        deleteData: false,
        extensionSlug: 'removal-example',
        extensionName: 'Removal Example',
        kind: 'plugin',
    ));

    expect($outcome->accepted)->toBeTrue($outcome->title . ': ' . $outcome->body);
    $job = $queue->pushed(RunMarketplaceUninstallAttemptJob::class)->sole();
    throw_unless($job instanceof RunMarketplaceUninstallAttemptJob, RuntimeException::class);
    auth()->logout();

    return [MarketplaceInstallAttempt::query()->latest('id')->firstOrFail(), $job];
}

function runQueuedUninstall(RunMarketplaceUninstallAttemptJob $job): void
{
    $job->handle(resolve(MarketplaceComposerRunner::class));
}

/** @return array<mixed, mixed> */
function composerRequirements(FakeComposerPublisher $provider): array
{
    $composer = json_decode($provider->composerContent, associative: true, flags: JSON_THROW_ON_ERROR);
    assert(is_array($composer) && is_array($composer['require']));

    return $composer['require'];
}

it('publishes the requirement removal once when a Marketplace extension is uninstalled', function (): void {
    DeploymentConnection::factory()->github()->create(['install_policy' => InstallPolicy::DirectCommit]);

    [$attempt, $job] = queueExtensionUninstall(removalActor());
    runQueuedUninstall($job);

    expect($this->gitProvider->commits)->toHaveCount(1)
        ->and($this->gitProvider->commits[0]['branch'])->toBe('main')
        ->and(composerRequirements($this->gitProvider))->toBe(['php' => '^8.3', 'capell-app/other' => '^2.0'])
        ->and(data_get($attempt->refresh()->deployment, 'status'))->toBe('published')
        ->and(data_get($attempt->deployment, 'type'))->toBe('commit')
        ->and(DeploymentPublication::query()->where('composer_package', REMOVAL_PACKAGE)->count())->toBe(1)
        ->and(DeploymentPublicationAuthorization::query()->sole()->consumed_at)->not->toBeNull();

    // The same approval cannot publish a second time.
    $request = new MarketplaceComposerRemovalRequestData((string) $attempt->id, [REMOVAL_PACKAGE], 'Removal Example', approvalId: 'whatever');
    expect(fn () => resolve(DeploymentsMarketplaceComposerRemovalAuthorizer::class)->remove($request))->toThrow(AuthorizationException::class)
        ->and($this->gitProvider->commits)->toHaveCount(1);
});

it('opens a pull request for the removal when the connection proposes changes', function (): void {
    DeploymentConnection::factory()->github()->create(['install_policy' => InstallPolicy::PullRequestManual]);

    [$attempt, $job] = queueExtensionUninstall(removalActor());
    runQueuedUninstall($job);

    expect($this->gitProvider->commits)->toHaveCount(1)
        ->and($this->gitProvider->commits[0]['branch'])->toStartWith('capell/remove-extension-')
        ->and(data_get($attempt->refresh()->deployment, 'type'))->toBe('pull_request')
        ->and(data_get($attempt->deployment, 'reference'))->toBe('https://github.test/pull/123');
});

it('reads again and keeps a concurrent change when the branch moves under the removal', function (): void {
    DeploymentConnection::factory()->github()->create(['install_policy' => InstallPolicy::DirectCommit]);
    [$attempt, $job] = queueExtensionUninstall(removalActor());

    $this->gitProvider->afterFirstRead = fn () => $this->gitProvider->landOnDefaultBranch(
        json_encode(['require' => ['php' => '^8.3', REMOVAL_PACKAGE => '^1.0', 'capell-app/other' => '^2.0', 'capell-app/landed' => '^3.0']], JSON_THROW_ON_ERROR),
    );
    runQueuedUninstall($job);

    expect($this->gitProvider->commits)->toHaveCount(1)
        ->and(composerRequirements($this->gitProvider))->toBe(['php' => '^8.3', 'capell-app/other' => '^2.0', 'capell-app/landed' => '^3.0'])
        ->and(data_get($attempt->refresh()->deployment, 'status'))->toBe('published');
});

it('refuses to overwrite a branch that keeps moving and lets the person retry', function (): void {
    DeploymentConnection::factory()->github()->create(['install_policy' => InstallPolicy::DirectCommit]);
    [$attempt, $job] = queueExtensionUninstall(removalActor());
    $before = $this->gitProvider->composerContent;

    // Every read is followed by another change landing before the commit.
    $landings = 0;
    $this->gitProvider->headSha = 'start';
    $this->gitProvider->afterFirstRead = $move = function () use (&$move, &$landings): void {
        $landings++;
        $this->gitProvider->landOnDefaultBranch($this->gitProvider->composerContent);
        $this->gitProvider->headSha = 'moved-' . $landings;
        $this->gitProvider->afterFirstRead = $move;
    };
    runQueuedUninstall($job);

    expect($this->gitProvider->commits)->toBe([])
        ->and($this->gitProvider->composerContent)->toBe($before)
        ->and(data_get($attempt->refresh()->deployment, 'status'))->toBe('failed')
        ->and(DeploymentPublicationAuthorization::query()->sole()->consumed_at)->toBeNull();
});

it('leaves the removal manual when no repository is connected, or several are', function (int $connections): void {
    if ($connections > 0) {
        DeploymentConnection::factory()->github()->create();
    }

    if ($connections > 1) {
        DeploymentConnection::factory()->gitlab()->create();
    }

    $authorizers = fn (): array => resolve(MarketplaceComposerChangePublisherRegistry::class)->removalAuthorizers();

    expect($authorizers())->toBe([]);

    [$attempt, $job] = queueExtensionUninstall(removalActor());
    runQueuedUninstall($job);

    expect($this->gitProvider->commits)->toBe([])
        ->and(DeploymentPublicationAuthorization::query()->count())->toBe(0)
        ->and(data_get($attempt->refresh()->deployment, 'fallback'))->not->toBe('published');
})->with([
    'no connection' => 0,
    'two connections' => 2,
]);

it('offers Marketplace the removal authoriser only while one connection is active', function (): void {
    expect(resolve(MarketplaceComposerChangePublisherRegistry::class)->removalAuthorizers())->toBe([]);

    DeploymentConnection::factory()->github()->create();

    expect(resolve(MarketplaceComposerChangePublisherRegistry::class)->removalAuthorizers())->toHaveCount(1)
        ->and(resolve(MarketplaceComposerChangePublisherRegistry::class)->removalAuthorizers()[0])->toBeInstanceOf(DeploymentsMarketplaceComposerRemovalAuthorizer::class);
});

it('keeps the removal manual for a site-scoped actor', function (): void {
    DeploymentConnection::factory()->github()->create();

    $siteScoped = test()->createUserWithPermission('Manage:DeploymentConnectionPage');
    assert($siteScoped instanceof User);

    [$attempt, $job] = queueExtensionUninstall($siteScoped);
    runQueuedUninstall($job);

    expect($this->gitProvider->commits)->toBe([])
        ->and(DeploymentPublicationAuthorization::query()->count())->toBe(0)
        ->and(data_get($attempt->refresh()->deployment, 'fallback'))->toBe('manual_requirement_removal')
        ->and($this->gitProvider->repositoryIdentityCalls)->toBe(0);
});

it('writes nothing when the actor loses the deployment permission before the worker runs', function (): void {
    DeploymentConnection::factory()->github()->create(['install_policy' => InstallPolicy::DirectCommit]);
    $actor = removalActor();
    [$attempt, $job] = queueExtensionUninstall($actor);

    $actor->revokePermissionTo('Manage:DeploymentConnectionPage');
    $actor->removeRole('super_admin');
    runQueuedUninstall($job);

    expect($this->gitProvider->commits)->toBe([])
        ->and(composerRequirements($this->gitProvider))->toHaveKey(REMOVAL_PACKAGE)
        ->and(data_get($attempt->refresh()->deployment, 'status'))->toBe('failed');
});

it('writes nothing when the connected repository changed after the approval', function (): void {
    $connection = DeploymentConnection::factory()->github()->create(['install_policy' => InstallPolicy::DirectCommit]);
    [$attempt, $job] = queueExtensionUninstall(removalActor());

    $connection->forceFill(['repo_name' => 'another-repository'])->save();
    runQueuedUninstall($job);

    expect($this->gitProvider->commits)->toBe([])
        ->and(data_get($attempt->refresh()->deployment, 'status'))->toBe('failed');
});

it('writes nothing when another repository now answers at the approved coordinate', function (): void {
    DeploymentConnection::factory()->github()->create(['install_policy' => InstallPolicy::DirectCommit]);
    [$attempt, $job] = queueExtensionUninstall(removalActor());

    // The approved repository was renamed or transferred away and a different one took its name.
    $this->gitProvider->remoteRepositoryIdentity = '99';
    runQueuedUninstall($job);

    expect($this->gitProvider->commits)->toBe([])
        ->and(DeploymentPublicationAuthorization::query()->sole()->consumed_at)->toBeNull()
        ->and(data_get($attempt->refresh()->deployment, 'status'))->toBe('failed');
});

it('leaves the removal manual when the provider cannot confirm the repository id', function (?Throwable $failure): void {
    DeploymentConnection::factory()->github()->create(['install_policy' => InstallPolicy::DirectCommit]);
    $this->gitProvider->remoteRepositoryIdentity = null;
    $this->gitProvider->repositoryIdentityFailure = $failure;

    [$attempt, $job] = queueExtensionUninstall(removalActor());
    runQueuedUninstall($job);

    expect($this->gitProvider->commits)->toBe([])
        ->and(DeploymentPublicationAuthorization::query()->count())->toBe(0)
        ->and(data_get($attempt->refresh()->deployment, 'fallback'))->not->toBe('published');
})->with([
    'no id in the answer' => [null],
    'provider unreachable' => [new ConnectionException('timed out')],
]);

it('removes only the named requirements and keeps an emptied require an object', function (): void {
    $file = new RepoFile('composer.json', '{"name":"acme/site","require":{"capell-app/a":"^1.0","capell-app/b":"^1.0"}}', 'sha');

    $patched = PrepareComposerRequirementRemovalCommitAction::run(['capell-app/a', 'capell-app/b'], $file);

    expect($patched->content)->toBe('{"name":"acme/site","require":{}}')
        ->and(json_decode($patched->content, associative: true))->toBe(['name' => 'acme/site', 'require' => []]);
});

it('reuses the branch an earlier failed attempt left instead of orphaning it', function (): void {
    $connection = DeploymentConnection::factory()->github()->create(['install_policy' => InstallPolicy::PullRequestManual]);

    // The branch is created and committed, then opening the pull request fails.
    $this->gitProvider->openPullRequestFailures = 1;
    expect(fn () => PublishComposerRequirementRemovalAction::run([REMOVAL_PACKAGE], $connection))->toThrow(RuntimeException::class);

    $result = PublishComposerRequirementRemovalAction::run([REMOVAL_PACKAGE], $connection);

    expect($this->gitProvider->branches)->toHaveCount(1)
        ->and($result->branchName)->toBe($this->gitProvider->branches[0]['branch'])
        ->and($result->branchName)->toBe(PublishComposerRequirementRemovalAction::branchNameFor(REMOVAL_PACKAGE))
        ->and($result->pullRequestUrl)->not->toBeNull()
        ->and($this->gitProvider->commits)->toHaveCount(1);
});

it('reuses a branch that was created but never committed to', function (): void {
    $connection = DeploymentConnection::factory()->github()->create(['install_policy' => InstallPolicy::PullRequestManual]);
    $branch = PublishComposerRequirementRemovalAction::branchNameFor(REMOVAL_PACKAGE);
    $this->gitProvider->branches[] = ['branch' => $branch, 'from' => $this->gitProvider->headSha];
    $this->gitProvider->branchHeads[$branch] = $this->gitProvider->headSha;

    $result = PublishComposerRequirementRemovalAction::run([REMOVAL_PACKAGE], $connection);

    expect($this->gitProvider->branches)->toHaveCount(1)
        ->and($result->branchName)->toBe($branch)
        ->and($this->gitProvider->commits)->toHaveCount(1);
});
