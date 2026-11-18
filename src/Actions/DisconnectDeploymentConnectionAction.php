<?php

declare(strict_types=1);

namespace Capell\Deployments\Actions;

use Capell\Deployments\Data\DeploymentDisconnectResultData;
use Capell\Deployments\Enums\GitProviderType;
use Capell\Deployments\Models\DeploymentConnection;
use Illuminate\Support\Facades\Http;
use Lorisleiva\Actions\Concerns\AsFake;
use Lorisleiva\Actions\Concerns\AsObject;
use RuntimeException;

final class DisconnectDeploymentConnectionAction
{
    use AsFake;
    use AsObject;

    public function handle(DeploymentConnection $connection): DeploymentDisconnectResultData
    {
        // Share token ownership with refresh: a rotation cannot race revocation.
        $result = RefreshProviderTokenAction::tokenLock($connection)
            ->block(15, fn (): DeploymentDisconnectResultData => $this->disconnect($connection->fresh() ?? $connection));
        throw_unless($result instanceof DeploymentDisconnectResultData, RuntimeException::class, 'The provider disconnect did not return a result.');

        return $result;
    }

    private function disconnect(DeploymentConnection $connection): DeploymentDisconnectResultData
    {
        $revoked = false;
        $token = $connection->access_token_encrypted;
        $type = $connection->provider;
        $provider = $type->value;
        $clientId = config("capell-deployments.oauth.{$provider}.client_id");
        $clientSecret = config("capell-deployments.oauth.{$provider}.client_secret");
        $timeout = config('capell-deployments.http_timeout', 10);

        if ($type !== GitProviderType::Bitbucket
            && is_string($token) && $token !== ''
            && is_string($clientId) && $clientId !== ''
            && is_string($clientSecret) && $clientSecret !== '') {
            $request = Http::connectTimeout(5)->timeout(is_numeric($timeout) ? max(1, (int) $timeout) : 10);
            $response = match ($type) {
                GitProviderType::GitHub => $request->withBasicAuth($clientId, $clientSecret)
                    ->acceptJson()->delete('https://api.github.com/applications/' . rawurlencode($clientId) . '/token', ['access_token' => $token]),
                GitProviderType::GitLab => $request->asForm()->post('https://gitlab.com/oauth/revoke', [
                    'client_id' => $clientId, 'client_secret' => $clientSecret, 'token' => $token,
                ]),
            };
            $response->throw();
            $revoked = true;
        }

        // Keep the row and its publication history. If the provider cannot be
        // contacted, throw before discarding the token so revocation is retryable.
        $connection->forceFill([
            'is_active' => false,
            'access_token_encrypted' => '',
            'refresh_token_encrypted' => null,
            'token_expires_at' => null,
        ])->save();

        return new DeploymentDisconnectResultData($revoked);
    }
}
