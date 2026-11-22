<?php

declare(strict_types=1);

namespace Capell\Deployments\Console\Commands;

use Capell\Deployments\Actions\SyncMarketplaceAwaitedPublicationsAction;
use Illuminate\Console\Command;

final class SyncMarketplaceAwaitedPublicationsCommand extends Command
{
    protected $signature = 'capell:deployments:sync-marketplace-publications';

    protected $description = 'Refresh the publications Marketplace installs are waiting for, and fail installs whose publication can no longer deploy.';

    public function handle(): int
    {
        $count = SyncMarketplaceAwaitedPublicationsAction::run();

        $this->components->info((string) __('capell-deployments::plugins.deployment_connection.marketplace_sync_result', ['count' => $count]));

        return self::SUCCESS;
    }
}
