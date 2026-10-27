<?php

declare(strict_types=1);

use Capell\Deployments\Actions\AuthorizeComposerPublicationAction;
use Capell\Deployments\Actions\CancelDeploymentPublicationAction;
use Capell\Deployments\Actions\PrepareComposerRequirementCommitAction;
use Capell\Deployments\Actions\PublishComposerRequirementAction;
use Capell\Deployments\Contracts\GitProviderContract;
use Capell\Deployments\Contracts\PublishesComposerChanges;
use Capell\Deployments\Data\ComposerPublicationOperationData;
use Capell\Deployments\Data\ComposerRequirementData;
use Capell\Deployments\Data\PublishComposerChangeResultData;
use Capell\Deployments\Data\PullRequestData;
use Capell\Deployments\Data\RepoFile;
use Capell\Deployments\Enums\InstallPolicy;
use Capell\Deployments\Events\DeploymentPublishFailed;
use Capell\Deployments\Events\DeploymentPublishSucceeded;
use Capell\Deployments\Filament\Pages\DeploymentConnectionPage;
use Capell\Deployments\Models\DeploymentConnection;
use Capell\Deployments\Models\DeploymentPublication;
use Capell\Deployments\Models\DeploymentPublicationAuthorization;
use Capell\Deployments\Services\GitProvider\GitHubProvider;
use Capell\Deployments\Support\DeploymentPublishHookRegistry;
use Capell\Deployments\Tests\Fixtures\Autoload\FakeComposerPublisher;
use Capell\Tests\Support\Concerns\CreatesAdminUser;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Str;
use Livewire\Livewire;
use Spatie\Permission\Models\Permission;

uses(CreatesAdminUser::class);

beforeEach(function (): void {
    Permission::findOrCreate('Manage:DeploymentConnectionPage', 'web');
    $this->actingAs($this->createUserWithPermission('Manage:DeploymentConnectionPage'));
});

function publishAuthorizedComposerRequirement(
    ComposerRequirementData $requirement,
    DeploymentConnection $connection,
    bool $dryRun = false,
): PublishComposerChangeResultData {
    $operation = AuthorizeComposerPublicationAction::run((string) Str::uuid(), $requirement);

    return PublishComposerRequirementAction::run($operation, $connection, $dryRun);
}

it('prepares composer requirement commits with package requirements and missing vcs repositories', function (): void {
    $patched = PrepareComposerRequirementCommitAction::run(
        new ComposerRequirementData(
            composerName: 'capell/example-extension',
            versionConstraint: '^1.2',
            repositoryUrl: 'https://github.com/capell/example-extension.git',
        ),
        new RepoFile(
            path: 'composer.json',
            content: '{"require":{"php":"^8.3"}}',
            sha: 'base-sha',
        ),
    );

    $composer = json_decode((string) $patched->content, associative: true, flags: JSON_THROW_ON_ERROR);

    expect($patched->path)->toBe('composer.json')
        ->and($patched->sha)->toBe('base-sha')
        ->and($composer['require']['capell/example-extension'])->toBe('^1.2')
        ->and($composer['repositories'])->toContain([
            'type' => 'vcs',
            'url' => 'https://github.com/capell/example-extension.git',
        ]);
});

it('rejects invalid composer requirements and unapproved repository endpoints', function (
    ComposerRequirementData $requirement,
): void {
    expect(fn (): RepoFile => PrepareComposerRequirementCommitAction::run(
        $requirement,
        new RepoFile(path: 'composer.json', content: '{"require":{}}', sha: 'base-sha'),
    ))->toThrow(InvalidArgumentException::class);
})->with([
    'invalid package name' => new ComposerRequirementData('NOT A PACKAGE', '^1.0'),
    'invalid version constraint' => new ComposerRequirementData('capell/example', 'definitely not a constraint'),
    'non-HTTPS repository' => new ComposerRequirementData('capell/example', '^1.0', 'http://github.com/capell/example.git'),
    'credential-bearing repository' => new ComposerRequirementData('capell/example', '^1.0', 'https://token@github.com/capell/example.git'),
    'unapproved repository host' => new ComposerRequirementData('capell/example', '^1.0', 'https://127.0.0.1/example.git'),
]);

it('fails closed when the current actor cannot manage deployment connections', function (): void {
    test()->actingAsUser();
    $connection = DeploymentConnection::factory()->github()->create();

    expect(fn (): PublishComposerChangeResultData => publishAuthorizedComposerRequirement(
        new ComposerRequirementData('capell/example', '^1.0'),
        $connection,
    ))->toThrow(AuthorizationException::class);
});

it('rejects tampered and replayed publication operations', function (): void {
    $provider = new FakeComposerPublisher;
    app()->instance(GitHubProvider::class, $provider);
    $connection = DeploymentConnection::factory()->github()->create(['install_policy' => InstallPolicy::DirectCommit]);
    $requirement = new ComposerRequirementData('capell/example', '^1.0');
    $operation = AuthorizeComposerPublicationAction::run((string) Str::uuid(), $requirement);
    $tampered = new ComposerPublicationOperationData(
        $operation->operationId,
        $operation->actorId,
        new ComposerRequirementData('capell/other', '^1.0'),
        $operation->authorizationProof,
    );

    expect(fn (): PublishComposerChangeResultData => PublishComposerRequirementAction::run($tampered, $connection))
        ->toThrow(AuthorizationException::class);

    PublishComposerRequirementAction::run($operation, $connection);

    expect(fn (): PublishComposerChangeResultData => PublishComposerRequirementAction::run($operation, $connection))
        ->toThrow(AuthorizationException::class);
});

it('rejects expired publication operations before provider access', function (): void {
    $this->freezeTime();

    $provider = new FakeComposerPublisher;
    app()->instance(GitHubProvider::class, $provider);
    $connection = DeploymentConnection::factory()->github()->create(['install_policy' => InstallPolicy::DirectCommit]);
    $operation = AuthorizeComposerPublicationAction::run(
        (string) Str::uuid(),
        new ComposerRequirementData('capell/example', '^1.0'),
    );
    DeploymentPublicationAuthorization::query()
        ->where('operation_id', $operation->operationId)
        ->update(['expires_at' => now()->subSecond()]);

    expect(fn (): PublishComposerChangeResultData => PublishComposerRequirementAction::run($operation, $connection))
        ->toThrow(AuthorizationException::class, 'expired');

    expect($provider->commits)->toBeEmpty();
});

it('publishes composer requirements directly when the connection uses direct commits', function (): void {
    $provider = new FakeComposerPublisher;
    app()->instance(GitHubProvider::class, $provider);
    $connection = DeploymentConnection::factory()->github()->create([
        'install_policy' => InstallPolicy::DirectCommit,
        'default_branch' => 'main',
    ]);

    $result = publishAuthorizedComposerRequirement(
        new ComposerRequirementData(
            composerName: 'capell/direct-extension',
            versionConstraint: '^2.0',
        ),
        $connection,
    );

    expect($result->commitSha)->toBe('commit-sha')
        ->and($result->pullRequestUrl)->toBeNull()
        ->and($provider->commits)->toHaveCount(1)
        ->and($provider->commits[0]['branch'])->toBe('main')
        ->and($provider->commits[0]['message'])->toBe('Add extension capell/direct-extension');
});

it('emits a deployment publish succeeded event after recording a publish result', function (): void {
    Event::fake([DeploymentPublishSucceeded::class, DeploymentPublishFailed::class]);

    $provider = new FakeComposerPublisher;
    app()->instance(GitHubProvider::class, $provider);
    $connection = DeploymentConnection::factory()->github()->create([
        'install_policy' => InstallPolicy::DirectCommit,
        'default_branch' => 'main',
    ]);
    $requirement = new ComposerRequirementData(
        composerName: 'capell/evented-extension',
        versionConstraint: '^2.0',
    );

    $result = publishAuthorizedComposerRequirement($requirement, $connection);

    Event::assertDispatched(
        DeploymentPublishSucceeded::class,
        static fn (DeploymentPublishSucceeded $event): bool => $event->connection->is($connection)
            && $event->requirement === $requirement
            && $event->result === $result
            && $event->status === 'success',
    );
    Event::assertNotDispatched(DeploymentPublishFailed::class);
});

it('runs deployment publish hooks around successful publishes', function (): void {
    $provider = new FakeComposerPublisher;
    app()->instance(GitHubProvider::class, $provider);
    $connection = DeploymentConnection::factory()->github()->create([
        'install_policy' => InstallPolicy::DirectCommit,
        'default_branch' => 'main',
    ]);
    $requirement = new ComposerRequirementData(
        composerName: 'capell/hooked-extension',
        versionConstraint: '^2.0',
    );
    $calls = [];

    $hooks = resolve(DeploymentPublishHookRegistry::class);
    $hooks->beforePublish(function (DeploymentConnection $hookConnection, ComposerRequirementData $hookRequirement) use (&$calls, $connection, $requirement): void {
        $calls[] = 'before:' . $hookRequirement->composerName;

        expect($hookConnection->is($connection))->toBeTrue()
            ->and($hookRequirement)->toBe($requirement);
    });
    $hooks->afterPublish(function (
        DeploymentConnection $hookConnection,
        ComposerRequirementData $hookRequirement,
        PublishComposerChangeResultData $result,
        ?string $status,
    ) use (&$calls, $connection, $requirement): void {
        $calls[] = 'after:' . $result->commitSha . ':' . $status;

        expect($hookConnection->is($connection))->toBeTrue()
            ->and($hookRequirement)->toBe($requirement);
    });

    publishAuthorizedComposerRequirement($requirement, $connection);

    expect($calls)->toBe(['before:capell/hooked-extension', 'after:commit-sha:success']);
});

it('emits a deployment publish failed event before rethrowing provider failures', function (): void {
    Event::fake([DeploymentPublishSucceeded::class, DeploymentPublishFailed::class]);

    $provider = new class implements GitProviderContract
    {
        public function getFile(DeploymentConnection $conn, string $path): RepoFile
        {
            return new RepoFile(
                path: $path,
                content: '{"require":{"php":"^8.3"}}',
                sha: 'composer-sha',
            );
        }

        public function getBranchCommitSha(DeploymentConnection $conn, string $branch): string
        {
            return 'branch-commit-sha';
        }

        public function commitFiles(DeploymentConnection $conn, string $branch, string $commitMessage, array $files): string
        {
            throw new RuntimeException('Provider refused the commit.');
        }

        public function createBranch(DeploymentConnection $conn, string $branchName, string $fromCommitSha): void {}

        public function openPullRequest(DeploymentConnection $conn, string $headBranch, string $title, string $body): PullRequestData
        {
            throw new RuntimeException('Provider refused the pull request.');
        }

        public function findOpenPullRequestForBranch(DeploymentConnection $conn, string $headBranch): ?PullRequestData
        {
            return null;
        }

        public function enableAutoMerge(DeploymentConnection $conn, int|string $pullRequestId): void {}

        public function getPullRequest(DeploymentConnection $conn, int|string $pullRequestId): PullRequestData
        {
            throw new RuntimeException('Provider refused the pull request lookup.');
        }

        public function closePullRequest(DeploymentConnection $conn, int|string $pullRequestId): void {}

        public function getDeployStatus(DeploymentConnection $conn, string $commitSha): string
        {
            return 'pending';
        }
    };

    app()->instance(GitHubProvider::class, $provider);
    $connection = DeploymentConnection::factory()->github()->create([
        'install_policy' => InstallPolicy::DirectCommit,
        'default_branch' => 'main',
    ]);
    $requirement = new ComposerRequirementData(
        composerName: 'capell/failing-extension',
        versionConstraint: '^2.0',
    );
    $calls = [];

    resolve(DeploymentPublishHookRegistry::class)->publishFailed(function (
        DeploymentConnection $hookConnection,
        ComposerRequirementData $hookRequirement,
        Throwable $exception,
    ) use (&$calls, $connection, $requirement): void {
        $calls[] = 'failed:' . $exception->getMessage();

        expect($hookConnection->is($connection))->toBeTrue()
            ->and($hookRequirement)->toBe($requirement);
    });

    expect(fn (): PublishComposerChangeResultData => publishAuthorizedComposerRequirement($requirement, $connection))
        ->toThrow(RuntimeException::class, 'Provider refused the commit.');

    Event::assertDispatched(
        DeploymentPublishFailed::class,
        static fn (DeploymentPublishFailed $event): bool => $event->connection->is($connection)
            && $event->requirement === $requirement
            && $event->exceptionClass === RuntimeException::class
            && $event->message === 'Provider refused the commit.',
    );
    Event::assertNotDispatched(DeploymentPublishSucceeded::class);
    expect($calls)->toBe(['failed:Provider refused the commit.']);
});

it('dry runs direct composer requirement publishes without committing to the default branch', function (): void {
    $provider = new FakeComposerPublisher;
    app()->instance(GitHubProvider::class, $provider);
    $connection = DeploymentConnection::factory()->github()->create([
        'install_policy' => InstallPolicy::DirectCommit,
        'default_branch' => 'main',
    ]);

    $result = publishAuthorizedComposerRequirement(
        new ComposerRequirementData(
            composerName: 'capell/direct-extension',
            versionConstraint: '^2.0',
        ),
        $connection,
        dryRun: true,
    );

    expect($result->dryRun)->toBeTrue()
        ->and($result->commitSha)->toBeNull()
        ->and($result->pullRequestUrl)->toBeNull()
        ->and($provider->commits)->toBeEmpty();
});

it('publishes composer requirements through pull requests and enables automerge when configured', function (): void {
    $provider = new FakeComposerPublisher;
    app()->instance(GitHubProvider::class, $provider);
    $connection = DeploymentConnection::factory()->github()->create([
        'install_policy' => InstallPolicy::PullRequestAutoMerge,
    ]);

    $result = publishAuthorizedComposerRequirement(
        new ComposerRequirementData(
            composerName: 'capell/pr-extension',
            versionConstraint: '^3.0',
            repositoryUrl: 'https://github.com/capell/pr-extension.git',
            label: 'PR Extension',
        ),
        $connection,
    );

    expect($result->pullRequestUrl)->toBe('https://github.test/pull/123')
        ->and($result->pullRequestId)->toBe(123)
        ->and($result->commitSha)->toBe('commit-sha')
        ->and($provider->branches)->toHaveCount(1)
        ->and($provider->branches[0]['from'])->toBe('branch-commit-sha')
        ->and($provider->commits)->toHaveCount(1)
        ->and($provider->commits[0]['branch'])->toBe('capell/add-extension-pr-extension')
        ->and($provider->deployStatusCommitShas)->toBe(['commit-sha'])
        ->and($provider->autoMergedPullRequestIds)->toBe([123]);
});

it('does not create a branch when branch lookup fails for reasons other than missing branch', function (): void {
    $provider = new FakeComposerPublisher;
    $provider->failBranchLookup = true;

    app()->instance(GitHubProvider::class, $provider);
    $connection = DeploymentConnection::factory()->github()->create([
        'install_policy' => InstallPolicy::PullRequestAutoMerge,
    ]);

    expect(fn (): PublishComposerChangeResultData => publishAuthorizedComposerRequirement(
        new ComposerRequirementData(
            composerName: 'capell/pr-extension',
            versionConstraint: '^3.0',
            label: 'PR Extension',
        ),
        $connection,
    ))->toThrow(RuntimeException::class, 'Provider branch lookup failed.');

    expect($provider->branches)->toBeEmpty()
        ->and($provider->commits)->toBeEmpty();
});

it('leaves auto merge disabled when pull request health gates are not passing', function (string $status): void {
    $provider = new FakeComposerPublisher;
    $provider->deployStatus = $status;

    app()->instance(GitHubProvider::class, $provider);
    $connection = DeploymentConnection::factory()->github()->create([
        'install_policy' => InstallPolicy::PullRequestAutoMerge,
    ]);

    $result = publishAuthorizedComposerRequirement(
        new ComposerRequirementData(
            composerName: 'capell/pr-extension',
            versionConstraint: '^3.0',
            label: 'PR Extension',
        ),
        $connection,
    );

    $publication = DeploymentPublication::query()->where('composer_package', 'capell/pr-extension')->firstOrFail();

    expect($result->commitSha)->toBe('commit-sha')
        ->and($publication->status)->toBe($status)
        ->and($provider->deployStatusCommitShas)->toBe(['commit-sha'])
        ->and($provider->autoMergedPullRequestIds)->toBeEmpty();
})->with(['pending', 'failure']);

it('reuses an open composer requirement pull request for the same package branch', function (): void {
    $provider = new FakeComposerPublisher;
    $provider->existingPullRequest = new PullRequestData(
        id: 456,
        url: 'https://github.test/pull/456',
        state: 'open',
        headBranch: 'capell/add-extension-pr-extension',
        baseBranch: 'main',
        headSha: 'existing-sha',
        merged: false,
    );

    app()->instance(GitHubProvider::class, $provider);
    $connection = DeploymentConnection::factory()->github()->create([
        'install_policy' => InstallPolicy::PullRequestAutoMerge,
    ]);

    $result = publishAuthorizedComposerRequirement(
        new ComposerRequirementData(
            composerName: 'capell/pr-extension',
            versionConstraint: '^3.0',
            label: 'PR Extension',
        ),
        $connection,
    );

    expect($result->pullRequestUrl)->toBe('https://github.test/pull/456')
        ->and($result->pullRequestId)->toBe(456)
        ->and($result->commitSha)->toBe('existing-sha')
        ->and($result->branchName)->toBe('capell/add-extension-pr-extension')
        ->and($provider->branches)->toBeEmpty()
        ->and($provider->commits)->toBeEmpty()
        ->and($provider->deployStatusCommitShas)->toBe(['existing-sha'])
        ->and($provider->autoMergedPullRequestIds)->toBe([456]);
});

it('cancels an unverified pull-request publication through the provider', function (string $status): void {
    $provider = new FakeComposerPublisher;
    app()->instance(GitHubProvider::class, $provider);
    $connection = DeploymentConnection::factory()->github()->create();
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

    $cancelled = CancelDeploymentPublicationAction::run($publication, $connection);

    expect($cancelled->status)->toBe('cancelled')
        ->and($cancelled->status_checked_at)->not->toBeNull()
        ->and($provider->closedPullRequestIds)->toBe([789]);
})->with(['pending', 'success']);

it('bound composer publisher fails loudly when multiple active connections exist', function (): void {
    DeploymentConnection::factory()->github()->create();
    DeploymentConnection::factory()->gitlab()->create();
    $operation = AuthorizeComposerPublicationAction::run(
        (string) Str::uuid(),
        new ComposerRequirementData(composerName: 'capell/ambiguous-extension'),
    );

    $publisher = resolve(PublishesComposerChanges::class);

    expect(fn (): mixed => publishResolvedComposerChange($publisher, $operation))
        ->toThrow(LogicException::class, 'multiple active deployment connections exist');
});

function publishResolvedComposerChange(object $publisher, ComposerPublicationOperationData $operation): mixed
{
    if (! $publisher instanceof PublishesComposerChanges) {
        throw new LogicException('Expected a composer publisher.');
    }

    return $publisher->publish($operation);
}

it('does not contact the provider or change guarded cancellation records', function (string $status, ?int $evidenceVersion, bool $dryRun): void {
    $provider = new FakeComposerPublisher;
    app()->instance(GitHubProvider::class, $provider);
    $connection = DeploymentConnection::factory()->github()->create();
    $publication = DeploymentPublication::query()->create([
        'deployment_connection_id' => $connection->id,
        'provider' => $connection->provider,
        'repo_owner' => $connection->repo_owner,
        'repo_name' => $connection->repo_name,
        'composer_package' => 'capell/guarded',
        'commit_sha' => 'commit-sha',
        'pull_request_id' => 789,
        'status' => $status,
        'check_evidence_version' => $evidenceVersion,
        'dry_run' => $dryRun,
        'status_checked_at' => null,
    ]);

    CancelDeploymentPublicationAction::run($publication, $connection);

    expect($publication->refresh()->status)->toBe($status)
        ->and($publication->status_checked_at)->toBeNull()
        ->and($provider->closedPullRequestIds)->toBe([]);
})->with([
    'verified success' => ['success', DeploymentPublication::CHECK_EVIDENCE_VERSION, false],
    'cancelled' => ['cancelled', null, false],
    'dry-run status' => ['dry_run', null, true],
    'dry-run legacy success' => ['success', null, true],
    'dry-run pending' => ['pending', null, true],
]);

it('reports a requirement preview rather than compatibility for a valid but conflicting requirement', function (InstallPolicy $policy, bool $existing): void {
    $provider = new FakeComposerPublisher;
    if ($existing && $policy !== InstallPolicy::DirectCommit) {
        $provider->existingPullRequest = new PullRequestData(123, 'https://github.test/pull/123', 'open', 'capell/add-extension-incompatible', 'main', 'old-sha', false);
    }

    $provider->composerContent = '{"require":{"php":"^8.3"},"conflict":{"capell/incompatible":"*"}}';
    app()->instance(GitHubProvider::class, $provider);
    $connection = DeploymentConnection::factory()->github()->create(['install_policy' => $policy]);
    $requirement = new ComposerRequirementData('capell/incompatible', '^2.0');

    $result = publishAuthorizedComposerRequirement($requirement, $connection, dryRun: true);

    expect($result->dryRun)->toBeTrue()
        ->and($provider->commits)->toBeEmpty()
        ->and($provider->branches)->toBeEmpty()
        ->and($provider->autoMergedPullRequestIds)->toBeEmpty()
        ->and($result->requirementPreview)->toBeInstanceOf(RepoFile::class);
    $preview = $result->requirementPreview;
    throw_unless($preview instanceof RepoFile, RuntimeException::class);
    $composer = json_decode($preview->content, true, flags: JSON_THROW_ON_ERROR);
    throw_unless(is_array($composer) && is_array($composer['require'] ?? null) && is_array($composer['conflict'] ?? null), RuntimeException::class);
    expect($composer['require']['capell/incompatible'])->toBe('^2.0')
        ->and($composer['conflict']['capell/incompatible'])->toBe('*');
    $publication = DeploymentPublication::query()->latest('id')->firstOrFail();
    expect($publication->status)->toBe('dry_run')
        ->and($publication->statusLabel())->toBe(__('capell-deployments::plugins.deployment_connection.publish_statuses.dry_run'));

    Livewire::test(DeploymentConnectionPage::class)
        ->assertSee(__('capell-deployments::plugins.deployment_connection.preview_checks'))
        ->assertSee(__('capell-deployments::plugins.deployment_connection.preview_remaining_checks'))
        ->assertSee('capell/incompatible')
        ->assertSee('^2.0');
})->with([InstallPolicy::DirectCommit, InstallPolicy::PullRequestManual, InstallPolicy::PullRequestAutoMerge])->with([true, false]);
