<?php

declare(strict_types=1);

use Capell\Deployments\Actions\RefreshProviderTokenAction;
use Capell\Deployments\Enums\GitProviderType;
use Capell\Deployments\Models\DeploymentConnection;
use Capell\Deployments\Services\GitProvider\BitbucketProvider;
use Capell\Deployments\Services\GitProvider\GitLabProvider;
use GuzzleHttp\Promise\PromiseInterface;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\Client\Request as ClientRequest;
use Illuminate\Support\Facades\Http;

it('refreshes expired GitLab OAuth tokens before provider requests', function (): void {
    config()->set('capell-deployments.oauth.gitlab.client_id', 'gitlab-client-id');
    config()->set('capell-deployments.oauth.gitlab.client_secret', 'gitlab-client-secret');

    $connection = DeploymentConnection::factory()->gitlab()->create([
        'repo_owner' => 'acme',
        'repo_name' => 'app',
        'access_token_encrypted' => 'expired-access-token',
        'refresh_token_encrypted' => 'refresh-token',
        'token_expires_at' => now()->subMinute(),
    ]);

    Http::fake([
        'gitlab.com/oauth/token' => Http::response([
            'access_token' => 'fresh-access-token',
            'refresh_token' => 'fresh-refresh-token',
            'expires_in' => 7200,
        ]),
        'gitlab.com/api/v4/projects/*/repository/branches/main' => Http::response([
            'commit' => ['id' => 'fresh-branch-sha'],
        ]),
    ]);

    expect(resolve(GitLabProvider::class)->getBranchCommitSha($connection, 'main'))->toBe('fresh-branch-sha');

    $connection->refresh();

    expect($connection->access_token_encrypted)->toBe('fresh-access-token')
        ->and($connection->refresh_token_encrypted)->toBe('fresh-refresh-token')
        ->and($connection->token_expires_at)->not->toBeNull();

    Http::assertSent(fn (ClientRequest $request): bool => $request->url() === 'https://gitlab.com/oauth/token');
});

it('does not refresh unexpired Bitbucket OAuth tokens before provider requests', function (): void {
    $connection = DeploymentConnection::factory()->bitbucket()->create([
        'repo_owner' => 'acme',
        'repo_name' => 'app',
        'access_token_encrypted' => 'current-access-token',
        'refresh_token_encrypted' => 'refresh-token',
        'token_expires_at' => now()->addHour(),
    ]);

    Http::fake([
        'api.bitbucket.org/2.0/repositories/acme/app/refs/branches/main' => Http::response([
            'target' => ['hash' => 'current-branch-sha'],
        ]),
    ]);

    expect(resolve(BitbucketProvider::class)->getBranchCommitSha($connection, 'main'))->toBe('current-branch-sha');

    Http::assertNotSent(fn (ClientRequest $request): bool => $request->url() === 'https://bitbucket.org/site/oauth2/access_token');
});

it('keeps the existing token when refresh response is invalid', function (): void {
    $connection = DeploymentConnection::factory()->create([
        'provider' => GitProviderType::GitLab,
        'access_token_encrypted' => 'expired-access-token',
        'refresh_token_encrypted' => 'refresh-token',
        'token_expires_at' => now()->subMinute(),
    ]);

    Http::fake([
        'gitlab.com/oauth/token' => Http::response(['error' => 'invalid_grant'], 400),
    ]);

    $refreshed = RefreshProviderTokenAction::run($connection);

    expect($refreshed->access_token_encrypted)->toBe('expired-access-token')
        ->and($refreshed->refresh_token_encrypted)->toBe('refresh-token');
});

it('refreshes expiring Bitbucket credentials using client authentication and preserves an unrotated refresh token', function (): void {
    $this->freezeTime();
    config([
        'capell-deployments.oauth.bitbucket.client_id' => 'client-id',
        'capell-deployments.oauth.bitbucket.client_secret' => 'client-secret',
        'capell-deployments.http_timeout' => '4',
    ]);
    $connection = DeploymentConnection::factory()->bitbucket()->create([
        'access_token_encrypted' => 'old-access',
        'refresh_token_encrypted' => 'retained-refresh',
        'token_expires_at' => now()->addSeconds(30),
    ]);
    $timeouts = [];
    Http::fake(function (ClientRequest $request, array $options) use (&$timeouts): PromiseInterface {
        $timeouts[] = $options['timeout'];

        return Http::response(['access_token' => 'new-access', 'expires_in' => '120']);
    });

    $result = RefreshProviderTokenAction::run($connection);

    expect($result->access_token_encrypted)->toBe('new-access')
        ->and($result->refresh_token_encrypted)->toBe('retained-refresh')
        ->and($result->token_expires_at?->getTimestamp())->toBe(now()->addSeconds(120)->getTimestamp())
        ->and($connection->fresh()?->access_token_encrypted)->toBe('new-access')
        ->and($timeouts)->toBe([4]);
    Http::assertSent(fn (ClientRequest $request): bool => $request->url() === 'https://bitbucket.org/site/oauth2/access_token'
        && $request->hasHeader('Authorization', 'Basic ' . base64_encode('client-id:client-secret'))
        && $request['grant_type'] === 'refresh_token'
        && $request['refresh_token'] === 'retained-refresh');
});

it('preserves stored Bitbucket credentials when the token refresh cannot complete', function (string $failure): void {
    $connection = DeploymentConnection::factory()->bitbucket()->create([
        'access_token_encrypted' => 'old-access',
        'refresh_token_encrypted' => 'old-refresh',
        'token_expires_at' => now()->subMinute(),
    ]);
    $expiry = $connection->token_expires_at?->getTimestamp();
    config([
        'capell-deployments.oauth.bitbucket.client_id' => null,
        'capell-deployments.oauth.bitbucket.client_secret' => null,
        'capell-deployments.http_timeout' => 'invalid',
    ]);
    Http::fake(function () use ($failure): PromiseInterface {
        if ($failure === 'timeout') {
            throw new ConnectionException('Timed out');
        }

        return $failure === 'http error'
            ? Http::response(['error' => 'invalid_grant'], 400)
            : Http::response('null');
    });

    $result = RefreshProviderTokenAction::run($connection)->fresh();

    expect($result?->access_token_encrypted)->toBe('old-access')
        ->and($result?->refresh_token_encrypted)->toBe('old-refresh')
        ->and($result?->token_expires_at?->getTimestamp())->toBe($expiry);
})->with(['timeout', 'http error', 'invalid response']);

it('does not attempt token refresh when the expiry is unknown', function (): void {
    $connection = DeploymentConnection::factory()->bitbucket()->create([
        'refresh_token_encrypted' => 'refresh-token',
        'token_expires_at' => null,
    ]);
    Http::fake();

    expect(RefreshProviderTokenAction::run($connection))->toBe($connection);
    Http::assertNothingSent();
});

it('re-reads the connection under the refresh lock so a stale copy never presents a rotated token', function (): void {
    config()->set('capell-deployments.oauth.gitlab.client_id', 'gitlab-client-id');
    config()->set('capell-deployments.oauth.gitlab.client_secret', 'gitlab-client-secret');

    $connection = DeploymentConnection::factory()->gitlab()->create([
        'access_token_encrypted' => 'expired-access-token',
        'refresh_token_encrypted' => 'single-use-refresh-token',
        'token_expires_at' => now()->subMinute(),
    ]);
    $first = DeploymentConnection::query()->findOrFail($connection->id);
    $stale = DeploymentConnection::query()->findOrFail($connection->id);

    Http::fake([
        'gitlab.com/oauth/token' => Http::sequence()
            ->push(['access_token' => 'rotated-access-token', 'refresh_token' => 'rotated-refresh-token', 'expires_in' => 7200])
            ->push(['error' => 'invalid_grant'], 400),
    ]);

    RefreshProviderTokenAction::run($first);
    $result = RefreshProviderTokenAction::run($stale);

    expect($result->access_token_encrypted)->toBe('rotated-access-token')
        ->and($result->refresh_token_encrypted)->toBe('rotated-refresh-token');

    Http::assertSentCount(1);
});

it('does not refresh a connection that was disconnected before the token lock was acquired', function (): void {
    $connection = DeploymentConnection::factory()->gitlab()->create([
        'access_token_encrypted' => 'old-access', 'refresh_token_encrypted' => 'old-refresh',
        'token_expires_at' => now()->subMinute(),
    ]);
    $stale = DeploymentConnection::query()->findOrFail($connection->id);
    $connection->forceFill(['is_active' => false])->save();
    Http::fake(['*' => Http::response(['access_token' => 'new-access', 'expires_in' => 3600])]);
    $result = RefreshProviderTokenAction::run($stale);
    expect($result->is_active)->toBeFalse()->and($result->access_token_encrypted)->toBe('old-access');
    Http::assertNothingSent();
});

it('keeps the token lock longer than the configured provider request timeout', function (): void {
    config()->set('capell-deployments.http_timeout', 30);
    expect(RefreshProviderTokenAction::lockSeconds())->toBeGreaterThan(35);
});
