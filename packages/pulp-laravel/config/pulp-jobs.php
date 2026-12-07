<?php

declare(strict_types=1);

return [
    /*
     * JSON job manifests to load. Each entry is a path, or ['path' => …, 'scripts' => …] when
     * relative script paths are not relative to the manifest's directory.
     */
    'manifests' => [],

    /*
     * Jobs defined here, by name, with the same keys as manifest entries: one of 'class',
     * 'script' or 'command' (with 'arguments'), and optionally 'calendar' or 'cron',
     * 'randomizedDelay', 'timeout', 'enabled' and 'description'. Relative script paths are
     * relative to the application's base path. Jobs that need closures, such as command arguments
     * computed per run, are added to the JobRegistry in a service provider instead.
     */
    'jobs' => [],

    /*
     * Add every enabled job with a schedule to Laravel's scheduler. Turn this off where another
     * scheduler, such as systemd timers, starts `pulp:run <job> --scheduled`.
     */
    'schedule' => (bool) env('PULP_JOBS_SCHEDULE', true),

    /*
     * Time zone for the schedules (default: the scheduler's, which is app.schedule_timezone or
     * app.timezone).
     */
    'timezone' => env('PULP_JOBS_TIMEZONE'),

    /*
     * Where the run history and pause state are kept: 'database' (tables pulp_job_runs and
     * pulp_job_states, from the package's migration) or 'file'.
     */
    'store' => env('PULP_JOBS_STORE', 'database'),

    'database' => [
        'connection' => env('PULP_JOBS_DB_CONNECTION'),
        'keep' => 200,
    ],

    /*
     * Directory for the 'file' store and for 'file' locks.
     */
    'path' => storage_path('app/pulp-jobs'),

    /*
     * How overlapping runs of one job are prevented: 'file' (flock, released when a process dies,
     * one host) or 'cache' (a cache lock that works across hosts sharing the cache store, held at
     * most for the job's timeout, else one hour).
     */
    'locks' => env('PULP_JOBS_LOCKS', 'file'),

    'cache_store' => env('PULP_JOBS_CACHE_STORE'),

    /*
     * PHP binary for 'script' jobs and for 'process' runs started from the dashboard. Under a web
     * server PHP_BINARY is not the command-line PHP, so it falls back to `php` there.
     */
    'php_binary' => env('PULP_JOBS_PHP', PHP_SAPI === 'cli' ? PHP_BINARY : 'php'),

    /*
     * Log channel for job output (default: the application's default channel).
     */
    'log_channel' => env('PULP_JOBS_LOG_CHANNEL'),

    /*
     * The jobs dashboard: job list, schedules, run history and output, run now, pause and resume.
     *
     * Visitors need the `viewPulpJobs` gate; running, pausing and resuming needs `operatePulpJobs`.
     * Without a gate definition only the local environment gets in. Define them, for example:
     *
     *     Gate::define('viewPulpJobs', fn (User $user) => $user->can('jobs.view'));
     *     Gate::define('operatePulpJobs', fn (User $user) => $user->can('jobs.operate'));
     *
     * "Run now" goes to the queue ('queue'), a detached `php artisan pulp:run` ('process', for
     * hosts without a queue worker) or runs in the request ('inline', short jobs only).
     */
    'dashboard' => [
        'enabled' => (bool) env('PULP_JOBS_DASHBOARD', true),
        'path' => env('PULP_JOBS_DASHBOARD_PATH', 'pulp-jobs'),
        'middleware' => ['web', 'auth'],
        'title' => env('PULP_JOBS_DASHBOARD_TITLE', 'Pulp Jobs'),
        'home' => ['label' => env('APP_NAME'), 'url' => '/'],
        'view_ability' => 'viewPulpJobs',
        'operate_ability' => 'operatePulpJobs',
        'run_now' => env('PULP_JOBS_RUN_NOW', 'queue'),
    ],
];
