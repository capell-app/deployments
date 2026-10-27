<?php

declare(strict_types=1);

use Capell\Deployments\Actions\SeedDeploymentsScreenshotFixtureAction;
use Capell\Deployments\Filament\Pages\DeploymentConnectionPage;
use Capell\Deployments\Jobs\RefreshDeploymentPublicationStatusJob;
use Capell\Deployments\Models\DeploymentConnection;
use Capell\Deployments\Models\DeploymentPublication;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\Date;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Queue;

function withDeploymentsScreenshotFixtureEnvironment(Closure $callback): void
{
    putenv('CAPELL_SCREENSHOT_FIXTURE=record-state');
    putenv('CAPELL_SCREENSHOT_APP_PATH=' . base_path());

    try {
        $callback();
    } finally {
        putenv('CAPELL_SCREENSHOT_FIXTURE');
        putenv('CAPELL_SCREENSHOT_APP_PATH');
    }
}

it('seeds a connected repository with settled publications idempotently', function (): void {
    withDeploymentsScreenshotFixtureEnvironment(function (): void {
        $first = SeedDeploymentsScreenshotFixtureAction::run();
        $second = SeedDeploymentsScreenshotFixtureAction::run();

        expect($first)->toBe(['connections' => 1, 'publications' => 3])
            ->and($second)->toBe($first);
    });
});

it('refuses to seed outside the disposable screenshot environment', function (): void {
    expect(fn (): array => SeedDeploymentsScreenshotFixtureAction::run())
        ->toThrow(RuntimeException::class, 'explicit disposable local screenshot environment');
});

it('requires --force on the deployments screenshot fixture command', function (): void {
    $this->artisan('capell:deployments-screenshot-fixture')->assertFailed();
});

it('anchors screenshot dates to the current lifecycle', function (string $date): void {
    Date::setTestNow($date);

    try {
        $now = CarbonImmutable::now('UTC');

        withDeploymentsScreenshotFixtureEnvironment(function () use ($now): void {
            SeedDeploymentsScreenshotFixtureAction::run();
            expect(DeploymentPublication::query()->count())->toBe(3)
                ->and(DeploymentPublication::query()->where('status_checked_at', '<', $now->subDays(1))->count())->toBe(0)
                ->and(DeploymentPublication::query()->where('status_checked_at', '>=', $now)->count())->toBe(0);
        });
    } finally {
        Date::setTestNow();
    }
})->with(['2026-10-02 00:01:00', '2028-12-31 23:59:00']);

it('keeps the seeded settled publications settled when the history is read, including after reseeding', function (): void {
    Queue::fake();
    Http::fake();

    withDeploymentsScreenshotFixtureEnvironment(function (): void {
        SeedDeploymentsScreenshotFixtureAction::run();
        SeedDeploymentsScreenshotFixtureAction::run();
    });

    $publications = (new DeploymentConnectionPage)->getRecentPublications(DeploymentConnection::query()->firstOrFail());

    expect($publications->firstWhere('composer_package', 'capell-app/blog')?->statusLabel())->toBe((string) __('capell-deployments::plugins.deployment_connection.publish_statuses.success'));
    Queue::assertNotPushed(RefreshDeploymentPublicationStatusJob::class);
    Http::assertNothingSent();
});
