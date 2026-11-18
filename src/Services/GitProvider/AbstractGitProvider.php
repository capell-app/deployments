<?php

declare(strict_types=1);

namespace Capell\Deployments\Services\GitProvider;

use Illuminate\Http\Client\Factory;
use Illuminate\Http\Client\PendingRequest;

abstract class AbstractGitProvider
{
    public function __construct(protected readonly Factory $http) {}

    protected function httpTimeout(): int
    {
        $timeout = config('capell-deployments.http_timeout', 10);

        return is_numeric($timeout) ? max(1, (int) $timeout) : 10;
    }

    /**
     * Read a bounded, counted snapshot. Never follow a provider-supplied URL with credentials.
     * Missing totals, changing totals, malformed pages and exhausted bounds are incomplete evidence.
     *
     * @return array{items: list<array<string, mixed>>, complete: bool}
     */
    protected function evidencePages(PendingRequest $client, string $path, string $provider, ?string $key, ?string $countKey): array
    {
        $items = [];
        $total = null;
        $seen = [];
        for ($page = 1; $page <= 20; $page++) {
            $response = $client->get($path, $page === 1 ? [] : ['page' => $page])->throw();
            $body = $this->responseMap($response->json());
            $rawItems = $key === null ? $response->json() : ($body[$key] ?? null);
            $rows = $this->responseList($rawItems);
            if (! is_array($rawItems) || ! array_is_list($rawItems) || count($rawItems) !== count($rows)) {
                return ['items' => $items, 'complete' => false];
            }

            $items = [...$items, ...$rows];
            $identityKey = match ($provider) {
                'bitbucket' => 'key',
                'github' => $key === 'statuses' ? 'context' : 'id',
                default => 'id',
            };
            foreach ($rows as $row) {
                $identityValue = $row[$identityKey] ?? null;
                ksort($row);
                $identity = is_string($identityValue) || is_int($identityValue)
                    ? (string) $identityValue : serialize($row);
                if (isset($seen[$identity])) {
                    return ['items' => $items, 'complete' => false];
                }

                $seen[$identity] = true;
            }

            $count = $countKey === null ? $response->header('X-Total') : ($body[$countKey] ?? null);
            if ($provider === 'gitlab' && is_string($count) && ctype_digit($count)) {
                $count = (int) $count;
            }

            if (! is_int($count) || $count < 0 || ($total !== null && $total !== $count)) {
                return ['items' => $items, 'complete' => false];
            }

            $total = $count;
            $next = '';
            if ($provider === 'gitlab') {
                $next = $response->header('X-Next-Page');
                $currentPage = $response->header('X-Page');
                $totalPages = $response->header('X-Total-Pages');
                if (($currentPage !== '' && $currentPage !== (string) $page)
                    || ($next === '' && $totalPages !== '' && (! ctype_digit($totalPages) || (int) $totalPages > $page))) {
                    return ['items' => $items, 'complete' => false];
                }

                if ($next !== '' && $next !== (string) ($page + 1)) {
                    return ['items' => $items, 'complete' => false];
                }
            } else {
                $nextUrl = null;
                if ($provider === 'github') {
                    $link = $response->header('Link');
                    if (preg_match('/<([^>]+)>;\s*rel="last"/', $link, $last) === 1 && ! str_contains($link, 'rel="next"')) {
                        parse_str((string) parse_url($last[1], PHP_URL_QUERY), $lastQuery);
                        if (($lastQuery['page'] ?? (string) $page) !== (string) $page) {
                            return ['items' => $items, 'complete' => false];
                        }
                    }

                    if (preg_match('/<([^>]+)>;\s*rel="next"/', $link, $matches) === 1) {
                        $nextUrl = $matches[1];
                    } elseif (str_contains($link, 'next')) {
                        return ['items' => $items, 'complete' => false];
                    }
                } elseif (array_key_exists('next', $body)) {
                    $nextUrl = $body['next'];
                    if (! is_string($nextUrl)) {
                        return ['items' => $items, 'complete' => false];
                    }
                }

                if ($nextUrl !== null && $nextUrl !== '') {
                    $url = parse_url($nextUrl);
                    $host = $provider === 'github' ? 'api.github.com' : 'api.bitbucket.org';
                    $expectedPath = ($provider === 'bitbucket' ? '/2.0' : '') . $path;
                    if (! is_array($url) || ($url['scheme'] ?? '') !== 'https' || ($url['host'] ?? '') !== $host
                        || ($url['path'] ?? '') !== $expectedPath || isset($url['user']) || isset($url['port'])) {
                        return ['items' => $items, 'complete' => false];
                    }

                    parse_str($url['query'] ?? '', $query);
                    if (($query['page'] ?? null) !== (string) ($page + 1)) {
                        return ['items' => $items, 'complete' => false];
                    }

                    $next = (string) ($page + 1);
                }
            }

            if ($next === '') {
                return ['items' => $items, 'complete' => count($items) === $total];
            }

            if ($rows === [] || count($items) >= $total) {
                return ['items' => $items, 'complete' => false];
            }
        }

        return ['items' => $items, 'complete' => false];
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
     * The first pull request into the default branch, else the first one.
     *
     * @param  list<array<string, mixed>>  $pullRequests
     * @return array<string, mixed>|null
     */
    protected function preferDefaultBase(array $pullRequests, string $baseKey, string $defaultBranch): ?array
    {
        foreach ($pullRequests as $pullRequest) {
            if (data_get($pullRequest, $baseKey) === $defaultBranch) {
                return $pullRequest;
            }
        }

        return $pullRequests[0] ?? null;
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
