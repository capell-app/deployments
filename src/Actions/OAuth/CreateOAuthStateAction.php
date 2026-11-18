<?php

declare(strict_types=1);

namespace Capell\Deployments\Actions\OAuth;

use Capell\Deployments\Enums\GitProviderType;
use Capell\Deployments\Enums\InstallPolicy;
use Illuminate\Support\Str;
use Lorisleiva\Actions\Concerns\AsFake;
use Lorisleiva\Actions\Concerns\AsObject;

final class CreateOAuthStateAction
{
    use AsFake;
    use AsObject;

    /** A provider round trip takes seconds; an abandoned state must not linger in the session. */
    public const int TTL_SECONDS = 600;

    public function handle(
        GitProviderType $provider,
        ?string $repoOwner = null,
        ?string $repoName = null,
        InstallPolicy $installPolicy = InstallPolicy::PullRequestAutoMerge,
        ?string $defaultBranch = null,
    ): string {
        $state = Str::random(40);

        session()->put($this->sessionKey($provider), [
            'state' => $state,
            'repo_owner' => $repoOwner === null ? null : trim($repoOwner),
            'repo_name' => $repoName === null ? null : trim($repoName),
            'install_policy' => $installPolicy->value,
            'default_branch' => $defaultBranch === null ? null : trim($defaultBranch),
            'expires_at' => now()->addSeconds(self::TTL_SECONDS)->getTimestamp(),
        ]);

        return $state;
    }

    private function sessionKey(GitProviderType $provider): string
    {
        return sprintf('capell-deployments.oauth_state.%s', $provider->value);
    }
}
