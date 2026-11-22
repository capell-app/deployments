<?php

declare(strict_types=1);

namespace Capell\Deployments\Models;

use Capell\Core\Concerns\HasCapellTable;
use Capell\Deployments\Enums\GitProviderType;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Factories\Factory;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Override;

/**
 * @property int $id
 * @property int $deployment_connection_id
 * @property GitProviderType $provider
 * @property string $repo_owner
 * @property string $repo_name
 * @property string $composer_package
 * @property string|null $constraint
 * @property string|null $branch_name
 * @property string|null $commit_sha
 * @property int|null $pull_request_id
 * @property string|null $pull_request_url
 * @property string $status
 * @property int|null $check_evidence_version
 * @property int|null $marketplace_install_attempt_id
 * @property bool $dry_run
 * @property CarbonImmutable|null $status_checked_at
 * @property CarbonImmutable|null $created_at
 * @property CarbonImmutable|null $updated_at
 */
final class DeploymentPublication extends Model
{
    use HasCapellTable;

    /** @use HasFactory<Factory<static>> */
    use HasFactory;

    public const int CHECK_EVIDENCE_VERSION = 1;

    /** @var list<string> */
    protected $fillable = [
        'deployment_connection_id',
        'provider',
        'repo_owner',
        'repo_name',
        'composer_package',
        'constraint',
        'branch_name',
        'commit_sha',
        'pull_request_id',
        'pull_request_url',
        'status',
        'dry_run',
        'status_checked_at',
        'check_evidence_version',
        'marketplace_install_attempt_id',
    ];

    public function statusLabel(): string
    {
        return (string) __('capell-deployments::plugins.deployment_connection.publish_statuses.' . ($this->hasUnverifiedSuccess() ? 'pending' : $this->status));
    }

    public function hasUnverifiedSuccess(): bool
    {
        return $this->status === 'success' && $this->check_evidence_version !== self::CHECK_EVIDENCE_VERSION;
    }

    /**
     * A failed, timed-out or closed publication will never deploy, so the
     * Marketplace attempt waiting for it can be failed.
     */
    public function cannotDeploy(): bool
    {
        return ! $this->dry_run && in_array($this->status, ['failure', 'timed_out', 'cancelled'], true);
    }

    public function needsEvidenceRefresh(): bool
    {
        return $this->commit_sha !== null && ! $this->dry_run
            && ! in_array($this->status, ['failure', 'cancelled', 'dry_run', 'timed_out'], true)
            && ($this->hasUnverifiedSuccess() || ($this->status !== 'success'
                && ($this->status_checked_at === null || ! $this->status_checked_at->isAfter(now()->subMinutes(5)))));
    }

    #[Override]
    protected function casts(): array
    {
        return [
            'provider' => GitProviderType::class,
            'dry_run' => 'boolean',
            'check_evidence_version' => 'integer',
            'marketplace_install_attempt_id' => 'integer',
            'status_checked_at' => 'datetime',
        ];
    }
}
