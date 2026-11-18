<?php

declare(strict_types=1);

namespace Capell\Deployments\Actions;

use Capell\Deployments\Enums\GitProviderType;
use Capell\Deployments\Models\DeploymentConnection;
use Carbon\CarbonImmutable;
use DateTimeInterface;
use Illuminate\Contracts\Cache\Lock;
use Illuminate\Contracts\Cache\LockProvider;
use Illuminate\Contracts\Cache\LockTimeoutException;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\Client\RequestException;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;
use Lorisleiva\Actions\Concerns\AsFake;
use Lorisleiva\Actions\Concerns\AsObject;
use RuntimeException;

/**
 * @method static DeploymentConnection run(DeploymentConnection $connection)
 */
final class RefreshProviderTokenAction
{
    use AsFake;
    use AsObject;

    private const int LOCK_WAIT_SECONDS = 15;

    public static function lockKey(DeploymentConnection $connection): string
    {
        return sprintf('capell-deployments:token-refresh:%d', $connection->id);
    }

    public static function lockSeconds(): int
    {
        $timeout = config('capell-deployments.http_timeout', 10);

        return max(30, (is_numeric($timeout) ? max(1, (int) $timeout) : 10) + 10);
    }

    public static function tokenLock(DeploymentConnection $connection): Lock
    {
        $configuredStore = config('capell-deployments.publish_lock_store');
        $store = Cache::store(is_string($configuredStore) && $configuredStore !== '' ? $configuredStore : null)->getStore();
        throw_unless($store instanceof LockProvider, RuntimeException::class, 'The configured Deployments token lock store cannot hold locks.');

        return $store->lock(self::lockKey($connection), self::lockSeconds());
    }

    public function handle(DeploymentConnection $connection): DeploymentConnection
    {
        if (! $this->shouldRefresh($connection) || $connection->provider === GitProviderType::GitHub) {
            return $connection;
        }

        // GitLab and Bitbucket rotate the refresh token on use, so two parallel
        // refreshes would let the loser present a revoked token and break the
        // connection. Serialise per connection and re-read under the lock.
        $lock = self::tokenLock($connection);

        try {
            $refreshed = $lock->block(self::LOCK_WAIT_SECONDS, function () use ($connection): DeploymentConnection {
                $current = $connection->fresh() ?? $connection;

                if (! $current->is_active || ! $this->shouldRefresh($current)) {
                    return $current;
                }

                return match ($current->provider) {
                    GitProviderType::GitLab => $this->refreshGitLab($current),
                    GitProviderType::Bitbucket => $this->refreshBitbucket($current),
                    GitProviderType::GitHub => $current,
                };
            });

            return $refreshed instanceof DeploymentConnection ? $refreshed : $connection;
        } catch (LockTimeoutException) {
            return $connection->fresh() ?? $connection;
        }
    }

    private function shouldRefresh(DeploymentConnection $connection): bool
    {
        if (! is_string($connection->refresh_token_encrypted) || $connection->refresh_token_encrypted === '') {
            return false;
        }

        if (! $connection->token_expires_at instanceof DateTimeInterface) {
            return false;
        }

        return CarbonImmutable::instance($connection->token_expires_at)->subMinute()->isPast();
    }

    private function refreshGitLab(DeploymentConnection $connection): DeploymentConnection
    {
        try {
            $tokenResponse = Http::connectTimeout(5)->timeout($this->httpTimeout())
                ->post('https://gitlab.com/oauth/token', [
                    'client_id' => config('capell-deployments.oauth.gitlab.client_id'),
                    'client_secret' => config('capell-deployments.oauth.gitlab.client_secret'),
                    'grant_type' => 'refresh_token',
                    'refresh_token' => $connection->refresh_token_encrypted,
                ])
                ->throw()
                ->json();
            $tokenResponse = $this->responseMap($tokenResponse);
        } catch (ConnectionException|RequestException $connectionException) {
            Log::warning('capell-deployments: GitLab OAuth token refresh request failed', [
                'connection_id' => $connection->getKey(),
                'error' => $connectionException->getMessage(),
            ]);

            return $connection;
        }

        return $this->persistTokenResponse($connection, $tokenResponse);
    }

    private function refreshBitbucket(DeploymentConnection $connection): DeploymentConnection
    {
        try {
            $tokenResponse = Http::withBasicAuth(
                $this->configString('capell-deployments.oauth.bitbucket.client_id'),
                $this->configString('capell-deployments.oauth.bitbucket.client_secret'),
            )
                ->asForm()
                ->connectTimeout(5)
                ->timeout($this->httpTimeout())
                ->post('https://bitbucket.org/site/oauth2/access_token', [
                    'grant_type' => 'refresh_token',
                    'refresh_token' => $connection->refresh_token_encrypted,
                ])
                ->throw()
                ->json();
            $tokenResponse = $this->responseMap($tokenResponse);
        } catch (ConnectionException|RequestException $connectionException) {
            Log::warning('capell-deployments: Bitbucket OAuth token refresh request failed', [
                'connection_id' => $connection->getKey(),
                'error' => $connectionException->getMessage(),
            ]);

            return $connection;
        }

        return $this->persistTokenResponse($connection, $tokenResponse);
    }

    /**
     * @param  array<string, mixed>  $tokenResponse
     */
    private function persistTokenResponse(DeploymentConnection $connection, array $tokenResponse): DeploymentConnection
    {
        $accessToken = $tokenResponse['access_token'] ?? null;

        if (! is_string($accessToken) || $accessToken === '') {
            return $connection;
        }

        $refreshToken = $tokenResponse['refresh_token'] ?? null;
        $expiresIn = $tokenResponse['expires_in'] ?? null;

        $connection->forceFill([
            'access_token_encrypted' => $accessToken,
            'refresh_token_encrypted' => is_string($refreshToken) && $refreshToken !== ''
                ? $refreshToken
                : $connection->refresh_token_encrypted,
            'token_expires_at' => is_numeric($expiresIn)
                ? CarbonImmutable::now()->addSeconds(max(1, (int) $expiresIn))
                : null,
        ])->save();

        return $connection->refresh();
    }

    private function httpTimeout(): int
    {
        $timeout = config('capell-deployments.http_timeout', 10);

        if (is_int($timeout)) {
            return max(1, $timeout);
        }

        return is_string($timeout) && ctype_digit($timeout) ? max(1, (int) $timeout) : 10;
    }

    private function configString(string $key): string
    {
        $value = config($key);

        return is_string($value) ? $value : '';
    }

    /**
     * @return array<string, mixed>
     */
    private function responseMap(mixed $response): array
    {
        if (! is_array($response)) {
            return [];
        }

        $map = [];

        foreach ($response as $key => $value) {
            if (is_string($key)) {
                $map[$key] = $value;
            }
        }

        return $map;
    }
}
