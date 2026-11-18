<?php

declare(strict_types=1);

use Capell\Deployments\Actions\PublishComposerRequirementAction;
use Capell\Deployments\Data\ComposerRequirementData;
use Capell\Deployments\Enums\InstallPolicy;
use Capell\Deployments\Models\DeploymentConnection;
use Capell\Deployments\Models\DeploymentPublication;
use Capell\Deployments\Models\DeploymentPublicationAuthorization;
use Capell\Deployments\Services\GitProvider\GitHubProvider;
use Capell\Deployments\Tests\Fixtures\Autoload\FakeComposerPublisher;
use Capell\Marketplace\Actions\BuildMarketplaceInstallPolicyEvidenceAction;
use Capell\Marketplace\Actions\PublishMarketplaceComposerChangeAction;
use Capell\Marketplace\Actions\QueueMarketplaceInstallAttemptAction;
use Capell\Marketplace\Contracts\MarketplaceComposerChangePublisher;
use Capell\Marketplace\Data\ExtensionAcquisitionData;
use Capell\Marketplace\Data\ExtensionListingData;
use Capell\Marketplace\Data\MarketplaceInstallActorData;
use Capell\Marketplace\Data\MarketplaceInstallEligibilityData;
use Capell\Marketplace\Enums\MarketplaceInstallSource;
use Capell\Marketplace\Enums\MarketplaceInstallState;
use Capell\Marketplace\Models\MarketplaceInstallAttempt;
use Capell\Marketplace\Support\MarketplaceComposerChangePublisherRegistry;
use Capell\Tests\Fixtures\Models\User;
use Capell\Tests\Support\Concerns\CreatesAdminUser;
use Spatie\Permission\Models\Permission;
use Spatie\Permission\Models\Role;

uses(CreatesAdminUser::class);

beforeEach(function (): void {
    Permission::findOrCreate('Manage:DeploymentConnectionPage', 'web');
    Role::findOrCreate('super_admin', 'web');

    $this->gitProvider = new FakeComposerPublisher;
    app()->instance(GitHubProvider::class, $this->gitProvider);
});

function deploymentsGlobalPublisher(): User
{
    $user = User::factory()->create();
    $user->givePermissionTo('Manage:DeploymentConnectionPage');
    $user->assignRole('super_admin');

    return $user;
}

/**
 * Runs Core Marketplace's real deployment handoff for one install attempt.
 *
 * @return array{status: string, reference?: string, type?: string, failure_reason?: string, fallback?: string}
 */
function handMarketplaceRequirementToDeployments(int $attemptId = 42): array
{
    return PublishMarketplaceComposerChangeAction::run(
        new ExtensionAcquisitionData(
            composerName: 'capell-app/seo-suite',
            versionConstraint: '^4.2',
            composerCommand: 'composer require capell-app/seo-suite:^4.2',
            repositoryUrl: null,
            purchaseUrl: null,
            requiresDeployment: true,
        ),
        new ExtensionListingData(
            slug: 'seo-suite',
            name: 'SEO Suite',
            composerName: 'capell-app/seo-suite',
            kind: 'tool',
            description: null,
            priceCents: 0,
            isPaid: false,
            forkRepoUrl: null,
            productId: null,
        ),
        (new MarketplaceInstallAttempt)->forceFill(['id' => $attemptId]),
    );
}

it('offers Core Marketplace the Deployments publisher only while one connection is active', function (): void {
    $registry = fn (): ?MarketplaceComposerChangePublisher => resolve(MarketplaceComposerChangePublisherRegistry::class)->first();

    expect($registry())->toBeNull();

    $connection = DeploymentConnection::factory()->github()->create();

    expect($registry())->toBeInstanceOf(MarketplaceComposerChangePublisher::class);

    DeploymentConnection::factory()->gitlab()->create();

    expect($registry())->toBeNull();

    $connection->forceFill(['is_active' => false])->save();

    expect($registry())->toBeInstanceOf(MarketplaceComposerChangePublisher::class);
});

it('keeps both requirements when two Marketplace installs are queued against one repository', function (): void {
    test()->actingAs(deploymentsGlobalPublisher());
    $this->gitProvider->keepsCommittedComposer = true;
    DeploymentConnection::factory()->github()->create(['install_policy' => InstallPolicy::DirectCommit]);
    // The attempts are recorded but not dispatched, so no worker queue is needed.
    config()->set('queue.connections.deployments_test_queue', ['driver' => 'null']);
    config()->set('capell-marketplace.marketplace.operations_queue_connection', 'deployments_test_queue');

    // Packages that are not installed here, so Marketplace hands them to the publisher.
    foreach (['example-reviews' => 'Example Reviews', 'example-bookings' => 'Example Bookings'] as $slug => $name) {
        $listing = new ExtensionListingData(
            slug: $slug,
            name: $name,
            composerName: 'capell-app/' . $slug,
            kind: 'tool',
            description: null,
            priceCents: 0,
            isPaid: false,
            forkRepoUrl: null,
            productId: null,
            latestVersion: '2.1.0',
        );

        $attempt = QueueMarketplaceInstallAttemptAction::run(
            listing: $listing,
            acquisition: new ExtensionAcquisitionData(
                composerName: 'capell-app/' . $slug,
                versionConstraint: '^2.1',
                composerCommand: 'composer require capell-app/' . $slug . ':^2.1',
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
        );

        expect($attempt->refresh()->deployment)->toMatchArray([
            'status' => 'published',
            'type' => 'commit',
        ]);
    }

    expect(json_decode($this->gitProvider->composerContent, associative: true, flags: JSON_THROW_ON_ERROR))
        ->toMatchArray(['require' => ['php' => '^8.3', 'capell-app/example-reviews' => '^2.1', 'capell-app/example-bookings' => '^2.1']])
        ->and(DeploymentPublication::query()->count())->toBe(2);
});

it('opens a pull request in the connected repository when Marketplace queues an install', function (): void {
    test()->actingAs(deploymentsGlobalPublisher());
    $connection = DeploymentConnection::factory()->github()->create(['install_policy' => InstallPolicy::PullRequestManual]);

    expect(handMarketplaceRequirementToDeployments())->toBe([
        'status' => 'published',
        'reference' => 'https://github.test/pull/123',
        'type' => 'pull_request',
    ]);

    expect($this->gitProvider->commits)->toHaveCount(1)
        ->and($this->gitProvider->commits[0]['branch'])->toBe(PublishComposerRequirementAction::branchNameFor(new ComposerRequirementData('capell-app/seo-suite', '^4.2')))
        ->and(json_decode((string) $this->gitProvider->commits[0]['files'][0]->content, associative: true, flags: JSON_THROW_ON_ERROR))
        ->toMatchArray(['require' => ['php' => '^8.3', 'capell-app/seo-suite' => '^4.2']])
        ->and(DeploymentPublication::query()->where('deployment_connection_id', $connection->getKey())->count())->toBe(1)
        ->and(DeploymentPublicationAuthorization::query()->sole()->consumed_at)->not->toBeNull();
});

it('commits directly when the connection uses the direct commit policy', function (): void {
    test()->actingAs(deploymentsGlobalPublisher());
    DeploymentConnection::factory()->github()->create(['install_policy' => InstallPolicy::DirectCommit]);

    expect(handMarketplaceRequirementToDeployments())->toBe([
        'status' => 'published',
        'reference' => 'commit-sha',
        'type' => 'commit',
    ])->and($this->gitProvider->commits[0]['branch'])->toBe('main');
});

it('leaves the Composer command as the next step when no deployment connection is active', function (): void {
    test()->actingAs(deploymentsGlobalPublisher());
    DeploymentConnection::factory()->github()->create(['is_active' => false]);

    expect(handMarketplaceRequirementToDeployments())->toMatchArray([
        'status' => 'unavailable',
        'fallback' => 'composer_command',
    ])->and($this->gitProvider->commits)->toBe([])
        ->and(DeploymentPublicationAuthorization::query()->count())->toBe(0);
});

it('refuses a site-scoped actor that holds the deployment permission', function (): void {
    test()->actingAs(test()->createUserWithPermission('Manage:DeploymentConnectionPage'));
    DeploymentConnection::factory()->github()->create();

    expect(handMarketplaceRequirementToDeployments())->toMatchArray([
        'status' => 'failed',
        'fallback' => 'composer_command',
    ])->and($this->gitProvider->commits)->toBe([])
        ->and(DeploymentPublicationAuthorization::query()->count())->toBe(0);
});

it('refuses to publish when nobody is signed in', function (): void {
    DeploymentConnection::factory()->github()->create();

    expect(handMarketplaceRequirementToDeployments())->toMatchArray([
        'status' => 'failed',
        'fallback' => 'composer_command',
    ])->and($this->gitProvider->commits)->toBe([]);
});

it('publishes each install attempt once', function (): void {
    test()->actingAs(deploymentsGlobalPublisher());
    DeploymentConnection::factory()->github()->create(['install_policy' => InstallPolicy::DirectCommit]);

    handMarketplaceRequirementToDeployments(attemptId: 7);

    expect(handMarketplaceRequirementToDeployments(attemptId: 7))->toMatchArray([
        'status' => 'failed',
        'fallback' => 'composer_command',
    ])->and($this->gitProvider->commits)->toHaveCount(1)
        ->and(DeploymentPublicationAuthorization::query()->count())->toBe(1);
});
