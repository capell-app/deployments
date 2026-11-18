<?php

declare(strict_types=1);

namespace Capell\Deployments\Models;

use Capell\Core\Concerns\HasCapellTable;
use Capell\Deployments\Casts\EncryptedString;
use Capell\Deployments\Database\Factories\DeploymentConnectionFactory;
use Capell\Deployments\Enums\GitProviderType;
use Capell\Deployments\Enums\InstallPolicy;
use Capell\Deployments\Exceptions\DeploymentConnectionNeedsReconnectException;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Override;

/**
 * @property int $id
 * @property GitProviderType $provider
 * @property string $repo_owner
 * @property string $repo_name
 * @property string $default_branch
 * @property string|null $access_token_encrypted
 * @property string|null $refresh_token_encrypted
 * @property CarbonImmutable|null $token_expires_at
 * @property InstallPolicy $install_policy
 * @property array<string, mixed>|null $metadata
 * @property bool $is_active
 * @property CarbonImmutable|null $created_at
 * @property CarbonImmutable|null $updated_at
 */
final class DeploymentConnection extends Model
{
    use HasCapellTable;

    /** @use HasFactory<DeploymentConnectionFactory> */
    use HasFactory;

    /**
     * Explicit fillable list — encrypted token columns are deliberately omitted
     * so they can never be set via mass-assignment from Filament forms or
     * untrusted request input. Tokens must be written via forceFill in actions.
     *
     * @var list<string>
     */
    protected $fillable = [
        'provider',
        'repo_owner',
        'repo_name',
        'default_branch',
        'token_expires_at',
        'install_policy',
        'metadata',
        'is_active',
    ];

    /**
     * Provider tokens never leave the model through toArray(), JSON or logs.
     *
     * @var list<string>
     */
    protected $hidden = [
        'access_token_encrypted',
        'refresh_token_encrypted',
    ];

    /**
     * True when a token is stored but can no longer be decrypted, for example
     * after the application key was rotated. The connection must be reconnected.
     */
    public function needsReconnect(): bool
    {
        foreach (['access_token_encrypted', 'refresh_token_encrypted'] as $column) {
            $raw = $this->getRawOriginal($column);

            if (is_string($raw) && $raw !== '' && $this->getAttribute($column) === null) {
                return true;
            }
        }

        $access = $this->getRawOriginal('access_token_encrypted');

        return ! is_string($access) || $access === '';
    }

    /**
     * @throws DeploymentConnectionNeedsReconnectException
     */
    public function usableAccessToken(): string
    {
        $token = $this->getAttribute('access_token_encrypted');

        throw_unless(is_string($token) && $token !== '', DeploymentConnectionNeedsReconnectException::class);

        return $token;
    }

    public function repoCoordinate(): string
    {
        return sprintf('%s/%s', $this->repo_owner, $this->repo_name);
    }

    protected static function newFactory(): DeploymentConnectionFactory
    {
        return DeploymentConnectionFactory::new();
    }

    #[Override]
    protected function casts(): array
    {
        return [
            'provider' => GitProviderType::class,
            'install_policy' => InstallPolicy::class,
            'access_token_encrypted' => EncryptedString::class,
            'refresh_token_encrypted' => EncryptedString::class,
            'token_expires_at' => 'datetime',
            'is_active' => 'boolean',
            'metadata' => 'array',
        ];
    }
}
