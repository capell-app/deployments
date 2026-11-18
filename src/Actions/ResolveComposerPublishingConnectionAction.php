<?php

declare(strict_types=1);

namespace Capell\Deployments\Actions;

use Capell\Deployments\Models\DeploymentConnection;
use Illuminate\Database\Eloquent\ModelNotFoundException;
use LogicException;
use Lorisleiva\Actions\Concerns\AsFake;
use Lorisleiva\Actions\Concerns\AsObject;

/**
 * Chooses the repository that receives Composer requirement changes.
 *
 * Publishing needs exactly one active connection: with none the caller falls
 * back to running Composer itself, and with several the change could land in
 * the wrong repository, so the choice is refused.
 *
 * @method static DeploymentConnection run()
 */
final class ResolveComposerPublishingConnectionAction
{
    use AsFake;
    use AsObject;

    public function handle(): DeploymentConnection
    {
        $connections = DeploymentConnection::query()
            ->where('is_active', true)
            ->limit(2)
            ->get();

        throw_if(
            $connections->count() > 1,
            LogicException::class,
            'Deployments cannot choose a Composer publishing repository because multiple active deployment connections exist. Publish with PublishComposerRequirementAction and an explicit DeploymentConnection.',
        );

        $connection = $connections->first();

        throw_unless(
            $connection instanceof DeploymentConnection,
            (new ModelNotFoundException)->setModel(DeploymentConnection::class),
        );

        return $connection;
    }
}
