<?php

declare(strict_types=1);

namespace Capell\Deployments\Tests\Support;

use Capell\Tests\Fixtures\Models\User;
use Spatie\Permission\Models\Role;

trait CreatesGlobalActor
{
    /**
     * A global actor (super admin) holding the permissions outside any site, which is who
     * Deployments lets change and disconnect its repository connections.
     */
    public function globalActorWith(string ...$permissions): User
    {
        Role::findOrCreate('super_admin', 'web');
        $user = User::factory()->create();
        $user->givePermissionTo($permissions);
        $user->assignRole('super_admin');

        return $user;
    }
}
