# Changelog

All notable changes to `mapsight/pulp-laravel` are documented here.

## Unreleased

## 1.0.0 - 2026-12-07

### Added

- Add `PulpJobsServiceProvider` to run Pulp jobs in Laravel: jobs from configuration, manifests or code, container-built job classes, and Artisan commands as jobs with arguments computed per run.
- Add every enabled scheduled job to Laravel's scheduler, run in the background. Turn this off with `pulp-jobs.schedule` where systemd timers or cron start the runs.
- Add `RunJob` to run a job on the queue, unique per job while queued.
- Add `DatabaseJobStore` with the `pulp_job_runs` and `pulp_job_states` tables, and `CacheJobLocks` for overlap protection across hosts.
- Add the `JobRunStarted` and `JobRunFinished` events.
- Add the Pulp Jobs dashboard at `/pulp-jobs`, behind the `web` and `auth` middleware and the `viewPulpJobs` and `operatePulpJobs` gates. "Run now" goes to the queue (`QueueRunStarter`), a detached process or the request (`dashboard.run_now`).
