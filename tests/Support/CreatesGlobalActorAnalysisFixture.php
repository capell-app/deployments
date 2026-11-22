<?php

declare(strict_types=1);

namespace Capell\Deployments\Tests\Support;

use Capell\Deployments\Tests\TestCase;

/**
 * Static-analysis anchor for the Pest trait binding. Pest composes CreatesGlobalActor
 * dynamically through `uses()`, which PHPStan cannot see on its own.
 */
abstract class CreatesGlobalActorAnalysisFixture extends TestCase
{
    use CreatesGlobalActor;
}
