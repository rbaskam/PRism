<?php

return [

    /*
    |--------------------------------------------------------------------------
    | Release repository
    |--------------------------------------------------------------------------
    |
    | The GitHub repository ("owner/name") PRism is released from. The app checks
    | its latest release to tell users when an update is available.
    |
    */

    'repository' => env('PRISM_REPOSITORY', 'rbaskam/PRism'),

    /*
    |--------------------------------------------------------------------------
    | Version
    |--------------------------------------------------------------------------
    |
    | The running version. Release builds set NATIVEPHP_APP_VERSION from the git
    | tag, which also tells NativePHP to migrate the database on first launch.
    |
    */

    'version' => env('NATIVEPHP_APP_VERSION', '0.0.0'),

    'changelog_path' => base_path('CHANGELOG.md'),

    /*
    |--------------------------------------------------------------------------
    | Queue workers
    |--------------------------------------------------------------------------
    |
    | The queue workers the desktop app starts when it launches, by name. The
    | user can ask for more review runners like the "reviews" one under
    | Settings → PR review.
    |
    */

    'queue_workers' => [
        'default' => [
            'queues' => ['default'],
            'memory_limit' => 128,
            // Long enough for PushCodeChange (its $timeout), so a slow push isn't killed halfway through.
            'timeout' => 600,
            'sleep' => 3,
        ],
        // Claude Code reviews and reply drafts run for minutes, so they get their own worker.
        'reviews' => [
            'queues' => ['reviews'],
            'memory_limit' => 256,
            // The longest job is an ultracode review. The others stop sooner, at their own $timeout.
            'timeout' => 3600,
            'sleep' => 3,
        ],
    ],

    /*
    |--------------------------------------------------------------------------
    | Downloaded updates
    |--------------------------------------------------------------------------
    |
    | Where the app finds the update its desktop shell has downloaded. An
    | installed copy has app-update.yml two folders above the app's code. The
    | cache path is the folder the shell's updater keeps its own folder in:
    | null means the usual one for this computer.
    |
    */

    'updates' => [
        'settings_path' => base_path('../../app-update.yml'),
        'cache_path' => null,
    ],

    /*
    |--------------------------------------------------------------------------
    | Running in a container
    |--------------------------------------------------------------------------
    |
    | True when the web version runs in Laravel Sail. The container can't see the
    | host's claude and gh CLIs or local checkouts, so the UI says so.
    |
    */

    'running_in_container' => (bool) env('LARAVEL_SAIL', false),

];
