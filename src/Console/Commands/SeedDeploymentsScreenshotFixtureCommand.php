<?php

declare(strict_types=1);

namespace Capell\Deployments\Console\Commands;

use Capell\Deployments\Actions\SeedDeploymentsScreenshotFixtureAction;
use Illuminate\Console\Command;
use Throwable;

final class SeedDeploymentsScreenshotFixtureCommand extends Command
{
    protected $signature = 'capell:deployments-screenshot-fixture {--force : Confirm an intentional disposable screenshot seed}';

    protected $description = 'Seed Deployments record state for an explicit disposable screenshot run';

    public function handle(): int
    {
        if (! $this->option('force')) {
            $this->error('Refusing to seed screenshot fixtures without --force.');

            return self::FAILURE;
        }

        try {
            $counts = SeedDeploymentsScreenshotFixtureAction::run();
        } catch (Throwable $exception) {
            $this->error($exception->getMessage());

            return self::FAILURE;
        }

        $this->info(sprintf('Deployments screenshot fixture initialized with %d publications.', $counts['publications']));

        return self::SUCCESS;
    }
}
