<?php

declare(strict_types=1);

use Capell\Deployments\Actions\ConnectDeploymentAction;
use Capell\Deployments\Enums\GitProviderType;
use Capell\Deployments\Enums\InstallPolicy;
use Capell\Deployments\Filament\Pages\DeploymentConnectionPage;
use Capell\Deployments\Models\DeploymentConnection;
use Capell\Deployments\Tests\Support\CreatesGlobalActor;
use Capell\Tests\Support\Concerns\CreatesAdminUser;
use Livewire\Livewire;
use Spatie\Permission\Models\Permission;

uses(CreatesAdminUser::class, CreatesGlobalActor::class);

it('saves an existing repository branch and policy without reconnecting', function (): void {
    Permission::findOrCreate('Manage:DeploymentConnectionPage', 'web');
    $this->actingAs($this->globalActorWith('Manage:DeploymentConnectionPage'));
    $connection = DeploymentConnection::factory()->github()->create();
    $token = $connection->access_token_encrypted;
    Livewire::test(DeploymentConnectionPage::class)
        ->set("connectionSettings.{$connection->id}.default_branch", 'release/1.x')
        ->set("connectionSettings.{$connection->id}.install_policy", InstallPolicy::PullRequestManual->value)
        ->call('saveConnectionSettings', $connection->id)->assertHasNoErrors();
    expect($connection->refresh()->default_branch)->toBe('release/1.x')
        ->and($connection->install_policy)->toBe(InstallPolicy::PullRequestManual)
        ->and($connection->access_token_encrypted)->toBe($token);
});

it('refuses invalid branches and unsupported Bitbucket auto merge without changing settings', function (): void {
    Permission::findOrCreate('Manage:DeploymentConnectionPage', 'web');
    $this->actingAs($this->globalActorWith('Manage:DeploymentConnectionPage'));
    $connection = DeploymentConnection::factory()->bitbucket()->create(['install_policy' => InstallPolicy::PullRequestManual]);
    Livewire::test(DeploymentConnectionPage::class)
        ->set("connectionSettings.{$connection->id}.default_branch", '../main')
        ->call('saveConnectionSettings', $connection->id)->assertHasErrors("connectionSettings.{$connection->id}.default_branch")
        ->assertSee(__('capell-deployments::plugins.deployment_connection.branch_invalid'));
    Livewire::test(DeploymentConnectionPage::class)
        ->set("connectionSettings.{$connection->id}.install_policy", InstallPolicy::PullRequestAutoMerge->value)
        ->call('saveConnectionSettings', $connection->id)->assertHasErrors("connectionSettings.{$connection->id}.install_policy")
        ->assertSee(__('capell-deployments::plugins.deployment_connection.bitbucket_manual_merge'));
    expect($connection->refresh()->default_branch)->toBe('main')
        ->and($connection->install_policy)->toBe(InstallPolicy::PullRequestManual);
});

it('denies settings changes by read only viewers', function (): void {
    Permission::findOrCreate('View:DeploymentConnectionPage', 'web');
    $this->actingAs($this->createUserWithPermission('View:DeploymentConnectionPage'));
    $connection = DeploymentConnection::factory()->github()->create();
    Livewire::test(DeploymentConnectionPage::class)
        ->set("connectionSettings.{$connection->id}.default_branch", 'foreign')
        ->call('saveConnectionSettings', $connection->id)->assertForbidden();
    expect($connection->refresh()->default_branch)->toBe('main');
});

it('records the supported manual policy for newly connected Bitbucket repositories', function (): void {
    $connection = ConnectDeploymentAction::run(GitProviderType::Bitbucket, 'owner', 'repo', 'token', installPolicy: InstallPolicy::PullRequestAutoMerge);
    expect($connection->install_policy)->toBe(InstallPolicy::PullRequestManual);
});
