<?php

declare(strict_types=1);

namespace Capell\Deployments\Enums;

use Filament\Support\Contracts\HasLabel;

enum InstallPolicy: string implements HasLabel
{
    case DirectCommit = 'direct_commit';
    case PullRequestAutoMerge = 'pr_auto_merge';
    case PullRequestManual = 'pr_manual_review';

    /**
     * The policies a person can choose, the default first. Merging by itself is not one of them: Capell changes
     * composer.json only, and a merged change without its composer.lock stops the next deployment.
     *
     * @return list<self>
     */
    public static function offered(): array
    {
        return [self::PullRequestManual, self::DirectCommit];
    }

    public function getLabel(): string
    {
        return (string) __('capell-deployments::plugins.deployment_connection.install_policies.' . $this->value);
    }
}
