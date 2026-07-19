<?php

declare(strict_types=1);

namespace Capell\Deployments\Jobs;

use Capell\Deployments\Actions\RefreshDeploymentPublicationStatusAction;
use Capell\Deployments\Models\DeploymentConnection;
use Capell\Deployments\Models\DeploymentPublication;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldBeUnique;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\InteractsWithQueue;
use Illuminate\Queue\SerializesModels;
use Illuminate\Support\Facades\Log;
use Throwable;

final class RefreshDeploymentPublicationStatusJob implements ShouldBeUnique, ShouldQueue
{
    use Dispatchable;
    use InteractsWithQueue;
    use Queueable;
    use SerializesModels;

    public int $tries = 3;

    public int $timeout = 60;

    public int $uniqueFor = 300;

    /** @var array<int, int> */
    public array $backoff = [5, 30, 120];

    public function __construct(public readonly int $publicationId) {}

    public function handle(): void
    {
        $publication = DeploymentPublication::query()->find($this->publicationId);

        if (! $publication instanceof DeploymentPublication) {
            return;
        }

        $connection = DeploymentConnection::query()->find($publication->deployment_connection_id);

        if (! $connection instanceof DeploymentConnection || ! $connection->is_active) {
            return;
        }

        RefreshDeploymentPublicationStatusAction::run($publication, $connection);
    }

    public function uniqueId(): string
    {
        return (string) $this->publicationId;
    }

    public function failed(?Throwable $throwable): void
    {
        Log::warning('Deployment publication status refresh failed.', [
            'exception' => $throwable,
            'publication_id' => $this->publicationId,
        ]);
    }
}
