<?php

declare(strict_types=1);

namespace Capell\Deployments\Filament\Pages;

use BackedEnum;
use Capell\Admin\Enums\NavigationGroupEnum;
use Capell\Admin\Support\Permissions\CapellAbility;
use Capell\Core\Support\Permissions\PermissionTeamContext;
use Capell\Core\Support\Permissions\SiteAccess;
use Capell\Core\Support\TableName;
use Capell\Deployments\Actions\CancelDeploymentPublicationAction;
use Capell\Deployments\Actions\DisconnectDeploymentConnectionAction;
use Capell\Deployments\Actions\OAuth\CreateOAuthStateAction;
use Capell\Deployments\Actions\UpdateDeploymentConnectionSettingsAction;
use Capell\Deployments\Data\DeploymentConnectionSettingsData;
use Capell\Deployments\Enums\GitProviderType;
use Capell\Deployments\Enums\InstallPolicy;
use Capell\Deployments\Exceptions\DeploymentConnectionNeedsReconnectException;
use Capell\Deployments\Jobs\RefreshDeploymentPublicationStatusJob;
use Capell\Deployments\Models\DeploymentConnection;
use Capell\Deployments\Models\DeploymentPublication;
use Closure;
use Filament\Notifications\Notification;
use Filament\Pages\Page;
use Filament\Support\Icons\Heroicon;
use Illuminate\Contracts\Auth\Authenticatable;
use Illuminate\Contracts\Cache\LockTimeoutException;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\Client\RequestException;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Schema;
use Illuminate\Validation\ValidationException;
use Override;
use RuntimeException;
use Symfony\Component\HttpKernel\Exception\HttpException;

final class DeploymentConnectionPage extends Page
{
    public string $repoOwner = '';

    public string $repoName = '';

    public string $defaultBranch = 'main';

    public string $installPolicy = 'pr_manual_review';

    /** @var array<int, array{default_branch: string, install_policy: string}> */
    public array $connectionSettings = [];

    protected string $view = 'capell-deployments::filament.pages.deployment-connection';

    protected static ?string $slug = 'deployments/deployment-connection';

    /** @var array<int, DeploymentConnection>|null */
    private ?array $connections = null;

    #[Override]
    public static function getNavigationLabel(): string
    {
        return __('capell-deployments::plugins.deployment_connection.nav_label');
    }

    #[Override]
    public static function getNavigationGroup(): NavigationGroupEnum
    {
        return NavigationGroupEnum::Developer;
    }

    #[Override]
    public static function getNavigationSort(): int
    {
        return 91;
    }

    #[Override]
    public static function getNavigationIcon(): BackedEnum
    {
        return Heroicon::OutlinedServerStack;
    }

    /**
     * Anyone holding the view or manage permission may look at the connections, read-only.
     * While deployments are switched off there is nothing to look at.
     */
    #[Override]
    public static function canAccess(): bool
    {
        return config('capell-deployments.enabled', true) === true
            && (self::holdsOutsideAnySite(self::viewPermission()) || self::canManageConnections());
    }

    /**
     * Connections belong to the repository every site is deployed from, not to one site, so
     * only a global actor holding the permission outside any site may change or disconnect
     * them. A site-scoped manager's permission, held for their own sites, never reaches here.
     */
    public static function canManageConnections(): bool
    {
        $actor = auth()->user();

        return $actor instanceof Authenticatable
            && SiteAccess::forActor($actor)->isGlobal()
            && self::holdsOutsideAnySite(self::managePermission());
    }

    public function mount(): void
    {
        foreach ($this->getConnections() as $connection) {
            $this->connectionSettings[$connection->id] = [
                'default_branch' => $connection->default_branch,
                'install_policy' => $connection->install_policy->value,
            ];
        }
    }

    public function saveConnectionSettings(int $connectionId): void
    {
        $this->authorizeManageConnections();
        $connection = DeploymentConnection::query()->whereKey($connectionId)->where('is_active', true)->firstOrFail();
        $state = $this->connectionSettings[$connectionId] ?? [];
        throw_unless(is_array($state), HttpException::class, 422);
        $branch = $state['default_branch'] ?? '';
        throw_unless(is_string($branch), HttpException::class, 422);
        $value = $state['install_policy'] ?? null;
        $policy = is_string($value) ? InstallPolicy::tryFrom($value) : null;
        throw_unless($policy instanceof InstallPolicy, HttpException::class, 422);
        try {
            UpdateDeploymentConnectionSettingsAction::run($connection, new DeploymentConnectionSettingsData($branch, $policy));
        } catch (ValidationException $validationException) {
            $errors = [];
            foreach ($validationException->errors() as $field => $messages) {
                $errors["connectionSettings.{$connectionId}.{$field}"] = $messages;
            }

            throw ValidationException::withMessages($errors);
        }

        $this->connections = null;
        Notification::make()->title(__('capell-deployments::plugins.deployment_connection.settings_saved'))->success()->send();
    }

    #[Override]
    public function getTitle(): string
    {
        return __('capell-deployments::plugins.deployment_connection.title');
    }

    /** @return array<int, DeploymentConnection> */
    public function getConnections(): array
    {
        if ($this->connections !== null) {
            return $this->connections;
        }

        if (! Schema::hasTable(TableName::resolve('deployment_connections'))) {
            $this->connections = [];

            return $this->connections;
        }

        $this->connections = DeploymentConnection::query()->where('is_active', true)->get()->all();

        return $this->connections;
    }

    /**
     * @return Collection<int, DeploymentPublication>
     */
    public function getRecentPublications(DeploymentConnection $connection): Collection
    {
        if (! Schema::hasTable(TableName::resolve('deployment_publications'))) {
            return collect();
        }

        return DeploymentPublication::query()
            ->where('deployment_connection_id', $connection->id)
            ->latest()
            ->limit(5)
            ->get()
            ->each(function (DeploymentPublication $publication): void {
                if (! $publication->needsEvidenceRefresh()) {
                    return;
                }

                $publicationId = $publication->getKey();
                throw_unless(is_int($publicationId), RuntimeException::class, 'Deployment publication must have an integer key.');
                dispatch(new RefreshDeploymentPublicationStatusJob($publicationId));
            });
    }

    /**
     * @return array<int, array{label: string, url: string|null, disabledReason: string|null}>
     */
    public function getConnectProviders(): array
    {
        return [
            $this->connectProvider(
                provider: GitProviderType::GitHub,
                label: (string) __('capell-deployments::plugins.deployment_connection.connect_github'),
                url: fn (): string => $this->getGitHubOAuthUrl(),
            ),
            $this->connectProvider(
                provider: GitProviderType::GitLab,
                label: (string) __('capell-deployments::plugins.deployment_connection.connect_gitlab'),
                url: fn (): string => $this->getGitLabOAuthUrl(),
            ),
            $this->connectProvider(
                provider: GitProviderType::Bitbucket,
                label: (string) __('capell-deployments::plugins.deployment_connection.connect_bitbucket'),
                url: fn (): string => $this->getBitbucketOAuthUrl(),
            ),
        ];
    }

    public function getGitHubOAuthUrl(): string
    {
        $this->authorizeManageConnections();
        $this->authorizeRepositorySelection();

        $raw = config('capell-deployments.oauth.github.client_id');
        $clientId = is_string($raw) ? $raw : '';

        return 'https://github.com/login/oauth/authorize?' . http_build_query([
            'client_id' => $clientId,
            'redirect_uri' => route('capell-deployments.oauth.github'),
            'scope' => 'repo',
            'state' => CreateOAuthStateAction::run(
                GitProviderType::GitHub,
                $this->normalizedRepoOwner(),
                $this->normalizedRepoName(),
                $this->selectedInstallPolicy(),
                $this->normalizedDefaultBranch(),
            ),
        ]);
    }

    public function getGitLabOAuthUrl(): string
    {
        $this->authorizeManageConnections();
        $this->authorizeRepositorySelection();

        $raw = config('capell-deployments.oauth.gitlab.client_id');
        $clientId = is_string($raw) ? $raw : '';

        return 'https://gitlab.com/oauth/authorize?' . http_build_query([
            'client_id' => $clientId,
            'redirect_uri' => route('capell-deployments.oauth.gitlab'),
            'response_type' => 'code',
            'scope' => 'api',
            'state' => CreateOAuthStateAction::run(
                GitProviderType::GitLab,
                $this->normalizedRepoOwner(),
                $this->normalizedRepoName(),
                $this->selectedInstallPolicy(),
                $this->normalizedDefaultBranch(),
            ),
        ]);
    }

    public function getBitbucketOAuthUrl(): string
    {
        $this->authorizeManageConnections();
        $this->authorizeRepositorySelection();

        $raw = config('capell-deployments.oauth.bitbucket.client_id');
        $clientId = is_string($raw) ? $raw : '';

        return 'https://bitbucket.org/site/oauth2/authorize?' . http_build_query([
            'client_id' => $clientId,
            'redirect_uri' => route('capell-deployments.oauth.bitbucket'),
            'response_type' => 'code',
            'state' => CreateOAuthStateAction::run(
                GitProviderType::Bitbucket,
                $this->normalizedRepoOwner(),
                $this->normalizedRepoName(),
                $this->selectedInstallPolicy(),
                $this->normalizedDefaultBranch(),
            ),
        ]);
    }

    /**
     * @return array<string, string>
     */
    public function getInstallPolicyOptions(): array
    {
        return collect(InstallPolicy::offered())
            ->mapWithKeys(static fn (InstallPolicy $installPolicy): array => [
                $installPolicy->value => $installPolicy->getLabel(),
            ])
            ->all();
    }

    public function disconnect(int $connectionId): void
    {
        $this->authorizeManageConnections();

        if (! Schema::hasTable(TableName::resolve('deployment_connections'))) {
            return;
        }

        $connection = DeploymentConnection::query()
            ->whereKey($connectionId)
            ->where('is_active', true)
            ->first();

        if (! $connection instanceof DeploymentConnection) {
            return;
        }

        try {
            $result = DisconnectDeploymentConnectionAction::run($connection);
        } catch (ConnectionException|RequestException|LockTimeoutException) {
            Notification::make()->title(__('capell-deployments::plugins.deployment_connection.disconnect_failed'))->danger()->send();

            return;
        }

        $this->connections = null;
        $notification = Notification::make()->title(__('capell-deployments::plugins.deployment_connection.disconnected'));
        if ($result->providerRevoked) {
            $notification->success();
        } else {
            $notification->warning()->body(__('capell-deployments::plugins.deployment_connection.revoke_manually'));
        }

        $notification->send();
    }

    public function cancelPublication(int $connectionId, int $publicationId): void
    {
        $this->authorizeManageConnections();

        if (! Schema::hasTable(TableName::resolve('deployment_connections')) || ! Schema::hasTable(TableName::resolve('deployment_publications'))) {
            return;
        }

        $connection = DeploymentConnection::query()
            ->whereKey($connectionId)
            ->where('is_active', true)
            ->firstOrFail();

        $publication = DeploymentPublication::query()
            ->where('deployment_connection_id', $connection->id)
            ->whereKey($publicationId)
            ->firstOrFail();

        try {
            CancelDeploymentPublicationAction::run($publication, $connection);
        } catch (ConnectionException|RequestException|DeploymentConnectionNeedsReconnectException) {
            Notification::make()->title(__('capell-deployments::plugins.deployment_connection.cancel_failed'))->danger()->send();

            return;
        }

        Notification::make()
            ->title(__('capell-deployments::plugins.deployment_connection.publish_cancelled'))
            ->success()
            ->send();
    }

    public function canCancelPublication(DeploymentPublication $publication): bool
    {
        return self::canManageConnections()
            && $publication->pull_request_id !== null
            && ! $publication->dry_run
            && ! in_array($publication->status, ['cancelled', 'dry_run'], true)
            && ($publication->status !== 'success' || $publication->hasUnverifiedSuccess());
    }

    public function hasMultipleConnections(): bool
    {
        return count($this->getConnections()) > 1;
    }

    private static function holdsOutsideAnySite(string $permission): bool
    {
        $actor = auth()->user();

        if (! $actor instanceof Authenticatable) {
            return false;
        }

        return PermissionTeamContext::run(
            null,
            static fn (): bool => CapellAbility::allowsFor($actor, $permission),
            $actor instanceof Model ? $actor : null,
        );
    }

    private static function viewPermission(): string
    {
        return 'View:' . class_basename(self::class);
    }

    private static function managePermission(): string
    {
        return 'Manage:' . class_basename(self::class);
    }

    private function authorizeManageConnections(): void
    {
        throw_unless(self::canManageConnections(), HttpException::class, 403);
    }

    /**
     * @param  Closure(): string  $url
     * @return array{label: string, url: string|null, disabledReason: string|null}
     */
    private function connectProvider(GitProviderType $provider, string $label, Closure $url): array
    {
        if (! $this->hasRepositorySelection()) {
            return [
                'label' => $label,
                'url' => null,
                'disabledReason' => (string) __('capell-deployments::plugins.deployment_connection.repository_required'),
            ];
        }

        if ($this->normalizedDefaultBranch() === null) {
            return [
                'label' => $label,
                'url' => null,
                'disabledReason' => (string) __('capell-deployments::plugins.deployment_connection.branch_invalid'),
            ];
        }

        if (! $this->isProviderConfigured($provider)) {
            return [
                'label' => $label,
                'url' => null,
                'disabledReason' => (string) __('capell-deployments::plugins.deployment_connection.provider_not_configured', [
                    'provider' => $provider->getLabel(),
                ]),
            ];
        }

        return [
            'label' => $label,
            'url' => $url(),
            'disabledReason' => null,
        ];
    }

    private function isProviderConfigured(GitProviderType $provider): bool
    {
        $clientId = config(sprintf('capell-deployments.oauth.%s.client_id', $provider->value));

        return is_string($clientId) && trim($clientId) !== '';
    }

    private function hasRepositorySelection(): bool
    {
        return $this->normalizedRepoOwner() !== '' && $this->normalizedRepoName() !== '';
    }

    private function authorizeRepositorySelection(): void
    {
        throw_unless($this->hasRepositorySelection() && $this->normalizedDefaultBranch() !== null, HttpException::class, 422);
    }

    private function normalizedRepoOwner(): string
    {
        return trim($this->repoOwner, " \t\n\r\0\x0B/");
    }

    private function normalizedRepoName(): string
    {
        return trim($this->repoName, " \t\n\r\0\x0B/");
    }

    /**
     * The branch publishes are based on and merged into; null when the text is not a safe Git branch name.
     */
    private function normalizedDefaultBranch(): ?string
    {
        return DeploymentConnectionSettingsData::normaliseBranch($this->defaultBranch === '' ? 'main' : $this->defaultBranch);
    }

    private function selectedInstallPolicy(): InstallPolicy
    {
        return InstallPolicy::tryFrom($this->installPolicy) ?? InstallPolicy::PullRequestManual;
    }
}
