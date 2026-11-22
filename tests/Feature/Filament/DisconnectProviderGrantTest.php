<?php

declare(strict_types=1);

use Capell\Deployments\Filament\Pages\DeploymentConnectionPage;
use Capell\Deployments\Models\DeploymentConnection;
use Capell\Deployments\Models\DeploymentPublication;
use Capell\Deployments\Tests\Support\CreatesGlobalActor;
use Capell\Tests\Support\Concerns\CreatesAdminUser;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Http;
use Spatie\Permission\Models\Permission;

uses(CreatesAdminUser::class, CreatesGlobalActor::class);

beforeEach(function (): void {
    Permission::findOrCreate('Manage:DeploymentConnectionPage', 'web');
    $this->actingAs($this->globalActorWith('Manage:DeploymentConnectionPage'));
    config([
        'capell-deployments.oauth.github.client_id' => 'client',
        'capell-deployments.oauth.github.client_secret' => 'secret',
        'capell-deployments.oauth.gitlab.client_id' => 'client',
        'capell-deployments.oauth.gitlab.client_secret' => 'secret',
    ]);
});

it('revokes provider credentials before disconnecting and retains publication history', function (string $provider, string $url, string $method, string $tokenKey): void {
    Http::preventStrayRequests();
    Http::fake(['*' => Http::response([], 200)]);
    $connection = DeploymentConnection::factory()->{$provider}()->create(['access_token_encrypted' => 'provider-token']);
    $publication = DeploymentPublication::query()->create([
        'deployment_connection_id' => $connection->id,
        'provider' => $connection->provider,
        'repo_owner' => $connection->repo_owner,
        'repo_name' => $connection->repo_name,
        'composer_package' => 'capell/example',
        'status' => 'pending',
        'dry_run' => false,
    ]);

    (new DeploymentConnectionPage)->disconnect($connection->id);

    Http::assertSent(fn (Request $request): bool => $request->url() === $url
        && $request->method() === $method && $request[$tokenKey] === 'provider-token');
    expect($connection->refresh()->is_active)->toBeFalse()
        ->and($connection->access_token_encrypted)->toBe('')
        ->and($publication->fresh())->not->toBeNull();
})->with([
    'github' => ['github', 'https://api.github.com/applications/client/token', 'DELETE', 'access_token'],
    'gitlab' => ['gitlab', 'https://gitlab.com/oauth/revoke', 'POST', 'token'],
]);

it('retains credentials for a revocation retry when the provider refuses disconnect', function (): void {
    Http::fake(['*' => Http::response([], 503)]);
    $connection = DeploymentConnection::factory()->github()->create(['access_token_encrypted' => 'provider-token']);

    (new DeploymentConnectionPage)->disconnect($connection->id);

    expect($connection->refresh()->is_active)->toBeTrue()
        ->and($connection->access_token_encrypted)->toBe('provider-token');
});
