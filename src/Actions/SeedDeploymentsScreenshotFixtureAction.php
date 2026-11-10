<?php

declare(strict_types=1);

namespace Capell\Deployments\Actions;

use Capell\Deployments\Enums\GitProviderType;
use Capell\Deployments\Enums\InstallPolicy;
use Capell\Deployments\Models\DeploymentConnection;
use Capell\Deployments\Models\DeploymentPublication;
use Capell\ScreenshotFixtures\FixtureState;
use Carbon\CarbonImmutable;
use RuntimeException;

/**
 * Seeds a connected repository with settled publication history for disposable
 * screenshot runs. Publications are in terminal states so rendering the page
 * never polls the Git provider, and the token is an inert placeholder.
 */
final class SeedDeploymentsScreenshotFixtureAction
{
    /**
     * @return array{connections: int, publications: int}
     */
    public static function run(): array
    {
        self::assertDisposableScreenshotEnvironment();

        require_once (str_contains(__DIR__, '/vendor/capell-app/') ? dirname(__DIR__, 5) : dirname(__DIR__, 4)) . '/scripts/screenshots/FixtureState.php';
        FixtureState::boot();

        $connection = DeploymentConnection::query()->firstOrNew([
            'provider' => GitProviderType::GitHub,
            'repo_owner' => 'northwind',
            'repo_name' => 'capell-site',
        ]);

        $connection->fill([
            'default_branch' => 'main',
            'install_policy' => InstallPolicy::PullRequestManual,
            'metadata' => ['screenshot_fixture' => true],
            'is_active' => true,
            'token_expires_at' => null,
        ]);
        $connection->setAttribute('access_token_encrypted', 'screenshot-fixture-placeholder-token');
        $connection->save();

        // Dates hang off one seed-time anchor so captures always read as current
        // and each status stays consistent with its dates.
        $checkedAt = CarbonImmutable::now('UTC')->startOfMinute()->subMinutes(5);

        foreach ([
            ['capell-app/blog', '^4.2', 'capell/install-blog', 'a1b2c3d4e5f60718293a4b5c6d7e8f9012345678', 4182, 'success', false],
            ['capell-app/newsletter', '^4.1', 'capell/install-newsletter', 'b2c3d4e5f60718293a4b5c6d7e8f901234567890', 4190, 'failure', false],
            ['capell-app/bookings', '^4.0', null, null, null, 'dry_run', true],
        ] as $index => [$package, $constraint, $branch, $sha, $pullRequestId, $status, $dryRun]) {
            DeploymentPublication::query()->updateOrCreate(
                ['deployment_connection_id' => $connection->getKey(), 'composer_package' => $package],
                [
                    'provider' => GitProviderType::GitHub,
                    'repo_owner' => 'northwind',
                    'repo_name' => 'capell-site',
                    'constraint' => $constraint,
                    'branch_name' => $branch,
                    'commit_sha' => $sha,
                    'pull_request_id' => $pullRequestId,
                    'pull_request_url' => $pullRequestId === null ? null : 'https://github.com/northwind/capell-site/pull/' . $pullRequestId,
                    'status' => $status,
                    'dry_run' => $dryRun,
                    'check_evidence_version' => $dryRun ? null : DeploymentPublication::CHECK_EVIDENCE_VERSION,
                    'status_checked_at' => $checkedAt->subMinutes($index * 30),
                ],
            );
        }

        return [
            'connections' => DeploymentConnection::query()->where('is_active', true)->count(),
            'publications' => DeploymentPublication::query()->where('deployment_connection_id', $connection->getKey())->count(),
        ];
    }

    private static function assertDisposableScreenshotEnvironment(): void
    {
        $configuredAppPath = getenv('CAPELL_SCREENSHOT_APP_PATH');
        $basePath = realpath(base_path());
        $appPath = is_string($configuredAppPath) ? realpath($configuredAppPath) : false;
        $environment = app()->bound('config') ? config('app.env') : getenv('APP_ENV');

        throw_unless(
            in_array($environment, ['local', 'testing'], true)
                && in_array(getenv('CAPELL_SCREENSHOT_FIXTURE'), ['1', 'true', 'record-state'], true)
                && is_string($basePath)
                && is_string($appPath)
                && $basePath === $appPath
                && ($basePath === realpath((str_contains(__DIR__, '/vendor/capell-app/') ? dirname(__DIR__, 5) : dirname(__DIR__, 4)) . '/vendor/orchestra/testbench-core/laravel')
                    || str_starts_with($basePath, (str_contains(__DIR__, '/vendor/capell-app/') ? dirname(__DIR__, 5) : dirname(__DIR__, 4)) . '/tmp/testbench-skeletons/')),
            RuntimeException::class,
            'Deployments screenshot fixtures require the explicit disposable local screenshot environment.',
        );
    }
}
