<?php

declare(strict_types=1);

namespace Capell\Deployments\Actions;

use Capell\Deployments\Data\RepoFile;
use Capell\Deployments\Support\ComposerJsonEditor;
use InvalidArgumentException;
use Lorisleiva\Actions\Concerns\AsFake;
use Lorisleiva\Actions\Concerns\AsObject;

final class PrepareComposerRequirementRemovalCommitAction
{
    use AsFake;
    use AsObject;

    /**
     * @param  list<string>  $composerNames
     */
    public function handle(array $composerNames, RepoFile $composerJson): RepoFile
    {
        foreach ($composerNames as $composerName) {
            throw_if(
                preg_match('{^[a-z0-9](?:[_.-]?[a-z0-9]+)*/[a-z0-9](?:[_.-]?[a-z0-9]+)*$}', $composerName) !== 1,
                InvalidArgumentException::class,
                'A valid Composer package name is required.',
            );
        }

        $content = (new ComposerJsonEditor)->removeRequirements($composerJson->content, $composerNames);

        return new RepoFile(
            path: 'composer.json',
            content: $content,
            sha: $composerJson->sha,
            lastCommitId: $composerJson->lastCommitId,
        );
    }
}
