<?php

declare(strict_types=1);

namespace Capell\Deployments\Http\Middleware;

use Capell\Admin\Support\AdminPanelEntrypoint;
use Filament\Facades\Filament;
use Illuminate\Auth\Middleware\Authenticate;
use Illuminate\Http\Request;
use Override;
use Symfony\Component\Routing\Exception\RouteNotFoundException;

/**
 * Laravel's `auth` for the people who connect a Git account. When the site has no sign-in address of its own, they sign in at
 * the admin, where they came from. Who gets in stays the same.
 */
final class SignOwnerInAtAdmin extends Authenticate
{
    #[Override]
    protected function redirectTo(Request $request): string
    {
        try {
            $address = parent::redirectTo($request);
        } catch (RouteNotFoundException) {
            // Laravel looks for an address named `login` unless the site says otherwise, and fails without one.
            $address = null;
        }

        return $address ?? Filament::getLoginUrl() ?? url(AdminPanelEntrypoint::path());
    }
}
