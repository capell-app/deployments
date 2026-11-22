<?php

declare(strict_types=1);

namespace Capell\Deployments\Actions;

use Capell\Deployments\Data\ComposerRequirementData;
use Capell\Deployments\Data\RepoFile;
use Capell\Deployments\Support\ComposerJsonEditor;
use Composer\Semver\VersionParser;
use InvalidArgumentException;
use Lorisleiva\Actions\Concerns\AsFake;
use Lorisleiva\Actions\Concerns\AsObject;
use Throwable;

final class PrepareComposerRequirementCommitAction
{
    use AsFake;
    use AsObject;

    public function handle(ComposerRequirementData $requirement, RepoFile $composerJson): RepoFile
    {
        $content = $composerJson->content;
        $editor = new ComposerJsonEditor;

        throw_if(
            preg_match('{^[a-z0-9](?:[_.-]?[a-z0-9]+)*/[a-z0-9](?:[_.-]?[a-z0-9]+)*$}', $requirement->composerName) !== 1,
            InvalidArgumentException::class,
            'A valid Composer package name is required.',
        );

        try {
            (new VersionParser)->parseConstraints($requirement->versionConstraint);
        } catch (Throwable $exception) {
            throw new InvalidArgumentException('A valid Composer version constraint is required.', previous: $exception);
        }

        if ($requirement->repositoryUrl !== null) {
            $this->validateRepositoryUrl($requirement->repositoryUrl);

            if (! $editor->hasRepository($content, $requirement->repositoryUrl)) {
                $content = $editor->addRepository($content, $requirement->repositoryUrl);
            }
        }

        return new RepoFile(
            path: 'composer.json',
            content: $editor->setRequirement($content, $requirement->composerName, $requirement->versionConstraint),
            sha: $composerJson->sha,
            lastCommitId: $composerJson->lastCommitId,
        );
    }

    private function validateRepositoryUrl(string $repositoryUrl): void
    {
        $parts = parse_url($repositoryUrl);
        $host = is_array($parts) && is_string($parts['host'] ?? null)
            ? strtolower($parts['host'])
            : null;
        $allowedHosts = config('capell-deployments.allowed_repository_hosts', []);

        throw_if(
            ! is_array($parts)
            || ($parts['scheme'] ?? null) !== 'https'
            || $host === null
            || $host === ''
            || isset($parts['user'])
            || isset($parts['pass'])
            || isset($parts['query'])
            || isset($parts['fragment'])
            || ! is_array($allowedHosts)
            || ! in_array($host, $allowedHosts, true),
            InvalidArgumentException::class,
            'Composer repository URL must use HTTPS on an approved host.',
        );
    }
}
