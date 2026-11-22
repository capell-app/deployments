<?php

declare(strict_types=1);

use Capell\Deployments\Actions\CancelDeploymentPublicationAction;
use Capell\Deployments\Actions\RefreshDeploymentPublicationStatusAction;
use Capell\Deployments\Enums\InstallPolicy;
use Capell\Deployments\Models\DeploymentConnection;
use Capell\Deployments\Models\DeploymentPublication;
use Capell\Deployments\Services\GitProvider\GitHubProvider;
use Capell\Deployments\Tests\Fixtures\Autoload\FakeComposerPublisher;
use Capell\Marketplace\Actions\BuildMarketplaceInstallPolicyEvidenceAction;
use Capell\Marketplace\Actions\QueueMarketplaceInstallAttemptAction;
use Capell\Marketplace\Data\ExtensionAcquisitionData;
use Capell\Marketplace\Data\ExtensionListingData;
use Capell\Marketplace\Data\MarketplaceInstallActorData;
use Capell\Marketplace\Data\MarketplaceInstallEligibilityData;
use Capell\Marketplace\Enums\MarketplaceInstallFailureStage;
use Capell\Marketplace\Enums\MarketplaceInstallIntentStatus;
use Capell\Marketplace\Enums\MarketplaceInstallSource;
use Capell\Marketplace\Enums\MarketplaceInstallState;
use Capell\Marketplace\Models\MarketplaceInstallAttempt;
use Capell\Tests\Fixtures\Models\User;
use Illuminate\Support\Facades\Artisan;
use Spatie\Permission\Models\Permission;
use Spatie\Permission\Models\Role;

/*
 * A Marketplace install handed to Deployments waits for the site's deploy.
 * When the publication can never deploy (checks failed, checks never
 * finished, pull request closed) the waiting install must fail with that
 * reason instead of holding its package until the wait window expires.
 */

beforeEach(function (): void {
    Permission::findOrCreate('Manage:DeploymentConnectionPage', 'web');
    Role::findOrCreate('super_admin', 'web');

    $user = User::factory()->create();
    $user->givePermissionTo('Manage:DeploymentConnectionPage');
    $user->assignRole('super_admin');
    test()->actingAs($user);

    $this->gitProvider = new FakeComposerPublisher;
    $this->gitProvider->deployStatus = 'pending';
    app()->instance(GitHubProvider::class, $this->gitProvider);
    $this->connection = DeploymentConnection::factory()->github()->create(['install_policy' => InstallPolicy::PullRequestManual]);

    config()->set('queue.connections.deployments_test_queue', ['driver' => 'null']);
    config()->set('capell-marketplace.marketplace.operations_queue_connection', 'deployments_test_queue');
});

function queueAwaitedMarketplaceInstall(): MarketplaceInstallAttempt
{
    $listing = new ExtensionListingData(
        slug: 'example-awaited',
        name: 'Example Awaited',
        composerName: 'capell-app/example-awaited',
        kind: 'tool',
        description: null,
        priceCents: 0,
        isPaid: false,
        forkRepoUrl: null,
        productId: null,
        latestVersion: '2.1.0',
    );

    return QueueMarketplaceInstallAttemptAction::run(
        listing: $listing,
        acquisition: new ExtensionAcquisitionData(
            composerName: 'capell-app/example-awaited',
            versionConstraint: '^2.1',
            composerCommand: 'composer require capell-app/example-awaited:^2.1',
            repositoryUrl: null,
            purchaseUrl: null,
            requiresDeployment: true,
        ),
        eligibility: new MarketplaceInstallEligibilityData(state: MarketplaceInstallState::Authorized, canInstall: true),
        betaAcknowledged: false,
        policyEvidence: BuildMarketplaceInstallPolicyEvidenceAction::run($listing),
        actor: MarketplaceInstallActorData::system('deployments-test'),
        source: MarketplaceInstallSource::Programmatic,
        dispatch: false,
    )->refresh();
}

function awaitedPublicationFor(MarketplaceInstallAttempt $attempt): DeploymentPublication
{
    return DeploymentPublication::query()->where('marketplace_install_attempt_id', $attempt->id)->sole();
}

it('fails the waiting install when the publication checks fail', function (): void {
    $attempt = queueAwaitedMarketplaceInstall();
    expect($attempt->status)->toBe(MarketplaceInstallIntentStatus::AwaitingDeployment);

    $this->gitProvider->deployStatus = 'failure';
    $this->travel(6)->minutes();
    RefreshDeploymentPublicationStatusAction::run(awaitedPublicationFor($attempt), $this->connection);

    $attempt->refresh();
    expect($attempt->status)->toBe(MarketplaceInstallIntentStatus::Failed)
        ->and($attempt->failure_stage)->toBe(MarketplaceInstallFailureStage::DeploymentHandoff->value)
        ->and($attempt->failure_reason)->toContain('repository checks failed');
});

it('fails the waiting install from the schedule when the publication checks never finish', function (): void {
    $attempt = queueAwaitedMarketplaceInstall();

    $this->travel(25)->hours();
    expect(Artisan::call('capell:deployments:sync-marketplace-publications'))->toBe(0);

    expect(awaitedPublicationFor($attempt)->status)->toBe('timed_out');
    $attempt->refresh();
    expect($attempt->status)->toBe(MarketplaceInstallIntentStatus::Failed)
        ->and($attempt->failure_reason)->toContain('never finished');
});

it('fails the waiting install when its pull request is closed', function (): void {
    $attempt = queueAwaitedMarketplaceInstall();

    CancelDeploymentPublicationAction::run(awaitedPublicationFor($attempt), $this->connection);

    $attempt->refresh();
    expect($attempt->status)->toBe(MarketplaceInstallIntentStatus::Failed)
        ->and($attempt->failure_reason)->toContain('closed without being merged');
});

it('keeps the install waiting while the publication can still deploy', function (): void {
    $attempt = queueAwaitedMarketplaceInstall();

    $this->gitProvider->deployStatus = 'success';
    $this->travel(6)->minutes();
    expect(Artisan::call('capell:deployments:sync-marketplace-publications'))->toBe(0);

    expect(awaitedPublicationFor($attempt)->status)->toBe('success')
        ->and($attempt->refresh()->status)->toBe(MarketplaceInstallIntentStatus::AwaitingDeployment);
});
