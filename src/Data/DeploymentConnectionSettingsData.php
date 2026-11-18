<?php

declare(strict_types=1);

namespace Capell\Deployments\Data;

use Capell\Deployments\Enums\InstallPolicy;
use Spatie\LaravelData\Data;

final class DeploymentConnectionSettingsData extends Data
{
    public function __construct(
        public readonly string $defaultBranch,
        public readonly InstallPolicy $installPolicy,
    ) {}

    public static function normaliseBranch(string $value): ?string
    {
        $branch = trim($value);
        $valid = preg_match('/^[A-Za-z0-9][A-Za-z0-9._\/-]{0,199}$/', $branch) === 1
            && ! str_contains($branch, '..')
            && ! str_contains($branch, '//')
            && ! str_ends_with($branch, '/')
            && ! str_ends_with($branch, '.')
            && ! str_ends_with($branch, '.lock')
            && preg_match('#(^|/)\.#', $branch) !== 1
            && preg_match('#\.lock(/|$)#', $branch) !== 1;

        return $valid ? $branch : null;
    }
}
