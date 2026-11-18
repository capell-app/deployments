<?php

declare(strict_types=1);

namespace Capell\Deployments\Actions;

use Capell\Deployments\Data\ComposerRequirementData;
use Capell\Deployments\Data\RepoFile;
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
        $composer = json_decode($composerJson->content, associative: true, flags: JSON_THROW_ON_ERROR);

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
            $composer['repositories'] ??= [];
            $repositories = is_array($composer['repositories']) ? $composer['repositories'] : [];
            $alreadyPresent = false;

            foreach ($repositories as $repository) {
                if (is_array($repository) && ($repository['url'] ?? null) === $requirement->repositoryUrl) {
                    $alreadyPresent = true;
                    break;
                }
            }

            if (! $alreadyPresent) {
                $composer['repositories'][] = ['type' => 'vcs', 'url' => $requirement->repositoryUrl];
            }
        }

        $requirements = is_array($composer) && is_array($composer['require'] ?? null) ? $composer['require'] : [];
        $requirements[$requirement->composerName] = $requirement->versionConstraint;
        $composer['require'] = $requirements;

        return new RepoFile(
            path: 'composer.json',
            content: json_encode($composer, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR) . "\n",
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
