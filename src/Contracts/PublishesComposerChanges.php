<?php

declare(strict_types=1);

namespace Capell\Deployments\Contracts;

use Capell\Deployments\Data\ComposerPublicationOperationData;
use Capell\Deployments\Data\PublishComposerChangeResultData;

interface PublishesComposerChanges
{
    public function publish(ComposerPublicationOperationData $operation): PublishComposerChangeResultData;
}
