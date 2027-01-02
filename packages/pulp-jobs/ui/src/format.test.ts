import {describe, expect, it} from "vitest";

import {
	describeCron,
	formatCounts,
	formatDuration,
	formatRelative,
	formatSpan,
	jobState,
	text,
} from "./format.js";
import type {Job, RunSummary} from "./types.js";

function job(overrides: Partial<Job> = {}): Job {
	return {
		name: "feeds",
		description: "",
		kind: "script",
		target: "feeds.php",
		schedule: {expression: "*:0/5", cron: "*/5 * * * *", calendar: "*:0/5"},
		nextRun: null,
		enabled: true,
		paused: false,
		randomizedDelay: 0,
		timeout: null,
		lastRun: null,
		...overrides,
	};
}

function lastRun(status: RunSummary["status"]): RunSummary {
	return {
		id: "r1",
		job: "feeds",
		trigger: "schedule",
		status,
		startedAt: "2026-12-07T10:00:00.000+00:00",
		finishedAt: null,
		durationMs: null,
		counts: {},
		message: null,
	};
}

describe("describeCron", () => {
	it.each([
		["* * * * *", "Every minute"],
		["*/5 * * * *", "Every 5 minutes"],
		["0 * * * *", "Hourly at :00"],
		["0 */6 * * *", "Every 6 hours at :00"],
		["10 3 * * *", "Daily at 03:10"],
		["15 3,15 * * *", "Daily at 03:15, 15:15"],
		["30 8 * * 1-5", "Mon–Fri at 08:30"],
		["0 7 * * 0,6", "Sun, Sat at 07:00"],
		["0 0 1 * *", "Monthly on day 1 at 00:00"],
		["3-59/10 * * * *", null],
		["0 0 1 */3 *", null],
		["0 0 * *", null],
	])("%s", (cron, expected) => {
		expect(describeCron(cron, "en")).toBe(expected);
	});

	it("speaks German", () => {
		expect(describeCron("10 3 * * *", "de")).toBe("Täglich um 03:10");
		// Abbreviations differ between ICU versions ("Mo" or "Mo.").
		expect(describeCron("30 8 * * 1-5", "de")).toMatch(
			/^Mo\.?–Fr\.? um 08:30$/,
		);
	});
});

describe("formatting", () => {
	it("formats durations, spans and counts", () => {
		expect(formatDuration(850, "en")).toBe("850 ms");
		expect(formatDuration(4200, "en")).toBe("4.2 s");
		expect(formatDuration(4200, "de")).toBe("4,2 s");
		expect(formatDuration(184_000, "en")).toBe("3 min 4 s");
		expect(formatDuration(3_720_000, "en")).toBe("1 h 2 min");
		expect(formatSpan(900)).toBe("15 min");
		expect(formatSpan(5400)).toBe("1 h 30 min");
		expect(formatSpan(172_800)).toBe("2 d");
		expect(formatCounts({files: 3, rows: 1204}, "en")).toBe(
			"3 files · 1,204 rows",
		);
	});

	it("formats relative times", () => {
		const now = new Date("2026-12-07T10:00:00Z");

		expect(formatRelative("2026-12-07T10:04:00Z", now, "en")).toBe(
			"in 4 minutes",
		);
		expect(formatRelative("2026-12-07T08:00:00Z", now, "en")).toBe(
			"2 hours ago",
		);
		expect(formatRelative("2026-12-07T10:00:20Z", now, "en")).toBe(
			"this minute",
		);
	});

	it("fills placeholders", () => {
		expect(text("started_", "en", {name: "feeds"})).toBe("Started feeds.");
		expect(text("started_", "de", {name: "feeds"})).toBe(
			"feeds gestartet.",
		);
	});
});

describe("jobState", () => {
	it("puts running and failed runs before pause and disabled", () => {
		expect(
			jobState(job({paused: true, lastRun: lastRun("failed")})).key,
		).toBe("failed");
		expect(
			jobState(job({paused: true, lastRun: lastRun("running")})).key,
		).toBe("running");
		expect(
			jobState(job({paused: true, lastRun: lastRun("succeeded")})).key,
		).toBe("paused");
		expect(jobState(job({enabled: false})).key).toBe("disabled");
		expect(jobState(job({lastRun: lastRun("succeeded")}))).toEqual({
			key: "ok",
			tone: "ok",
			label: "stateOk",
		});
		expect(jobState(job()).key).toBe("never");
	});
});
