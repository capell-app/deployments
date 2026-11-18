<?php

declare(strict_types=1);

use Capell\Deployments\Enums\GitProviderType;
use Capell\Deployments\Enums\InstallPolicy;
use Capell\Deployments\Exceptions\DeploymentConnectionNeedsReconnectException;
use Capell\Deployments\Models\DeploymentConnection;
use Illuminate\Support\Facades\DB;

it('encrypts access_token at rest', function (): void {
    $connection = new DeploymentConnection([
        'provider' => GitProviderType::GitHub,
        'repo_owner' => 'acme',
        'repo_name' => 'app',
        'install_policy' => InstallPolicy::PullRequestAutoMerge,
    ]);
    $connection->forceFill([
        'access_token_encrypted' => 'plain-token-abc',
    ])->save();

    $connection->refresh();
    $databaseRecord = DB::table('deployment_connections')->first();

    throw_unless($databaseRecord instanceof stdClass, RuntimeException::class, 'Expected deployment connection database record to exist.');

    expect($connection->access_token_encrypted)->toBe('plain-token-abc');
    expect($databaseRecord->access_token_encrypted)
        ->not->toBe('plain-token-abc');
});

it('exposes the repo coordinate as a string', function (): void {
    $connection = DeploymentConnection::factory()->github()->create([
        'repo_owner' => 'acme',
        'repo_name' => 'app',
    ]);

    expect($connection->repoCoordinate())->toBe('acme/app');
});

it('never serialises provider tokens', function (): void {
    $connection = DeploymentConnection::factory()->github()->create();
    $connection->forceFill([
        'access_token_encrypted' => 'secret-access-token',
        'refresh_token_encrypted' => 'secret-refresh-token',
    ])->save();

    $serialised = json_encode($connection->fresh(), JSON_THROW_ON_ERROR);

    expect($serialised)->not->toContain('secret-access-token')
        ->and($serialised)->not->toContain('secret-refresh-token')
        ->and($serialised)->not->toContain('access_token_encrypted')
        ->and($connection->fresh()?->toArray())->not->toHaveKey('refresh_token_encrypted');
});

it('reports a reconnect state and refuses provider calls when stored tokens cannot be decrypted', function (): void {
    $connection = DeploymentConnection::factory()->github()->create();
    $connection->forceFill(['access_token_encrypted' => 'readable-token'])->save();

    expect($connection->fresh()?->needsReconnect())->toBeFalse()
        ->and($connection->fresh()?->usableAccessToken())->toBe('readable-token');

    DB::table('deployment_connections')->where('id', $connection->id)->update([
        'access_token_encrypted' => 'written-with-a-previous-app-key',
    ]);

    $broken = $connection->fresh();

    expect($broken?->needsReconnect())->toBeTrue()
        ->and(fn (): string => (string) $broken?->usableAccessToken())
        ->toThrow(DeploymentConnectionNeedsReconnectException::class);
});
