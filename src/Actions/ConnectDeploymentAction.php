<?php

declare(strict_types=1);

namespace Capell\Deployments\Actions;

use Capell\Deployments\Enums\GitProviderType;
use Capell\Deployments\Enums\InstallPolicy;
use Capell\Deployments\Models\DeploymentConnection;
use Capell\Deployments\Services\GitProvider\GitProviderFactory;
use Capell\Deployments\Services\GitProvider\VerifiesDeploymentRepositoryIdentity;
use Carbon\CarbonImmutable;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Validation\ValidationException;
use Lorisleiva\Actions\Concerns\AsFake;
use Lorisleiva\Actions\Concerns\AsObject;

/**
 * @method static DeploymentConnection run(GitProviderType $provider, string $repoOwner, string $repoName, string $accessToken, ?string $refreshToken = null, ?string $defaultBranch = 'main', InstallPolicy $installPolicy = InstallPolicy::PullRequestManual, ?int $expiresIn = null)
 */
final class ConnectDeploymentAction
{
    use AsFake;
    use AsObject;

    public function __construct(private readonly GitProviderFactory $factory) {}

    public function handle(
        GitProviderType $provider,
        string $repoOwner,
        string $repoName,
        string $accessToken,
        ?string $refreshToken = null,
        ?string $defaultBranch = 'main',
        InstallPolicy $installPolicy = InstallPolicy::PullRequestManual,
        ?int $expiresIn = null,
    ): DeploymentConnection {
        $connection = DeploymentConnection::query()->firstOrNew([
            'provider' => $provider->value,
            'repo_owner' => $repoOwner,
            'repo_name' => $repoName,
        ]);

        // Encrypted token columns are excluded from $fillable on the model so they
        // can never be assigned through Filament form state or HTTP input. Include
        // them in the same save as new rows because access_token_encrypted is
        // required at the database layer.
        $connection->forceFill([
            'default_branch' => $defaultBranch ?? 'main',
            'install_policy' => in_array($installPolicy, InstallPolicy::offered(), true) ? $installPolicy : InstallPolicy::PullRequestManual,
            'is_active' => true,
            'access_token_encrypted' => $accessToken,
            'refresh_token_encrypted' => $refreshToken,
            'token_expires_at' => $expiresIn === null ? null : CarbonImmutable::now()->addSeconds(max(1, $expiresIn)),
        ]);

        $this->assertHostKnowsRepository($connection);
        $connection->save();

        return $connection;
    }

    /** A mistyped name would look connected until the first publish, so the host is asked before anything is stored. */
    private function assertHostKnowsRepository(DeploymentConnection $connection): void
    {
        $provider = $this->factory->for($connection);

        if (! $provider instanceof VerifiesDeploymentRepositoryIdentity) {
            return;
        }

        try {
            $known = $provider->repositoryIdentity($connection) !== null;
        } catch (ConnectionException) {
            $known = false;
        }

        if (! $known) {
            throw ValidationException::withMessages(['repository' => __('capell-deployments::plugins.deployment_connection.repository_not_found', [
                'provider' => $connection->provider->getLabel(),
                'repo' => $connection->repoCoordinate(),
            ])]);
        }
    }
}
