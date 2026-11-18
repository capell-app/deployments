<?php

declare(strict_types=1);

namespace Capell\Deployments\Data;

use Spatie\LaravelData\Data;

final class RepoFile extends Data
{
    public function __construct(
        public readonly string $path,
        public readonly string $content,
        public readonly ?string $sha = null,
        /** GitLab: the last commit that changed this file, used to refuse a stale update. */
        public readonly ?string $lastCommitId = null,
    ) {}
}
