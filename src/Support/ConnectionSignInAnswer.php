<?php

declare(strict_types=1);

namespace Capell\Deployments\Support;

use Capell\Deployments\Filament\Pages\DeploymentConnectionPage;
use Filament\Notifications\Notification;
use Illuminate\Http\RedirectResponse;

/**
 * Brings a person back from the sign-in of a Git host and says how it went. "Back" would be the Git host itself, because
 * the browser names it as the page they came from.
 */
final class ConnectionSignInAnswer
{
    public static function connected(string $message): RedirectResponse
    {
        Notification::make()->title($message)->success()->send();

        return redirect()->to(DeploymentConnectionPage::getUrl());
    }

    public static function failed(string $message): RedirectResponse
    {
        Notification::make()->title($message)->danger()->persistent()->send();

        return redirect()->to(DeploymentConnectionPage::getUrl())->withErrors([$message]);
    }
}
