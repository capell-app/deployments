<?php

declare(strict_types=1);

use Capell\Core\Contracts\Permissions\UserAccess;
use Capell\Core\Support\Permissions\DeveloperTools;
use Capell\Deployments\Actions\OAuth\CreateOAuthStateAction;
use Capell\Deployments\Enums\GitProviderType;
use Capell\Deployments\Filament\Pages\DeploymentConnectionPage;
use Capell\Deployments\Models\DeploymentConnection;
use Capell\Deployments\Tests\Support\CreatesGlobalActor;
use Capell\Tests\Fixtures\Models\User;
use Capell\Tests\Support\Concerns\CreatesAdminUser;
use Filament\Notifications\Notification;
use GuzzleHttp\Promise\PromiseInterface;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\Client\Request as ClientRequest;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\ViewErrorBag;
use Spatie\Permission\Models\Permission;

uses(CreatesAdminUser::class, CreatesGlobalActor::class);

beforeEach(function (): void {
    Permission::findOrCreate('View:DeploymentConnectionPage', 'web');
    Permission::findOrCreate('Manage:DeploymentConnectionPage', 'web');

    test()->actingAs($this->globalActorWith('Manage:DeploymentConnectionPage'));
});

it('rejects github oauth callbacks without a valid session state', function (): void {
    CreateOAuthStateAction::run(GitProviderType::GitHub);

    $this->get(route('capell-deployments.oauth.github', [
        'code' => 'github-code',
        'state' => 'forged-state',
    ]))
        ->assertSessionHasErrors();
});

it('forbids oauth callbacks for read-only deployment viewers', function (): void {
    test()->actingAs(test()->createUserWithPermission('View:DeploymentConnectionPage'));

    $state = CreateOAuthStateAction::run(GitProviderType::GitHub);

    $this->get(route('capell-deployments.oauth.github', [
        'code' => 'github-code',
        'state' => $state,
    ]))
        ->assertForbidden();

    expect(DeploymentConnection::query()->count())->toBe(0);
});

it('connects github only after oauth state validation passes', function (): void {
    $state = CreateOAuthStateAction::run(GitProviderType::GitHub, 'capell-owner', 'capell-app');
    config()->set('capell-deployments.http_timeout', 7);
    $timeouts = [];

    Http::fake(function (ClientRequest $request, array $options) use (&$timeouts): PromiseInterface {
        $timeouts[] = $options['timeout'] ?? null;

        return match ($request->url()) {
            'https://github.com/login/oauth/access_token' => Http::response([
                'access_token' => 'github-access-token',
            ]),
            'https://api.github.com/user' => Http::response([
                'id' => 123,
                'login' => 'capell-owner',
            ]),
            'https://api.github.com/repos/capell-owner/capell-app' => Http::response(['id' => 1, 'full_name' => 'capell-owner/capell-app']),
            default => Http::response([], 404),
        };
    });

    $this->get(route('capell-deployments.oauth.github', [
        'code' => 'github-code',
        'state' => $state,
    ]))
        ->assertRedirect(DeploymentConnectionPage::getUrl());

    expect(DeploymentConnection::query()->where([
        'provider' => GitProviderType::GitHub->value,
        'repo_owner' => 'capell-owner',
        'repo_name' => 'capell-app',
    ])->exists())->toBeTrue()
        ->and($timeouts)->toBe([7, 7, 3]);
});

it('connects gitlab after oauth state validation passes', function (): void {
    $state = CreateOAuthStateAction::run(GitProviderType::GitLab, 'capell-group/platform', 'capell-app');
    config()->set('capell-deployments.http_timeout', 8);
    $timeouts = [];

    Http::fake(function (ClientRequest $request, array $options) use (&$timeouts): PromiseInterface {
        $timeouts[] = $options['timeout'] ?? null;

        return match ($request->url()) {
            'https://gitlab.com/oauth/token' => Http::response([
                'access_token' => 'gitlab-access-token',
                'refresh_token' => 'gitlab-refresh-token',
                'expires_in' => 7200,
            ]),
            'https://gitlab.com/api/v4/user' => Http::response([
                'id' => 456,
                'username' => 'gitlab-owner',
            ]),
            'https://gitlab.com/api/v4/projects/capell-group%2Fplatform%2Fcapell-app' => Http::response(['id' => 1, 'path_with_namespace' => 'capell-group/platform/capell-app']),
            default => Http::response([], 404),
        };
    });

    $this->get(route('capell-deployments.oauth.gitlab', [
        'code' => 'gitlab-code',
        'state' => $state,
    ]))
        ->assertRedirect(DeploymentConnectionPage::getUrl());

    $connection = DeploymentConnection::query()->where([
        'provider' => GitProviderType::GitLab->value,
        'repo_owner' => 'capell-group/platform',
        'repo_name' => 'capell-app',
    ])->first();

    expect($connection)->not->toBeNull()
        ->and($connection?->token_expires_at)->not->toBeNull()
        ->and($timeouts)->toBe([8, 8, 3]);
});

it('connects bitbucket after oauth state validation passes', function (): void {
    $state = CreateOAuthStateAction::run(GitProviderType::Bitbucket, 'capell-workspace', 'capell-app');
    config()->set('capell-deployments.http_timeout', 9);
    $timeouts = [];

    Http::fake(function (ClientRequest $request, array $options) use (&$timeouts): PromiseInterface {
        $timeouts[] = $options['timeout'] ?? null;

        return match ($request->url()) {
            'https://bitbucket.org/site/oauth2/access_token' => Http::response([
                'access_token' => 'bitbucket-access-token',
                'refresh_token' => 'bitbucket-refresh-token',
                'expires_in' => 7200,
            ]),
            'https://api.bitbucket.org/2.0/user' => Http::response([
                'account_id' => 'bitbucket-account-id',
                'username' => 'bitbucket-owner',
            ]),
            'https://api.bitbucket.org/2.0/repositories/capell-workspace/capell-app' => Http::response(['uuid' => '{0f5c7a52-6a1e-4a53-9f3e-0d8f0a3c1b2e}', 'full_name' => 'capell-workspace/capell-app']),
            default => Http::response([], 404),
        };
    });

    $this->get(route('capell-deployments.oauth.bitbucket', [
        'code' => 'bitbucket-code',
        'state' => $state,
    ]))
        ->assertRedirect(DeploymentConnectionPage::getUrl());

    $connection = DeploymentConnection::query()->where([
        'provider' => GitProviderType::Bitbucket->value,
        'repo_owner' => 'capell-workspace',
        'repo_name' => 'capell-app',
    ])->first();

    expect($connection)->not->toBeNull()
        ->and($connection?->token_expires_at)->not->toBeNull()
        ->and($timeouts)->toBe([9, 9, 3]);
});

it('redirects safely when github oauth token exchange times out', function (): void {
    $state = CreateOAuthStateAction::run(GitProviderType::GitHub);

    Http::fake(function (ClientRequest $request, array $options): PromiseInterface {
        throw new ConnectionException('Connection timed out.');
    });

    $this->get(route('capell-deployments.oauth.github', [
        'code' => 'github-code',
        'state' => $state,
    ]))
        ->assertSessionHasErrors();

    expect(DeploymentConnection::query()->count())->toBe(0);
});

dataset('deployment OAuth providers', [
    'GitHub' => [GitProviderType::GitHub],
    'GitLab' => [GitProviderType::GitLab],
    'Bitbucket' => [GitProviderType::Bitbucket],
]);

it('refuses invalid state before contacting any OAuth provider', function (GitProviderType $provider): void {
    Http::fake();
    CreateOAuthStateAction::run($provider);

    $this->get(route('capell-deployments.oauth.' . $provider->value, [
        'code' => 'code', 'state' => 'forged-state',
    ]))->assertSessionHas('errors', fn (ViewErrorBag $errors): bool => $errors->all() === [__('capell-deployments::plugins.deployment_connection.oauth_invalid_state')]);

    Http::assertNothingSent();
    expect(DeploymentConnection::query()->count())->toBe(0);
})->with('deployment OAuth providers');

it('refuses a missing authorisation code before contacting the OAuth provider', function (GitProviderType $provider): void {
    Http::fake();
    $state = CreateOAuthStateAction::run($provider, 'acme', 'app');

    $this->get(route('capell-deployments.oauth.' . $provider->value, [
        'state' => $state,
    ]))->assertSessionHas('errors', fn (ViewErrorBag $errors): bool => $errors->all() === [__('capell-deployments::plugins.deployment_connection.oauth_missing_code')]);

    Http::assertNothingSent();
    expect(DeploymentConnection::query()->count())->toBe(0);
})->with('deployment OAuth providers');

it('redacts rejected OAuth token responses without creating a connection', function (GitProviderType $provider): void {
    $logger = Log::spy();
    Http::fake(['*' => Http::response([
        'access_token' => 12345,
        'refresh_token' => 'secret-refresh-token',
        'client_secret' => 'secret-client-key',
        'error' => 'invalid_grant',
        'message' => 'Try again',
        'error_description' => ['unexpected' => 'secret'],
        0 => 'untrusted positional value',
    ], 400)]);
    config(['capell-deployments.http_timeout' => 'invalid']);
    $state = CreateOAuthStateAction::run($provider, 'acme', 'app');

    $this->get(route('capell-deployments.oauth.' . $provider->value, [
        'code' => 'code', 'state' => $state,
    ]))->assertSessionHas('errors', fn (ViewErrorBag $errors): bool => $errors->all() === [__('capell-deployments::plugins.deployment_connection.oauth_failed', ['provider' => $provider->getLabel()])]);

    $logger->shouldHaveReceived('warning')->once()->with(
        'capell-deployments: ' . $provider->getLabel() . ' OAuth token exchange failed',
        ['error' => 'invalid_grant', 'message' => 'Try again'],
    );
    Http::assertSentCount(1);
    expect(DeploymentConnection::query()->count())->toBe(0);
})->with('deployment OAuth providers');

it('refuses a scalar OAuth token response safely', function (GitProviderType $provider): void {
    Http::fake(['*' => Http::response('"unusable token response"')]);
    $state = CreateOAuthStateAction::run($provider, 'acme', 'app');

    $this->get(route('capell-deployments.oauth.' . $provider->value, [
        'code' => 'code', 'state' => $state,
    ]))->assertSessionHas('errors', fn (ViewErrorBag $errors): bool => $errors->all() === [__('capell-deployments::plugins.deployment_connection.oauth_failed', ['provider' => $provider->getLabel()])]);

    Http::assertSentCount(1);
    expect(DeploymentConnection::query()->count())->toBe(0);
})->with('deployment OAuth providers');

it('refuses OAuth identities without a usable provider identifier', function (GitProviderType $provider): void {
    $timeouts = [];
    config(['capell-deployments.http_timeout' => '3']);
    Http::fake(function (ClientRequest $request, array $options) use (&$timeouts): PromiseInterface {
        $timeouts[] = $options['timeout'];

        return Http::response(str_ends_with($request->url(), '/user') ? 'null' : ['access_token' => 'valid-token']);
    });
    $state = CreateOAuthStateAction::run($provider, 'acme', 'app');

    $this->get(route('capell-deployments.oauth.' . $provider->value, [
        'code' => 'code', 'state' => $state,
    ]))->assertSessionHas('errors', fn (ViewErrorBag $errors): bool => $errors->all() === [__('capell-deployments::plugins.deployment_connection.oauth_user_failed', ['provider' => $provider->getLabel()])]);

    expect(DeploymentConnection::query()->count())->toBe(0)
        ->and($timeouts)->toBe([3, 3]);
    Http::assertSentCount(2);
})->with('deployment OAuth providers');

it('handles OAuth timeouts without persisting a partial connection', function (GitProviderType $provider, string $phase): void {
    $logger = Log::spy();
    Http::fake(function (ClientRequest $request) use ($phase): PromiseInterface {
        if ($phase === 'token' || str_ends_with($request->url(), '/user')) {
            throw new ConnectionException('Timed out');
        }

        return Http::response(['access_token' => 'valid-token']);
    });
    $state = CreateOAuthStateAction::run($provider, 'acme', 'app');
    $errorKey = $phase === 'token' ? 'oauth_failed' : 'oauth_user_failed';

    $this->get(route('capell-deployments.oauth.' . $provider->value, [
        'code' => 'code', 'state' => $state,
    ]))->assertSessionHas('errors', fn (ViewErrorBag $errors): bool => $errors->all() === [__('capell-deployments::plugins.deployment_connection.' . $errorKey, ['provider' => $provider->getLabel()])]);

    $logger->shouldHaveReceived('warning')->once()->with(
        'capell-deployments: ' . $provider->getLabel() . ' OAuth ' . $phase . ' request failed',
        ['error' => 'Timed out'],
    );
    expect(DeploymentConnection::query()->count())->toBe(0);
})->with('deployment OAuth providers')->with(['token', 'user']);

it('connects the repository on the branch chosen before the oauth round trip', function (): void {
    $state = CreateOAuthStateAction::run(GitProviderType::GitHub, 'capell-owner', 'capell-app', defaultBranch: 'release/1.x');

    Http::fake([
        'https://github.com/login/oauth/access_token' => Http::response(['access_token' => 'github-access-token']),
        'https://api.github.com/user' => Http::response(['id' => 123, 'login' => 'capell-owner']),
        'https://api.github.com/repos/capell-owner/capell-app' => Http::response(['id' => 1, 'full_name' => 'capell-owner/capell-app']),
    ]);

    $this->get(route('capell-deployments.oauth.github', ['code' => 'github-code', 'state' => $state]))
        ->assertRedirect(DeploymentConnectionPage::getUrl());

    expect(DeploymentConnection::query()->where('repo_name', 'capell-app')->value('default_branch'))->toBe('release/1.x');
});

it("lets Capell's owner finish connecting inside an application's own panel, and nobody by a role of the application", function (): void {
    config(['capell.install.mode' => 'embedded']);
    $owner = User::factory()->create();
    resolve(UserAccess::class)->assignGlobally($owner, 'administrator');
    $owner->forceFill([DeveloperTools::COLUMN => true])->save();

    $this->get(route('capell-deployments.oauth.github', ['code' => 'c', 'state' => 'forged-state']))->assertForbidden();
    $this->actingAs($owner)->get(route('capell-deployments.oauth.github', ['code' => 'c', 'state' => 'forged-state']))->assertSessionHasErrors();
});

it('brings a person who stopped the sign-in back to Capell and says so', function (GitProviderType $provider): void {
    $state = CreateOAuthStateAction::run($provider, 'acme', 'app');

    $this->get(route('capell-deployments.oauth.' . $provider->value, ['error' => 'access_denied', 'state' => $state]), ['Referer' => 'https://github.com/'])
        ->assertRedirect(DeploymentConnectionPage::getUrl());

    Notification::assertNotified(__('capell-deployments::plugins.deployment_connection.oauth_missing_code'));
})->with('deployment OAuth providers');

it('connects nothing when the Git host does not know the repository', function (GitProviderType $provider): void {
    Http::fake(static fn (ClientRequest $request): PromiseInterface => match (true) {
        str_contains($request->url(), 'token') => Http::response(['access_token' => 'valid-token']),
        str_ends_with($request->url(), '/user') => Http::response(['id' => 1, 'account_id' => 'one']),
        default => Http::response([], 404),
    });
    $state = CreateOAuthStateAction::run($provider, 'acme', 'mistyped');

    $this->get(route('capell-deployments.oauth.' . $provider->value, ['code' => 'code', 'state' => $state]))
        ->assertRedirect(DeploymentConnectionPage::getUrl());

    Notification::assertNotified(__('capell-deployments::plugins.deployment_connection.repository_not_found', [
        'provider' => $provider->getLabel(), 'repo' => 'acme/mistyped',
    ]));
    expect(DeploymentConnection::query()->count())->toBe(0);
})->with('deployment OAuth providers');
