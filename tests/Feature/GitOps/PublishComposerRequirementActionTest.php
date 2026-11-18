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
use Illuminate\Http\Client\RequestException;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Str;
use Livewire\Livewire;
use Spatie\Permission\Models\Permission;
use Spatie\Permission\Models\Role;

uses(CreatesAdminUser::class);

beforeEach(function (): void {
    Permission::findOrCreate('Manage:DeploymentConnectionPage', 'web');
    Role::findOrCreate('super_admin', 'web');
    $this->actingAs($this->createUserWithPermission('Manage:DeploymentConnectionPage')->assignRole('super_admin'));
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

it('fails closed when a site-scoped actor holds the deployment permission', function (): void {
    test()->actingAs(test()->createUserWithPermission('Manage:DeploymentConnectionPage'));
    $connection = DeploymentConnection::factory()->github()->create();

    expect(fn (): PublishComposerChangeResultData => publishAuthorizedComposerRequirement(
        new ComposerRequirementData('capell/example', '^1.0'),
        $connection,
    ))->toThrow(AuthorizationException::class)
        ->and(DeploymentPublicationAuthorization::query()->count())->toBe(0);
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
        public function getFile(DeploymentConnection $conn, string $path, ?string $ref = null): RepoFile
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

        public function commitFiles(DeploymentConnection $conn, string $branch, string $commitMessage, array $files, ?string $expectedHeadSha = null): string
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
        ->and($provider->commits[0]['branch'])->toBe(PublishComposerRequirementAction::branchNameFor(new ComposerRequirementData('capell/pr-extension', '^3.0')))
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
        headBranch: PublishComposerRequirementAction::branchNameFor(new ComposerRequirementData('capell/pr-extension', '^3.0')),
        baseBranch: 'main',
        headSha: 'existing-sha',
        merged: false,
    );
    $provider->composerContentAtRef['existing-sha'] = '{"require":{"php":"^8.3","capell/pr-extension":"^3.0"}}';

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
        ->and($result->branchName)->toBe(PublishComposerRequirementAction::branchNameFor(new ComposerRequirementData('capell/pr-extension', '^3.0')))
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
        $provider->existingPullRequest = new PullRequestData(123, 'https://github.test/pull/123', 'open', PublishComposerRequirementAction::branchNameFor(new ComposerRequirementData('capell/incompatible', '^2.0')), 'main', 'old-sha', false);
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

it('hands a partly published operation back for a retry that completes it', function (): void {
    $provider = new FakeComposerPublisher;
    $provider->openPullRequestFailures = 1;
    app()->instance(GitHubProvider::class, $provider);
    $connection = DeploymentConnection::factory()->github()->create(['install_policy' => InstallPolicy::PullRequestManual]);
    $requirement = new ComposerRequirementData('capell/partial-extension', '^1.0');
    $operation = AuthorizeComposerPublicationAction::run((string) Str::uuid(), $requirement);

    expect(fn (): PublishComposerChangeResultData => PublishComposerRequirementAction::run($operation, $connection))
        ->toThrow(RuntimeException::class, 'Provider refused the pull request.');

    expect(DeploymentPublicationAuthorization::query()->where('operation_id', $operation->operationId)->value('consumed_at'))->toBeNull()
        ->and($provider->branches)->toHaveCount(1)
        ->and(DeploymentPublication::query()->count())->toBe(0);

    $result = PublishComposerRequirementAction::run($operation, $connection);

    // The first attempt's branch has no open pull request, so it is left alone
    // and the retry publishes on the next free name.
    expect($result->pullRequestUrl)->toBe('https://github.test/pull/123')
        ->and($result->branchName)->toBe(PublishComposerRequirementAction::branchNameFor($requirement) . '-2')
        ->and($provider->branches)->toHaveCount(2)
        ->and(DeploymentPublicationAuthorization::query()->where('operation_id', $operation->operationId)->value('consumed_at'))->not->toBeNull()
        ->and(fn (): PublishComposerChangeResultData => PublishComposerRequirementAction::run($operation, $connection))
        ->toThrow(AuthorizationException::class);
});

it('refuses a second publish to the same repository while one is running', function (): void {
    $provider = new FakeComposerPublisher;
    app()->instance(GitHubProvider::class, $provider);
    $connection = DeploymentConnection::factory()->github()->create(['install_policy' => InstallPolicy::DirectCommit]);
    $requirement = new ComposerRequirementData('capell/locked-extension', '^1.0');
    $operation = AuthorizeComposerPublicationAction::run((string) Str::uuid(), $requirement);
    $held = Cache::lock(PublishComposerRequirementAction::repositoryLockKey($connection), 120);

    config()->set('capell-deployments.publish_lock_wait_seconds', 0);

    expect($held->get())->toBeTrue();

    try {
        expect(fn (): PublishComposerChangeResultData => PublishComposerRequirementAction::run($operation, $connection))
            ->toThrow(RuntimeException::class, __('capell-deployments::plugins.deployment_connection.publish_lock_busy'));
    } finally {
        $held->release();
    }

    expect($provider->commits)->toBe([])
        ->and(DeploymentPublicationAuthorization::query()->where('operation_id', $operation->operationId)->value('consumed_at'))->toBeNull();

    PublishComposerRequirementAction::run($operation, $connection);

    expect($provider->commits)->toHaveCount(1);
});

it('refuses an interleaved publish to the same repository and keeps both requirements', function (): void {
    $provider = new FakeComposerPublisher;
    $provider->keepsCommittedComposer = true;
    app()->instance(GitHubProvider::class, $provider);
    $connection = DeploymentConnection::factory()->github()->create(['install_policy' => InstallPolicy::DirectCommit]);
    $first = AuthorizeComposerPublicationAction::run((string) Str::uuid(), new ComposerRequirementData('capell/first-extension', '^1.0'));
    $second = AuthorizeComposerPublicationAction::run((string) Str::uuid(), new ComposerRequirementData('capell/second-extension', '^2.0'));
    $refused = null;

    config()->set('capell-deployments.publish_lock_wait_seconds', 0);

    // The second install starts while the first has read composer.json and
    // not yet written it back: without the lock it would commit first and the
    // first install would then overwrite its requirement.
    // Publish through the binding other callers resolve.
    $provider->afterFirstRead = function () use ($second, &$refused): void {
        try {
            resolve(PublishesComposerChanges::class)->publish($second);
        } catch (RuntimeException $runtimeException) {
            $refused = $runtimeException;
        }
    };

    resolve(PublishesComposerChanges::class)->publish($first);

    expect($refused)->toBeInstanceOf(RuntimeException::class)
        ->and($refused?->getMessage())->toBe(__('capell-deployments::plugins.deployment_connection.publish_lock_busy'));

    PublishComposerRequirementAction::run($second, $connection);

    expect(json_decode($provider->composerContent, associative: true, flags: JSON_THROW_ON_ERROR))
        ->toMatchArray(['require' => ['php' => '^8.3', 'capell/first-extension' => '^1.0', 'capell/second-extension' => '^2.0']]);
});

it('keeps a recorded publication consumed when an after-publish hook fails', function (): void {
    $provider = new FakeComposerPublisher;
    app()->instance(GitHubProvider::class, $provider);
    $connection = DeploymentConnection::factory()->github()->create(['install_policy' => InstallPolicy::DirectCommit]);
    $operation = AuthorizeComposerPublicationAction::run((string) Str::uuid(), new ComposerRequirementData('capell/hooked-extension', '^1.0'));
    resolve(DeploymentPublishHookRegistry::class)->afterPublish(static function (): void {
        throw new RuntimeException('After-publish hook failed.');
    });

    expect(fn (): PublishComposerChangeResultData => PublishComposerRequirementAction::run($operation, $connection))
        ->toThrow(RuntimeException::class, 'After-publish hook failed.');

    expect(DeploymentPublicationAuthorization::query()->where('operation_id', $operation->operationId)->value('consumed_at'))->not->toBeNull()
        ->and(fn (): PublishComposerChangeResultData => PublishComposerRequirementAction::run($operation, $connection))
        ->toThrow(AuthorizationException::class)
        ->and($provider->commits)->toHaveCount(1)
        ->and(DeploymentPublication::query()->count())->toBe(1);
});

it('does not add an empty commit when the requirement is already on the default branch', function (): void {
    $provider = new FakeComposerPublisher;
    app()->instance(GitHubProvider::class, $provider);
    $connection = DeploymentConnection::factory()->github()->create(['install_policy' => InstallPolicy::DirectCommit]);
    $requirement = new ComposerRequirementData('capell/present-extension', '^1.0');
    $provider->composerContent = PrepareComposerRequirementCommitAction::run($requirement, $provider->getFile($connection, 'composer.json'))->content;
    $operation = AuthorizeComposerPublicationAction::run((string) Str::uuid(), $requirement);

    $result = PublishComposerRequirementAction::run($operation, $connection);

    expect($provider->commits)->toBe([])
        ->and($result->commitSha)->toBe('branch-commit-sha');
});

it('keeps a requirement that lands after the lock expired mid-publish', function (): void {
    $provider = new FakeComposerPublisher;
    $provider->keepsCommittedComposer = true;
    app()->instance(GitHubProvider::class, $provider);
    $connection = DeploymentConnection::factory()->github()->create(['install_policy' => InstallPolicy::DirectCommit]);
    $slow = AuthorizeComposerPublicationAction::run((string) Str::uuid(), new ComposerRequirementData('capell/slow-extension', '^1.0'));
    $fast = AuthorizeComposerPublicationAction::run((string) Str::uuid(), new ComposerRequirementData('capell/fast-extension', '^2.0'));

    // The slow publish has read composer.json when its lock expires; the fast
    // one then takes the lock and commits its requirement first.
    $provider->afterFirstRead = function () use ($fast, $connection): void {
        Cache::lock(PublishComposerRequirementAction::repositoryLockKey($connection))->forceRelease();
        PublishComposerRequirementAction::run($fast, $connection);
    };

    PublishComposerRequirementAction::run($slow, $connection);

    expect(json_decode($provider->composerContent, associative: true, flags: JSON_THROW_ON_ERROR))
        ->toMatchArray(['require' => ['php' => '^8.3', 'capell/fast-extension' => '^2.0', 'capell/slow-extension' => '^1.0']])
        ->and($provider->commits)->toHaveCount(2);
});

it('opens its own pull request for a package that shares a short name with another', function (): void {
    $provider = new FakeComposerPublisher;
    $provider->existingPullRequest = new PullRequestData(
        id: 77,
        url: 'https://github.test/pull/77',
        state: 'open',
        headBranch: PublishComposerRequirementAction::branchNameFor(new ComposerRequirementData('vendor-a/seo', '^1.0')),
        baseBranch: 'main',
        headSha: 'vendor-a-head',
        merged: false,
    );
    app()->instance(GitHubProvider::class, $provider);
    $connection = DeploymentConnection::factory()->github()->create(['install_policy' => InstallPolicy::PullRequestManual]);
    $operation = AuthorizeComposerPublicationAction::run((string) Str::uuid(), new ComposerRequirementData('vendor-b/seo', '^1.0'));

    $result = PublishComposerRequirementAction::run($operation, $connection);

    expect($result->branchName)->toBe(PublishComposerRequirementAction::branchNameFor(new ComposerRequirementData('vendor-b/seo', '^1.0')))
        ->and($result->pullRequestId)->toBe(123)
        ->and($provider->commits)->toHaveCount(1)
        ->and($provider->commits[0]['branch'])->toBe(PublishComposerRequirementAction::branchNameFor(new ComposerRequirementData('vendor-b/seo', '^1.0')));
});

it('commits a changed constraint to the open pull request for the same package', function (): void {
    $provider = new FakeComposerPublisher;
    $provider->existingPullRequest = new PullRequestData(
        id: 88,
        url: 'https://github.test/pull/88',
        state: 'open',
        headBranch: PublishComposerRequirementAction::branchNameFor(new ComposerRequirementData('capell/seo-suite', '^2.0')),
        baseBranch: 'main',
        headSha: 'open-pr-head',
        merged: false,
    );
    $provider->composerContentAtRef['open-pr-head'] = '{"require":{"php":"^8.3","capell/seo-suite":"^1.0"}}';
    app()->instance(GitHubProvider::class, $provider);
    $connection = DeploymentConnection::factory()->github()->create(['install_policy' => InstallPolicy::PullRequestManual]);
    $operation = AuthorizeComposerPublicationAction::run((string) Str::uuid(), new ComposerRequirementData('capell/seo-suite', '^2.0'));

    $result = PublishComposerRequirementAction::run($operation, $connection);

    expect($provider->commits)->toHaveCount(1)
        ->and($provider->commits[0]['branch'])->toBe(PublishComposerRequirementAction::branchNameFor(new ComposerRequirementData('capell/seo-suite', '^2.0')))
        ->and(data_get(json_decode($provider->commits[0]['files'][0]->content, associative: true, flags: JSON_THROW_ON_ERROR), 'require'))
        ->toMatchArray(['capell/seo-suite' => '^2.0'])
        ->and($result->pullRequestId)->toBe(88)
        ->and($result->commitSha)->toBe('commit-sha');
});

it('records the open pull request without a commit when it already holds the requirement', function (): void {
    $provider = new FakeComposerPublisher;
    $provider->existingPullRequest = new PullRequestData(
        id: 89,
        url: 'https://github.test/pull/89',
        state: 'open',
        headBranch: PublishComposerRequirementAction::branchNameFor(new ComposerRequirementData('capell/seo-suite', '^2.0')),
        baseBranch: 'main',
        headSha: 'open-pr-head',
        merged: false,
    );
    $provider->composerContentAtRef['open-pr-head'] = '{"require":{"php":"^8.3","capell/seo-suite":"^2.0"}}';
    app()->instance(GitHubProvider::class, $provider);
    $connection = DeploymentConnection::factory()->github()->create(['install_policy' => InstallPolicy::PullRequestManual]);
    $operation = AuthorizeComposerPublicationAction::run((string) Str::uuid(), new ComposerRequirementData('capell/seo-suite', '^2.0'));

    $result = PublishComposerRequirementAction::run($operation, $connection);

    expect($provider->commits)->toBe([])
        ->and($result->pullRequestId)->toBe(89)
        ->and($result->commitSha)->toBe('open-pr-head');
});

it('records the default branch without a pull request when it already holds the requirement', function (): void {
    $provider = new FakeComposerPublisher;
    $provider->composerContent = '{"require":{"php":"^8.3","capell/merged-extension":"^1.0"}}';
    app()->instance(GitHubProvider::class, $provider);
    $connection = DeploymentConnection::factory()->github()->create(['install_policy' => InstallPolicy::PullRequestManual]);
    $operation = AuthorizeComposerPublicationAction::run((string) Str::uuid(), new ComposerRequirementData('capell/merged-extension', '^1.0'));

    $result = PublishComposerRequirementAction::run($operation, $connection);

    expect($provider->commits)->toBe([])
        ->and($provider->branches)->toBe([])
        ->and($result->pullRequestUrl)->toBeNull()
        ->and($result->commitSha)->toBe('branch-commit-sha');
});

it('gives Composer names that slug alike their own branches', function (): void {
    $names = ['vendor-a/seo', 'vendor/a-seo', 'vendor/a_seo', 'vendor/a.seo'];
    $branches = array_map(
        static fn (string $name): string => PublishComposerRequirementAction::branchNameFor(new ComposerRequirementData($name, '^1.0')),
        $names,
    );

    expect(array_unique($branches))->toHaveCount(count($names));

    foreach ($branches as $branch) {
        expect($branch)->toMatch('#^capell/add-extension-[a-z0-9-]+-[0-9a-f]{8}$#');
    }
});

it('holds the repository lock for the whole worst-case stage at the configured timeout', function (): void {
    // 48 provider calls, each up to two attempts of (HTTP + connect timeout) plus the retry pause.
    config()->set('capell-deployments.http_timeout', 10);

    expect(PublishComposerRequirementAction::lockSeconds())->toBe(48 * (2 * (10 + 5) + 1));

    config()->set('capell-deployments.http_timeout', 30);

    expect(PublishComposerRequirementAction::lockSeconds())->toBe(48 * (2 * (30 + 5) + 1));
});

it('leaves a branch without an open pull request alone and publishes on the next free name', function (): void {
    $provider = new FakeComposerPublisher;
    $requirement = new ComposerRequirementData('capell/returning-extension', '^2.0');
    $branch = PublishComposerRequirementAction::branchNameFor($requirement);
    // Left over at the default head, for example after its pull request merged.
    $provider->branchHeads[$branch] = 'branch-commit-sha';
    app()->instance(GitHubProvider::class, $provider);
    $connection = DeploymentConnection::factory()->github()->create(['install_policy' => InstallPolicy::PullRequestManual]);

    $result = PublishComposerRequirementAction::run(AuthorizeComposerPublicationAction::run((string) Str::uuid(), $requirement), $connection);

    expect($result->branchName)->toBe($branch . '-2')
        ->and($provider->branches)->toBe([['branch' => $branch . '-2', 'from' => 'branch-commit-sha']])
        ->and(collect($provider->commits)->pluck('branch')->all())->toBe([$branch . '-2'])
        ->and($result->pullRequestId)->toBe(123);
});

it('does not touch a pull request from the same branch into another base', function (): void {
    $provider = new FakeComposerPublisher;
    $requirement = new ComposerRequirementData('capell/staging-extension', '^1.0');
    $branch = PublishComposerRequirementAction::branchNameFor($requirement);
    $provider->branchHeads[$branch] = 'staging-pr-head';
    $provider->otherOpenPullRequests[] = new PullRequestData(55, 'https://github.test/pull/55', 'open', $branch, 'staging', 'staging-pr-head', false);
    app()->instance(GitHubProvider::class, $provider);
    $connection = DeploymentConnection::factory()->github()->create(['install_policy' => InstallPolicy::PullRequestManual]);

    $result = PublishComposerRequirementAction::run(AuthorizeComposerPublicationAction::run((string) Str::uuid(), $requirement), $connection);

    expect($result->branchName)->toBe($branch . '-2')
        ->and(collect($provider->commits)->pluck('branch')->all())->toBe([$branch . '-2'])
        ->and($result->pullRequestId)->toBe(123);
});

it('fails clearly when every candidate branch is in use', function (): void {
    $provider = new FakeComposerPublisher;
    $requirement = new ComposerRequirementData('capell/busy-extension', '^1.0');
    $branch = PublishComposerRequirementAction::branchNameFor($requirement);
    $provider->branchHeads[$branch] = 'old';

    foreach (range(2, 10) as $suffix) {
        $provider->branchHeads[$branch . '-' . $suffix] = 'old';
    }

    app()->instance(GitHubProvider::class, $provider);
    $connection = DeploymentConnection::factory()->github()->create(['install_policy' => InstallPolicy::PullRequestManual]);
    $operation = AuthorizeComposerPublicationAction::run((string) Str::uuid(), $requirement);

    expect(fn (): PublishComposerChangeResultData => PublishComposerRequirementAction::run($operation, $connection))
        ->toThrow(RuntimeException::class, __('capell-deployments::plugins.deployment_connection.publish_no_free_branch', ['branch' => $branch, 'count' => 10]));

    expect($provider->branches)->toBe([])
        ->and($provider->commits)->toBe([]);
});

it('keeps both overlapping publishes of one package when the lock expires mid-stage', function (): void {
    $provider = new FakeComposerPublisher;
    app()->instance(GitHubProvider::class, $provider);
    $connection = DeploymentConnection::factory()->github()->create(['install_policy' => InstallPolicy::PullRequestManual]);
    $requirement = new ComposerRequirementData('capell/overlapping-extension', '^1.0');
    $first = AuthorizeComposerPublicationAction::run((string) Str::uuid(), $requirement);
    $second = AuthorizeComposerPublicationAction::run((string) Str::uuid(), $requirement);
    $branch = PublishComposerRequirementAction::branchNameFor($requirement);

    // The first publish has read the default branch when its lock expires and
    // the second runs to completion.
    $provider->afterFirstRead = function () use ($second, $connection): void {
        Cache::lock(PublishComposerRequirementAction::repositoryLockKey($connection))->forceRelease();
        PublishComposerRequirementAction::run($second, $connection);
    };

    $result = PublishComposerRequirementAction::run($first, $connection);

    expect($provider->branches)->toBe([['branch' => $branch, 'from' => 'branch-commit-sha']])
        ->and($provider->commits)->toHaveCount(1)
        ->and(data_get(json_decode($provider->commits[0]['files'][0]->content, associative: true, flags: JSON_THROW_ON_ERROR), 'require'))
        ->toMatchArray(['capell/overlapping-extension' => '^1.0'])
        ->and($result->pullRequestId)->toBe(123)
        ->and(DeploymentPublication::query()->count())->toBe(2);
});

it('reuses an open pull request opened under the branch name used before the upgrade', function (): void {
    $provider = new FakeComposerPublisher;
    $requirement = new ComposerRequirementData('capell/seo-suite', '^2.0');
    $provider->existingPullRequest = new PullRequestData(77, 'https://github.test/pull/77', 'open', 'capell/add-extension-seo-suite', 'main', 'legacy-head', false);
    $provider->composerContentAtRef['legacy-head'] = '{"require":{"php":"^8.3","capell/seo-suite":"^1.0"}}';
    app()->instance(GitHubProvider::class, $provider);
    $connection = DeploymentConnection::factory()->github()->create(['install_policy' => InstallPolicy::PullRequestManual]);

    $result = PublishComposerRequirementAction::run(AuthorizeComposerPublicationAction::run((string) Str::uuid(), $requirement), $connection);

    expect($result->pullRequestId)->toBe(77)
        ->and($result->branchName)->toBe('capell/add-extension-seo-suite')
        ->and($provider->branches)->toBe([])
        ->and(collect($provider->commits)->pluck('branch')->all())->toBe(['capell/add-extension-seo-suite']);
});

it('does not reuse a pre-upgrade pull request for another vendor with the same short name', function (): void {
    $provider = new FakeComposerPublisher;
    $requirement = new ComposerRequirementData('vendor-b/seo', '^1.0');
    $provider->existingPullRequest = new PullRequestData(77, 'https://github.test/pull/77', 'open', 'capell/add-extension-seo', 'main', 'vendor-a-head', false);
    $provider->composerContentAtRef['vendor-a-head'] = '{"require":{"php":"^8.3","vendor-a/seo":"^1.0"}}';
    app()->instance(GitHubProvider::class, $provider);
    $connection = DeploymentConnection::factory()->github()->create(['install_policy' => InstallPolicy::PullRequestManual]);

    $result = PublishComposerRequirementAction::run(AuthorizeComposerPublicationAction::run((string) Str::uuid(), $requirement), $connection);

    expect($result->pullRequestId)->toBe(123)
        ->and($result->branchName)->toBe(PublishComposerRequirementAction::branchNameFor($requirement));
});

it('still publishes a changed constraint for a package already on the default branch', function (): void {
    $provider = new FakeComposerPublisher;
    $provider->composerContent = '{"require":{"php":"^8.3","capell/upgraded-extension":"^1.0"}}';
    app()->instance(GitHubProvider::class, $provider);
    $connection = DeploymentConnection::factory()->github()->create(['install_policy' => InstallPolicy::PullRequestManual]);
    $requirement = new ComposerRequirementData('capell/upgraded-extension', '^2.0');

    $result = PublishComposerRequirementAction::run(AuthorizeComposerPublicationAction::run((string) Str::uuid(), $requirement), $connection);

    expect($result->pullRequestId)->toBe(123)
        ->and(data_get(json_decode($provider->commits[0]['files'][0]->content, associative: true, flags: JSON_THROW_ON_ERROR), 'require.capell/upgraded-extension'))->toBe('^2.0');
});

it('publishes Composer names whose slugs collide on separate branches', function (): void {
    $provider = new FakeComposerPublisher;
    $taken = new ComposerRequirementData('vendor-a/seo', '^1.0');
    $provider->existingPullRequest = new PullRequestData(77, 'https://github.test/pull/77', 'open', PublishComposerRequirementAction::branchNameFor($taken), 'main', 'vendor-a-head', false);
    app()->instance(GitHubProvider::class, $provider);
    $connection = DeploymentConnection::factory()->github()->create(['install_policy' => InstallPolicy::PullRequestManual]);
    $requirement = new ComposerRequirementData('vendor/a-seo', '^1.0');

    $result = PublishComposerRequirementAction::run(AuthorizeComposerPublicationAction::run((string) Str::uuid(), $requirement), $connection);

    expect($result->pullRequestId)->toBe(123)
        ->and($result->branchName)->toBe(PublishComposerRequirementAction::branchNameFor($requirement))
        ->and($result->branchName)->not->toBe(PublishComposerRequirementAction::branchNameFor($taken));
});

it('explains a branch protection refusal', function (): void {
    $provider = new FakeComposerPublisher;
    $provider->createBranchRefusalStatus = 403;
    app()->instance(GitHubProvider::class, $provider);
    $connection = DeploymentConnection::factory()->github()->create(['install_policy' => InstallPolicy::PullRequestManual]);
    $operation = AuthorizeComposerPublicationAction::run((string) Str::uuid(), new ComposerRequirementData('capell/protected-extension', '^1.0'));

    expect(fn (): PublishComposerChangeResultData => PublishComposerRequirementAction::run($operation, $connection))
        ->toThrow(RuntimeException::class, __('capell-deployments::plugins.deployment_connection.publish_branch_protected'));
});

it('reports a 403 that does not name branch protection as it is', function (): void {
    $provider = new FakeComposerPublisher;
    $provider->createBranchRefusalStatus = 403;
    $provider->createBranchRefusalBody = '{"message":"You have exceeded a secondary rate limit."}';
    app()->instance(GitHubProvider::class, $provider);
    $connection = DeploymentConnection::factory()->github()->create(['install_policy' => InstallPolicy::PullRequestManual]);
    $operation = AuthorizeComposerPublicationAction::run((string) Str::uuid(), new ComposerRequirementData('capell/limited-extension', '^1.0'));

    expect(fn (): PublishComposerChangeResultData => PublishComposerRequirementAction::run($operation, $connection))
        ->toThrow(RequestException::class);
});
