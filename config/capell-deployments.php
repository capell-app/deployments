<?php

declare(strict_types=1);

return [
    'enabled' => env('CAPELL_DEPLOYMENTS_ENABLED', true),
    'http_timeout' => env('CAPELL_DEPLOYMENTS_HTTP_TIMEOUT', 10),
    // How long a publish waits for another publish to the same repository.
    'publish_lock_wait_seconds' => env('CAPELL_DEPLOYMENTS_PUBLISH_LOCK_WAIT_SECONDS', 15),
    // The cache store that serialises publishes to one repository (null uses
    // the default store). When more than one server can publish, this must be
    // a store they share, such as redis, database or memcached: a file or
    // array store only serialises publishes on one server.
    'publish_lock_store' => env('CAPELL_DEPLOYMENTS_PUBLISH_LOCK_STORE'),
    // A publication whose checks are still pending after this many hours is
    // marked as timed out and no longer polled. Re-run the publish to retry.
    'pending_timeout_hours' => env('CAPELL_DEPLOYMENTS_PENDING_TIMEOUT_HOURS', 24),
    'allowed_repository_hosts' => [
        'github.com',
        'gitlab.com',
        'bitbucket.org',
    ],
    'oauth' => [
        'github' => [
            'client_id' => env('CAPELL_GITHUB_CLIENT_ID'),
            'client_secret' => env('CAPELL_GITHUB_CLIENT_SECRET'),
        ],
        'gitlab' => [
            'client_id' => env('CAPELL_GITLAB_CLIENT_ID'),
            'client_secret' => env('CAPELL_GITLAB_CLIENT_SECRET'),
        ],
        'bitbucket' => [
            'client_id' => env('CAPELL_BITBUCKET_CLIENT_ID'),
            'client_secret' => env('CAPELL_BITBUCKET_CLIENT_SECRET'),
        ],
    ],
];
