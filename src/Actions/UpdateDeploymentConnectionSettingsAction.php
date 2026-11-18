<?php

declare(strict_types=1);

namespace Capell\Deployments\Actions;

use Capell\Deployments\Data\DeploymentConnectionSettingsData;
use Capell\Deployments\Enums\GitProviderType;
use Capell\Deployments\Enums\InstallPolicy;
use Capell\Deployments\Models\DeploymentConnection;
use Illuminate\Validation\ValidationException;
use Lorisleiva\Actions\Concerns\AsFake;
use Lorisleiva\Actions\Concerns\AsObject;

final class UpdateDeploymentConnectionSettingsAction
{
    use AsFake;
    use AsObject;

    public function handle(DeploymentConnection $connection, DeploymentConnectionSettingsData $settings): void
    {
        $branch = DeploymentConnectionSettingsData::normaliseBranch($settings->defaultBranch);
        if ($branch === null) {
            throw ValidationException::withMessages(['default_branch' => __('capell-deployments::plugins.deployment_connection.branch_invalid')]);
        }
        if ($connection->provider === GitProviderType::Bitbucket && $settings->installPolicy === InstallPolicy::PullRequestAutoMerge) {
            throw ValidationException::withMessages(['install_policy' => __('capell-deployments::plugins.deployment_connection.bitbucket_manual_merge')]);
        }

        $connection->forceFill(['default_branch' => $branch, 'install_policy' => $settings->installPolicy])->save();
    }
}
