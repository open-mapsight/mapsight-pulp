# Changelog

All notable changes to `mapsight/pulp-jobs` are documented here.

## Unreleased

## 1.0.0 - 2026-12-07

### Added

- Add job definitions for Pulp pipelines (`PipelineJob`), `Job` classes, PHP scripts in their own process, console commands and closures, with a description, randomized delay, timeout and enabled flag.
- Add `JobRegistry` with JSON manifests that reject unknown keys.
- Add `Schedule` for cron and systemd `OnCalendar=` expressions, converted exactly in both directions, with `nextRunAfter()`. Expressions without an exact equivalent are rejected.
- Add `JobRunner` to run jobs with overlap protection, pause, a randomized delay for scheduled runs, Pulp's log captured in the run's log, and run listeners.
- Add `FileJobStore` and `InMemoryJobStore` for run history and pause state, and `FileJobLocks` and `InMemoryJobLocks`. A run interrupted by a dying process is closed as failed by the next run.
- Add the console commands `pulp:jobs`, `pulp:run`, `pulp:runs`, `pulp:pause` and `pulp:resume`, and the `pulp-jobs` binary to use them with a manifest and without a framework, configured with `PULP_JOBS_*` variables including the schedules' time zone (`PULP_JOBS_TIMEZONE`). Requires `mapsight/pulp` 1.5 or later.
- Add Symfony Scheduler and Messenger integration: `JobScheduleProvider`, `RunJobMessage` and `RunJobMessageHandler`.
- Add a jobs dashboard (`JobsDashboard`) to embed in any PHP application: the page, its built interface (source in `ui/`, on `@mapsight/app-shell`, shipped in `web/`) and a JSON API (`JobsApi`) to list jobs and runs and to run, pause and resume jobs, under a strict Content Security Policy. `Standalone::dashboard()` serves it for the bundled binary's manifest and state.
- Add `ProcessRunStarter` and `InlineRunStarter` to start "run now" in a detached process or within the request.
- Add `--manual` and `--no-delay` to `pulp:run`: record a run as started by hand, and skip the randomized delay when a systemd timer applies it already.
