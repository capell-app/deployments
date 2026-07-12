<?php

declare(strict_types=1);

namespace Capell\Deployments\Models;

use Illuminate\Database\Eloquent\Model;

final class DeploymentPublicationAuthorization extends Model
{
    protected $fillable = [
        'operation_id', 'actor_id', 'composer_package', 'constraint', 'repository_url',
        'authorization_proof', 'authorized_at', 'expires_at', 'consumed_at',
    ];

    protected $hidden = ['authorization_proof'];

    protected function casts(): array
    {
        return [
            'authorized_at' => 'immutable_datetime',
            'expires_at' => 'immutable_datetime',
            'consumed_at' => 'immutable_datetime',
        ];
    }
}
