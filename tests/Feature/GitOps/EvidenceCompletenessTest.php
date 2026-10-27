<?php

declare(strict_types=1);

use Capell\Deployments\Actions\RefreshDeploymentPublicationStatusAction;
use Capell\Deployments\Models\DeploymentConnection;
use Capell\Deployments\Models\DeploymentPublication;
use Capell\Deployments\Services\GitProvider\GitProviderFactory;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Http;

it('withholds success for missing or mismatched evidence totals', function (string $provider, array $body, array $headers): void {
    Http::preventStrayRequests();
    Http::fake(['*' => Http::response($body, 200, $headers)]);
    $connection = DeploymentConnection::factory()->{$provider}()->create();
    expect(resolve(GitProviderFactory::class)->for($connection)->getDeployStatus($connection, 'sha'))->toBe('pending');
})->with([
    'github missing count with next page' => ['github', ['check_runs' => [['status' => 'completed', 'conclusion' => 'success']]], ['Link' => '<https://api.github.com/repos/acme/app/commits/sha/check-runs?page=2>; rel="next"']],
    'bitbucket truncated statuses' => ['bitbucket', ['size' => 2, 'values' => [['state' => 'SUCCESSFUL']]], []],
    'gitlab missing total' => ['gitlab', [['status' => 'success']], []],
]);

it('combines GitHub commit statuses with check runs', function (): void {
    Http::preventStrayRequests();
    Http::fake([
        '*/check-runs*' => Http::response(['total_count' => 1, 'check_runs' => [['status' => 'completed', 'conclusion' => 'success']]]),
        '*/status*' => Http::response(['total_count' => 1, 'statuses' => [['state' => 'failure']]]),
    ]);
    $connection = DeploymentConnection::factory()->github()->create();
    expect(resolve(GitProviderFactory::class)->for($connection)->getDeployStatus($connection, 'sha'))->toBe('failure');
    Http::assertSentCount(2);
});

it('aggregates all evidence pages before deciding', function (string $provider, string $lastState, string $expected): void {
    Http::preventStrayRequests();
    $connection = DeploymentConnection::factory()->{$provider}()->create(['repo_owner' => 'acme', 'repo_name' => 'app']);
    $calls = 0;
    Http::fake(function (Request $request) use ($provider, $lastState, &$calls) {
        $requestPath = parse_url($request->url(), PHP_URL_PATH);
        if (is_string($requestPath) && str_ends_with($requestPath, '/status')) {
            return Http::response(['total_count' => 0, 'statuses' => []]);
        }

        $calls++;
        $pageValue = $request['page'] ?? 1;
        throw_unless(is_int($pageValue) || (is_string($pageValue) && ctype_digit($pageValue)), LogicException::class, 'Expected an integer evidence page.');
        $page = (int) $pageValue;
        $state = $page === 1 ? 'success' : $lastState;

        return match ($provider) {
            'github' => Http::response(['total_count' => 2, 'check_runs' => [['status' => 'completed', 'id' => $page, 'conclusion' => $state]]], 200, $page === 1 ? ['Link' => '<https://api.github.com/repos/acme/app/commits/sha/check-runs?page=2>; rel="next"'] : []),
            'bitbucket' => Http::response(['size' => 2, 'values' => [['key' => 'build-' . $page, 'state' => $state === 'success' ? 'SUCCESSFUL' : 'FAILED']], ...($page === 1 ? ['next' => 'https://api.bitbucket.org/2.0/repositories/acme/app/commit/sha/statuses?page=2'] : [])]),
            'gitlab' => Http::response([['id' => $page, 'status' => $state === 'failure' ? 'failed' : $state]], 200, ['X-Total' => '2', 'X-Next-Page' => $page === 1 ? '2' : '']),
            default => throw new LogicException('Unsupported provider fixture.'),
        };
    });
    expect(resolve(GitProviderFactory::class)->for($connection)->getDeployStatus($connection, 'sha'))->toBe($expected)
        ->and($calls)->toBe(2);
})->with(['github', 'gitlab', 'bitbucket'])->with([
    'green second page' => ['success', 'success'],
    'red second page' => ['failure', 'failure'],
]);

it('revalidates a legacy success even if recently checked', function (): void {
    Http::preventStrayRequests();
    Http::fake(['*' => Http::response(['total_count' => 1, 'check_runs' => [['status' => 'completed', 'conclusion' => 'failure']]])]);
    $connection = DeploymentConnection::factory()->github()->create();
    $publication = DeploymentPublication::query()->create([
        'provider' => $connection->provider, 'repo_owner' => $connection->repo_owner, 'repo_name' => $connection->repo_name,
        'composer_package' => 'capell/example', 'dry_run' => false, 'deployment_connection_id' => $connection->getKey(),
        'commit_sha' => 'sha', 'status' => 'success', 'status_checked_at' => now(),
    ]);
    expect($publication->statusLabel())->toBe(__('capell-deployments::plugins.deployment_connection.publish_statuses.pending'));
    RefreshDeploymentPublicationStatusAction::run($publication, $connection);
    expect($publication->refresh()->status)->toBe('failure');
    Http::assertSentCount(2);
});

it('never counts a repeated GitHub check as a second evidence page', function (): void {
    Http::preventStrayRequests();
    $calls = 0;
    Http::fake(function (Request $request) use (&$calls) {
        $requestPath = parse_url($request->url(), PHP_URL_PATH);
        if (is_string($requestPath) && str_ends_with($requestPath, '/status')) {
            return Http::response(['total_count' => 0, 'statuses' => []]);
        }

        $calls++;

        return Http::response(
            ['total_count' => 2, 'check_runs' => [['id' => 42, 'status' => 'completed', 'conclusion' => 'success']]],
            200,
            $calls === 1 ? ['Link' => '<https://api.github.com/repos/acme/app/commits/sha/check-runs?page=2>; rel="next"'] : [],
        );
    });
    $connection = DeploymentConnection::factory()->github()->create(['repo_owner' => 'acme', 'repo_name' => 'app']);
    expect(resolve(GitProviderFactory::class)->for($connection)->getDeployStatus($connection, 'sha'))->toBe('pending');
});

it('aggregates paginated legacy GitHub status contexts even without check runs', function (string $lastState, string $expected): void {
    Http::preventStrayRequests();
    Http::fake(function (Request $request) use ($lastState) {
        if (str_contains($request->url(), '/check-runs')) {
            return Http::response(['total_count' => 0, 'check_runs' => []]);
        }

        $pageValue = $request['page'] ?? 1;
        throw_unless(is_int($pageValue) || (is_string($pageValue) && ctype_digit($pageValue)), LogicException::class, 'Expected an integer evidence page.');
        $page = (int) $pageValue;

        return Http::response(
            ['total_count' => 2, 'statuses' => [['context' => 'build-' . $page, 'state' => $page === 1 ? 'success' : $lastState]]],
            200,
            $page === 1 ? ['Link' => '<https://api.github.com/repos/acme/app/commits/sha/status?page=2>; rel="next"'] : [],
        );
    });
    $connection = DeploymentConnection::factory()->github()->create(['repo_owner' => 'acme', 'repo_name' => 'app']);
    expect(resolve(GitProviderFactory::class)->for($connection)->getDeployStatus($connection, 'sha'))->toBe($expected);
    Http::assertSentCount(3);
})->with([['success', 'success'], ['error', 'failure'], ['pending', 'pending']]);

it('keeps contradictory or unsafe pagination pending', function (array $firstHeaders, array $secondBody): void {
    Http::preventStrayRequests();
    Http::fake([
        '*/status' => Http::response(['total_count' => 0, 'statuses' => []]),
        '*/check-runs*' => Http::sequence()
            ->push(['total_count' => 2, 'check_runs' => [['id' => 1, 'status' => 'completed', 'conclusion' => 'success']]], 200, $firstHeaders)
            ->push($secondBody),
    ]);
    $connection = DeploymentConnection::factory()->github()->create(['repo_owner' => 'acme', 'repo_name' => 'app']);
    expect(resolve(GitProviderFactory::class)->for($connection)->getDeployStatus($connection, 'sha'))->toBe('pending');
})->with([
    'changing total' => [['Link' => '<https://api.github.com/repos/acme/app/commits/sha/check-runs?page=2>; rel="next"'], ['total_count' => 3, 'check_runs' => [['id' => 2, 'status' => 'completed', 'conclusion' => 'success']]]],
    'foreign host' => [['Link' => '<https://foreign.example/check-runs?page=2>; rel="next"'], []],
    'repeated page' => [['Link' => '<https://api.github.com/repos/acme/app/commits/sha/check-runs?page=1>; rel="next"'], []],
    'missing page' => [['Link' => '<https://api.github.com/repos/acme/app/commits/sha/check-runs?page=2>; rel="next"'], []],
]);

it('leaves evidence pending when the bounded page budget is exhausted', function (): void {
    Http::preventStrayRequests();
    $calls = 0;
    Http::fake(function (Request $request) use (&$calls) {
        $calls++;
        $pageValue = $request['page'] ?? 1;
        throw_unless(is_int($pageValue) || (is_string($pageValue) && ctype_digit($pageValue)), LogicException::class, 'Expected an integer evidence page.');
        $page = (int) $pageValue;

        return Http::response(['size' => 21, 'values' => [['key' => 'build-' . $page, 'state' => 'SUCCESSFUL']],
            'next' => 'https://api.bitbucket.org/2.0/repositories/acme/app/commit/sha/statuses?page=' . ($page + 1)]);
    });
    $connection = DeploymentConnection::factory()->bitbucket()->create(['repo_owner' => 'acme', 'repo_name' => 'app']);
    expect(resolve(GitProviderFactory::class)->for($connection)->getDeployStatus($connection, 'sha'))->toBe('pending')
        ->and($calls)->toBe(20);
});

it('upgrades existing publication rows without granting them evidence provenance', function (): void {
    $migration = require dirname(__DIR__, 3) . '/database/migrations/2026_10_22_000001_add_check_evidence_version_to_deployment_publications.php';
    $migration->down();

    $connection = DeploymentConnection::factory()->github()->create();
    $publication = DeploymentPublication::query()->create([
        'deployment_connection_id' => $connection->id, 'provider' => $connection->provider,
        'repo_owner' => $connection->repo_owner, 'repo_name' => $connection->repo_name,
        'composer_package' => 'capell/legacy', 'commit_sha' => 'legacy-sha', 'status' => 'success', 'dry_run' => false,
    ]);
    $migration->up();
    $migration->up();
    expect($publication->refresh()->check_evidence_version)->toBeNull()
        ->and($publication->hasUnverifiedSuccess())->toBeTrue()
        ->and($publication->needsEvidenceRefresh())->toBeTrue();
});
