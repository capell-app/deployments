<?php

declare(strict_types=1);

namespace Capell\Deployments\Services\GitProvider;

use Illuminate\Http\Client\Factory;

abstract class AbstractGitProvider
{
    public function __construct(protected readonly Factory $http) {}

    protected function httpTimeout(): int
    {
        $timeout = config('capell-deployments.http_timeout', 10);

        return is_numeric($timeout) ? max(1, (int) $timeout) : 10;
    }

    /**
     * @return array<string, mixed>
     */
    protected function responseMap(mixed $response): array
    {
        if (! is_array($response)) {
            return [];
        }

        $map = [];

        foreach ($response as $key => $value) {
            if (is_string($key)) {
                $map[$key] = $value;
            }
        }

        return $map;
    }

    /**
     * @return list<array<string, mixed>>
     */
    protected function responseList(mixed $response): array
    {
        if (! is_array($response)) {
            return [];
        }

        $items = [];

        foreach ($response as $item) {
            if (is_array($item)) {
                $items[] = $this->responseMap($item);
            }
        }

        return $items;
    }
}
