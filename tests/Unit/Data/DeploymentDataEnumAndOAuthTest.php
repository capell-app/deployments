<?php

declare(strict_types=1);

use Capell\Deployments\Actions\OAuth\ConsumeOAuthStateAction;
use Capell\Deployments\Actions\OAuth\CreateOAuthStateAction;
use Capell\Deployments\Data\PublishComposerChangeResultData;
use Capell\Deployments\Enums\GitProviderType;
use Capell\Deployments\Enums\InstallPolicy;
use Capell\Deployments\Health\DeploymentsHealthCheck;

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
