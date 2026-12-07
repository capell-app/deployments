<?php

declare(strict_types=1);

use Capell\Deployments\Enums\GitProviderType;
use Capell\Deployments\Models\DeploymentConnection;
use Capell\Deployments\Services\GitProvider\GitProviderFactory;
use Capell\Deployments\Services\GitProvider\VerifiesDeploymentRepositoryIdentity;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Http;

it('verifies the repository coordinate and immutable identity using the provider API', function (
    GitProviderType $providerType,
    string $url,
    string $coordinateKey,
    string $identifierKey,
    int|string $identifier,
): void {
    Http::preventStrayRequests();
    $connection = DeploymentConnection::factory()->create([
        'provider' => $providerType,
        'repo_owner' => 'test-workspace',
        'repo_name' => 'repo',
    ]);
    $provider = resolve(GitProviderFactory::class)->for($connection);
    expect($provider)->toBeInstanceOf(VerifiesDeploymentRepositoryIdentity::class);
    throw_unless($provider instanceof VerifiesDeploymentRepositoryIdentity, RuntimeException::class);

    $response = [$coordinateKey => 'test-workspace/repo', $identifierKey => $identifier];
    Http::fake([
        $url => Http::sequence()
            ->push($response)
            ->push([$coordinateKey => 'wrong-workspace/repo', $identifierKey => $identifier])
            ->push($response, 302, ['Location' => 'https://unexpected.test/repo'])
            ->push([$coordinateKey => 'test-workspace/repo']),
    ]);

    expect($provider->repositoryIdentity($connection))->toBe((string) $identifier)
        ->and($provider->repositoryIdentity($connection))->toBeNull()
        ->and($provider->repositoryIdentity($connection))->toBeNull()
        ->and($provider->repositoryIdentity($connection))->toBeNull();
    Http::assertSentCount(4);
})->with([
    'GitHub' => [GitProviderType::GitHub, 'https://api.github.com/repos/test-workspace/repo', 'full_name', 'id', 42],
    'GitLab' => [GitProviderType::GitLab, 'https://gitlab.com/api/v4/projects/test-workspace%2Frepo', 'path_with_namespace', 'id', 42],
    'Bitbucket' => [GitProviderType::Bitbucket, 'https://api.bitbucket.org/2.0/repositories/test-workspace/repo', 'full_name', 'uuid', '{21fa9bf8-b5b2-4891-97ed-d590bad0f871}'],
]);

it('refreshes an expired token before asking for the repository identity, and refuses when the refresh fails', function (
    GitProviderType $providerType,
    string $tokenUrl,
    string $repositoryUrl,
    string $coordinateKey,
    string $identifierKey,
    int|string $identifier,
    bool $refreshSucceeds,
): void {
    Http::preventStrayRequests();
    config()->set('capell-deployments.oauth.gitlab.client_id', 'gitlab-client-id');
    config()->set('capell-deployments.oauth.gitlab.client_secret', 'gitlab-client-secret');
    config()->set('capell-deployments.oauth.bitbucket.client_id', 'bitbucket-client-id');
    config()->set('capell-deployments.oauth.bitbucket.client_secret', 'bitbucket-client-secret');
    $connection = DeploymentConnection::factory()->create([
        'provider' => $providerType,
        'repo_owner' => 'test-workspace',
        'repo_name' => 'repo',
        'access_token_encrypted' => 'expired-access-token',
        'refresh_token_encrypted' => 'refresh-token',
        'token_expires_at' => now()->subMinute(),
    ]);
    $provider = resolve(GitProviderFactory::class)->for($connection);
    throw_unless($provider instanceof VerifiesDeploymentRepositoryIdentity, RuntimeException::class);

    Http::fake([
        $tokenUrl => $refreshSucceeds
            ? Http::response(['access_token' => 'fresh-access-token', 'refresh_token' => 'fresh-refresh-token', 'expires_in' => 7200])
            : Http::response(['error' => 'invalid_grant'], 400),
        // Like the real providers, the repository answers only to a live token.
        $repositoryUrl => fn (Request $request) => ($request->hasHeader('Authorization', 'Bearer fresh-access-token') || $request->hasHeader('PRIVATE-TOKEN', 'fresh-access-token'))
            ? Http::response([$coordinateKey => 'test-workspace/repo', $identifierKey => $identifier])
            : Http::response(['message' => 'expired token'], 401),
    ]);

    expect($provider->repositoryIdentity($connection))->toBe($refreshSucceeds ? (string) $identifier : null);
    Http::assertSent(fn (Request $request): bool => $request->url() === $tokenUrl);
})->with([
    'GitLab refreshed' => [GitProviderType::GitLab, 'https://gitlab.com/oauth/token', 'https://gitlab.com/api/v4/projects/test-workspace%2Frepo', 'path_with_namespace', 'id', 42, true],
    'GitLab refresh failed' => [GitProviderType::GitLab, 'https://gitlab.com/oauth/token', 'https://gitlab.com/api/v4/projects/test-workspace%2Frepo', 'path_with_namespace', 'id', 42, false],
    'Bitbucket refreshed' => [GitProviderType::Bitbucket, 'https://bitbucket.org/site/oauth2/access_token', 'https://api.bitbucket.org/2.0/repositories/test-workspace/repo', 'full_name', 'uuid', '{21fa9bf8-b5b2-4891-97ed-d590bad0f871}', true],
    'Bitbucket refresh failed' => [GitProviderType::Bitbucket, 'https://bitbucket.org/site/oauth2/access_token', 'https://api.bitbucket.org/2.0/repositories/test-workspace/repo', 'full_name', 'uuid', '{21fa9bf8-b5b2-4891-97ed-d590bad0f871}', false],
]);
