<?php

declare(strict_types=1);

use Capell\Deployments\Actions\OAuth\ConsumeOAuthStateAction;
use Capell\Deployments\Actions\OAuth\CreateOAuthStateAction;
use Capell\Deployments\Data\ComposerRequirementData;
use Capell\Deployments\Data\PublishComposerChangeResultData;
use Capell\Deployments\Data\PullRequestData;
use Capell\Deployments\Data\RepoFile;
use Capell\Deployments\Enums\GitProviderType;
use Capell\Deployments\Enums\InstallPolicy;
use Capell\Deployments\Health\DeploymentsHealthCheck;

it('maps deployment data objects', function (): void {
    $requirement = new ComposerRequirementData(
        composerName: 'capell/example-package',
        versionConstraint: '^1.2',
        repositoryUrl: 'https://github.com/capell/example-package',
        label: 'Example Package',
    );
    $repoFile = new RepoFile(
        path: 'composer.json',
        content: '{"require":{}}',
        sha: 'abc123',
    );
    $pullRequest = new PullRequestData(
        id: '42',
        url: 'https://github.com/capell/app/pull/42',
        state: 'open',
        headBranch: 'capell-deployments/add-example',
        baseBranch: 'main',
        headSha: 'abc123',
        merged: false,
    );
    $result = new PublishComposerChangeResultData(
        provider: GitProviderType::GitHub,
        pullRequestUrl: 'https://github.com/capell/app/pull/42',
        commitSha: 'abc123',
        pullRequestId: 42,
    );

    expect($requirement->composerName)->toBe('capell/example-package')
        ->and($requirement->versionConstraint)->toBe('^1.2')
        ->and($requirement->repositoryUrl)->toBe('https://github.com/capell/example-package')
        ->and($repoFile->toArray())->toBe([
            'path' => 'composer.json',
            'content' => '{"require":{}}',
            'sha' => 'abc123',
            'lastCommitId' => null,
        ])
        ->and($pullRequest->headBranch)->toBe('capell-deployments/add-example')
        ->and($pullRequest->baseBranch)->toBe('main')
        ->and($result->provider)->toBe(GitProviderType::GitHub)
        ->and($result->pullRequestId)->toBe(42);
});

it('creates one-time OAuth states per provider', function (): void {
    $state = CreateOAuthStateAction::run(GitProviderType::GitHub, 'capell', 'app');

    expect($state)->toBeString()
        ->and(strlen((string) $state))->toBe(40)
        ->and(ConsumeOAuthStateAction::run(GitProviderType::GitLab, $state))->toBeNull()
        ->and(ConsumeOAuthStateAction::run(GitProviderType::GitHub, $state))->not->toBeNull()
        ->and(ConsumeOAuthStateAction::run(GitProviderType::GitHub, $state))->toBeNull();
});

it('consumes OAuth states with repository coordinates', function (): void {
    $state = CreateOAuthStateAction::run(GitProviderType::GitLab, ' capell ', ' app ');

    $connectionData = ConsumeOAuthStateAction::run(GitProviderType::GitLab, $state);

    expect($connectionData)->not->toBeNull()
        ->and($connectionData?->provider)->toBe(GitProviderType::GitLab)
        ->and($connectionData?->repoOwner)->toBe('capell')
        ->and($connectionData?->repoName)->toBe('app')
        ->and(ConsumeOAuthStateAction::run(GitProviderType::GitLab, $state))->toBeNull();
});

it('rejects OAuth states without repository coordinates when consumed for a connection', function (): void {
    $state = CreateOAuthStateAction::run(GitProviderType::GitHub);

    expect(ConsumeOAuthStateAction::run(GitProviderType::GitHub, $state))->toBeNull();
});

it('rejects missing mismatched or wrong-provider OAuth states', function (): void {
    $state = CreateOAuthStateAction::run(GitProviderType::GitLab);

    expect(ConsumeOAuthStateAction::run(GitProviderType::GitLab, null))->toBeNull()
        ->and(ConsumeOAuthStateAction::run(GitProviderType::GitLab, ''))->toBeNull()
        ->and(ConsumeOAuthStateAction::run(GitProviderType::GitHub, $state))->toBeNull()
        ->and(ConsumeOAuthStateAction::run(GitProviderType::GitLab, 'wrong-state'))->toBeNull();
});

it('rejects OAuth states that outlived their time limit or carry no expiry', function (): void {
    $state = CreateOAuthStateAction::run(GitProviderType::GitHub, 'capell', 'app');

    $this->travel(CreateOAuthStateAction::TTL_SECONDS + 1)->seconds();

    expect(ConsumeOAuthStateAction::run(GitProviderType::GitHub, $state))->toBeNull();

    session()->put('capell-deployments.oauth_state.github', [
        'state' => 'legacy-state-without-expiry',
        'repo_owner' => 'capell',
        'repo_name' => 'app',
    ]);

    expect(ConsumeOAuthStateAction::run(GitProviderType::GitHub, 'legacy-state-without-expiry'))->toBeNull();

    session()->put('capell-deployments.oauth_state.github', 'bare-legacy-state');

    expect(ConsumeOAuthStateAction::run(GitProviderType::GitHub, 'bare-legacy-state'))->toBeNull();
});

it('defines deployment enum labels and health metadata', function (): void {
    expect(DeploymentsHealthCheck::compatibleCapellApiVersion())->toBe('^1.0')
        ->and(GitProviderType::GitHub->getLabel())->toBe('GitHub')
        ->and(GitProviderType::GitLab->getLabel())->toBe('GitLab')
        ->and(GitProviderType::Bitbucket->getLabel())->toBe('Bitbucket')
        ->and(InstallPolicy::DirectCommit->getLabel())->toBe('Direct commit (fastest)')
        ->and(InstallPolicy::PullRequestAutoMerge->getLabel())->toBe('Pull request, auto-merge on green CI (recommended)')
        ->and(InstallPolicy::PullRequestManual->getLabel())->toBe('Pull request, manual review (most cautious)');
});

it('restores publication results serialised before requirement previews were introduced', function (): void {
    $properties = [
        'provider' => GitProviderType::GitHub,
        'pullRequestUrl' => null,
        'commitSha' => null,
        'pullRequestId' => null,
        'dryRun' => true,
        'branchName' => null,
    ];
    $class = PublishComposerChangeResultData::class;
    $payload = sprintf('O:%d:"%s"%s', strlen($class), $class, substr(serialize($properties), 1));
    $result = unserialize($payload, ['allowed_classes' => [$class, GitProviderType::class]]);
    throw_unless($result instanceof PublishComposerChangeResultData, RuntimeException::class);

    expect($result->provider)->toBe(GitProviderType::GitHub)
        ->and($result->dryRun)->toBeTrue()
        ->and($result->requirementPreview)->toBeNull()
        ->and($result->toArray()['requirementPreview'])->toBeNull();
});
