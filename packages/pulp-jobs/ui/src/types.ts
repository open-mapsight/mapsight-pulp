/** Shapes of the Pulp jobs API (`OpenMapsight\pulpjobs\Http\JobsApi`). */

export type RunStatus = "running" | "succeeded" | "failed" | "skipped";

export type Trigger = "schedule" | "manual" | "cli";

export type RunSummary = {
	id: string;
	job: string;
	trigger: Trigger;
	status: RunStatus;
	/** RFC 3339 with milliseconds. */
	startedAt: string;
	finishedAt: string | null;
	durationMs: number | null;
	counts: Readonly<Record<string, number>>;
	message: string | null;
};

export type Run = RunSummary & {
	/** The last lines of the run's log, `[level] message` per line. */
	output: string;
};

export type JobSchedule = {
	/** As defined: a cron or a systemd calendar expression. */
	expression: string;
	cron: string;
	calendar: string;
};

export type Job = {
	name: string;
	description: string;
	/** `class`, `script`, `command` or `callable`. */
	kind: string;
	target: string;
	schedule: JobSchedule | null;
	nextRun: string | null;
	enabled: boolean;
	paused: boolean;
	/** Seconds. */
	randomizedDelay: number;
	/** Seconds. */
	timeout: number | null;
	lastRun: RunSummary | null;
};

export type JobList = {
	jobs: ReadonlyArray<Job>;
	canOperate: boolean;
	serverTime: string;
	/** Time zone of the schedules, such as `Europe/Berlin`. */
	timezone?: string;
};

export type JobDetails = {
	job: Job;
	runs: ReadonlyArray<RunSummary>;
	canOperate: boolean;
};
