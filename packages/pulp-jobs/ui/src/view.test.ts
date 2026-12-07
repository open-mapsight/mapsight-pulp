import {resolveText} from "@mapsight/app-shell";
import {afterEach, beforeEach, describe, expect, it, vi} from "vitest";

import type {JobsClient} from "./api.js";
import {JobsApiError} from "./api.js";
import type {Job, Run, RunSummary} from "./types.js";
import {type JobsView, mountJobs} from "./view.js";

const NOW = "2026-12-07T10:00:00.000+00:00";

function summary(id: string, overrides: Partial<RunSummary> = {}): RunSummary {
	return {
		id,
		job: "feeds",
		trigger: "schedule",
		status: "succeeded",
		startedAt: "2026-12-07T09:55:00.000+00:00",
		finishedAt: "2026-12-07T09:55:02.000+00:00",
		durationMs: 2000,
		counts: {files: 3},
		message: null,
		...overrides,
	};
}

function makeJob(name: string, overrides: Partial<Job> = {}): Job {
	return {
		name,
		description: `${name} import`,
		kind: "script",
		target: `${name}.php`,
		schedule: {
			expression: "*:0/5",
			cron: "*/5 * * * *",
			calendar: "*-*-* *:00/5:00",
		},
		nextRun: "2026-12-07T10:05:00+00:00",
		enabled: true,
		paused: false,
		randomizedDelay: 0,
		timeout: 600,
		lastRun: null,
		...overrides,
	};
}

class FakeClient implements JobsClient {
	canOperate = true;
	jobs: Array<Job> = [
		makeJob("feeds", {lastRun: summary("r2")}),
		makeJob("stops", {
			schedule: {
				expression: "03:10",
				cron: "10 3 * * *",
				calendar: "*-*-* 03:10:00",
			},
			randomizedDelay: 900,
			lastRun: summary("s1", {
				job: "stops",
				status: "failed",
				message: "Upstream answered 503",
			}),
		}),
		makeJob("archive", {enabled: false, schedule: null, nextRun: null}),
	];
	runs: Record<string, Array<RunSummary>> = {
		feeds: [
			summary("r2"),
			summary("r1", {
				status: "failed",
				message: "Timeout",
				startedAt: "2026-12-07T09:50:00.000+00:00",
			}),
		],
	};
	outputs: Record<string, string> = {
		r2: "[info] wrote 3 files\n[warning] skipped broken.json",
		r1: "[error] Timeout",
	};
	calls: Array<string> = [];

	list = vi.fn(() =>
		Promise.resolve({
			jobs: this.jobs,
			canOperate: this.canOperate,
			serverTime: NOW,
		}),
	);

	job = vi.fn((name: string) => {
		const job = this.jobs.find((candidate) => candidate.name === name);

		return job
			? Promise.resolve({
					job,
					runs: this.runs[name] ?? [],
					canOperate: this.canOperate,
				})
			: Promise.reject(new JobsApiError(404, "no"));
	});

	run = vi.fn((name: string, id: string): Promise<Run> => {
		const found = (this.runs[name] ?? []).find(
			(candidate) => candidate.id === id,
		)!;

		return Promise.resolve({...found, output: this.outputs[id] ?? ""});
	});

	start = vi.fn((name: string) => {
		this.calls.push(`start ${name}`);

		return Promise.resolve(this.jobs.find((job) => job.name === name)!);
	});

	pause = vi.fn((name: string) =>
		Promise.resolve(this.setPaused(name, true)),
	);

	resume = vi.fn((name: string) =>
		Promise.resolve(this.setPaused(name, false)),
	);

	private setPaused(name: string, paused: boolean): Job {
		this.calls.push(`${paused ? "pause" : "resume"} ${name}`);
		this.jobs = this.jobs.map((job) =>
			job.name === name ? {...job, paused} : job,
		);

		return this.jobs.find((job) => job.name === name)!;
	}
}

async function settle(): Promise<void> {
	for (let i = 0; i < 10; i++) {
		await Promise.resolve();
		await new Promise((resolve) => setTimeout(resolve, 0));
	}
}

describe("mountJobs", () => {
	let client: FakeClient;
	let view: JobsView | undefined;
	let container: HTMLElement;

	beforeEach(() => {
		window.localStorage.clear();
		history.replaceState(null, "", "/jobs/");
		document.documentElement.lang = "en";
		client = new FakeClient();
		container = document.createElement("div");
		document.body.append(container);
	});

	afterEach(() => {
		vi.restoreAllMocks();
		view?.destroy();
		container.remove();
		vi.useRealTimers();
	});

	async function mount(): Promise<JobsView> {
		view = mountJobs(container, {client, interval: 60_000});
		await settle();

		return view;
	}

	const items = () =>
		[...container.querySelectorAll<HTMLButtonElement>(".mjobs-item")].map(
			(item) => [
				item.querySelector(".mjobs-item__name")?.textContent,
				item.querySelector(".msa-badge")?.textContent,
			],
		);

	it("lists jobs with their state and an overview", async () => {
		await mount();

		expect(items()).toEqual([
			["feeds", "OK"],
			["stops", "Failed"],
			["archive", "Disabled"],
		]);
		expect(container.querySelector(".mjobs-item__when")?.textContent).toBe(
			"Every 5 minutes · in 5 minutes",
		);
		expect(
			container.querySelector(".mjobs-overview")?.textContent,
		).toContain("stops · Upstream answered 503");
		expect(
			container.querySelector<HTMLElement>(".mjobs-status")?.hidden,
		).toBe(true);
	});

	it("filters by state and search", async () => {
		await mount();
		const chips = [
			...container.querySelectorAll<HTMLButtonElement>(
				".mjobs-filters .msa-chip",
			),
		];
		expect(chips.map((chip) => chip.textContent)).toEqual([
			"Failed 1",
			"Disabled 1",
		]);

		chips[0]!.click();
		expect(items().map(([name]) => name)).toEqual(["stops"]);
		expect(
			container
				.querySelector(".mjobs-filters .msa-chip")
				?.getAttribute("aria-pressed"),
		).toBe("true");

		container
			.querySelector<HTMLButtonElement>(".mjobs-filters .msa-chip")!
			.click();
		const search =
			container.querySelector<HTMLInputElement>("input[type=search]")!;
		search.value = "ARCH";
		search.dispatchEvent(new Event("input"));
		expect(items().map(([name]) => name)).toEqual(["archive"]);

		search.value = "nothing";
		search.dispatchEvent(new Event("input"));
		expect(
			container.querySelector<HTMLElement>(".mjobs-empty")?.hidden,
		).toBe(false);
		expect(container.querySelector(".mjobs-empty")?.textContent).toBe(
			"No job matches.",
		);
	});

	it("shows a job with its schedule, runs and the output of a run", async () => {
		await mount();
		container.querySelector<HTMLButtonElement>(".mjobs-item")!.click();
		await settle();

		expect(location.hash).toBe("#job=feeds");
		expect(
			container
				.querySelector(".mjobs-item")
				?.getAttribute("aria-current"),
		).toBe("true");
		const facts = container.querySelector(".mjobs-facts")?.textContent;
		expect(facts).toContain("script feeds.php");
		expect(facts).toContain("Every 5 minutes *:0/5");
		expect(facts).toContain("10 min");

		const rows = [...container.querySelectorAll(".mjobs-runs tbody tr")];
		expect(
			rows.map((row) => row.querySelectorAll("td")[2]?.textContent),
		).toEqual(["Succeeded", "Failed"]);
		expect(rows[0]?.querySelectorAll("td")[3]?.textContent).toBe("2 s");
		expect(rows[0]?.querySelectorAll("td")[4]?.textContent).toBe("3 files");
		expect(rows[0]?.hasAttribute("data-selected")).toBe(true);

		const lines = [...container.querySelectorAll(".mjobs-log__line")];
		expect(lines.map((line) => line.getAttribute("data-level"))).toEqual([
			"info",
			"warning",
		]);

		rows[1]!.querySelector<HTMLButtonElement>(".mjobs-link")!.click();
		await settle();
		expect(location.hash).toBe("#job=feeds&run=r1");
		expect(client.run).toHaveBeenLastCalledWith(
			"feeds",
			"r1",
			expect.any(AbortSignal),
		);
		expect(container.querySelector(".mjobs-log")?.textContent).toBe(
			"[error] Timeout\n",
		);
	});

	it("opens the job and run from the URL", async () => {
		history.replaceState(null, "", "/jobs/#job=feeds&run=r1");
		await mount();

		expect(
			container.querySelector(".mjobs-head h2")?.textContent,
		).toContain("feeds");
		expect(container.querySelector(".mjobs-log")?.textContent).toBe(
			"[error] Timeout\n",
		);
	});

	it("runs, pauses and resumes a job", async () => {
		const shown: Array<string> = [];
		view = mountJobs(container, {
			client,
			interval: 60_000,
			status: {
				show: (spec) => shown.push(resolveText(spec.text, "en")),
				clear: () => undefined,
			},
		});
		await settle();
		view.select("stops");
		await settle();

		const button = (label: string) =>
			[
				...container.querySelectorAll<HTMLButtonElement>(
					".mjobs-actions .msa-btn",
				),
			].find((candidate) => candidate.textContent === label)!;

		button("Run now").click();
		await settle();
		button("Pause").click();
		await settle();
		expect(
			container.querySelector(".mjobs-head h2")?.textContent,
		).toContain("Failed");
		button("Resume").click();
		await settle();

		expect(client.calls).toEqual([
			"start stops",
			"pause stops",
			"resume stops",
		]);
		expect(shown).toContain("Started stops.");
		expect(shown).toContain(
			"Paused stops. Scheduled runs are skipped until it is resumed.",
		);
		expect(shown).toContain("Resumed stops.");
	});

	it("reports a started run when it ends", async () => {
		const shown: Array<string> = [];
		view = mountJobs(container, {
			client,
			interval: 60_000,
			status: {
				show: (spec) => shown.push(resolveText(spec.text, "en")),
				clear: () => undefined,
			},
		});
		await settle();
		view.select("feeds");
		await settle();

		container
			.querySelector<HTMLButtonElement>(".msa-btn--primary")!
			.click();
		await settle();
		const startedAt = new Date(Date.now() + 1000).toISOString();
		client.jobs = client.jobs.map((job) =>
			job.name === "feeds"
				? {
						...job,
						lastRun: summary("r3", {
							startedAt,
							status: "failed",
							message: "Boom",
						}),
					}
				: job,
		);
		await view.refresh();

		expect(shown).toContain("feeds: Failed.");
	});

	it("hides actions from viewers", async () => {
		client.canOperate = false;
		await mount();
		view!.select("feeds");
		await settle();

		expect(container.querySelector(".mjobs-actions")).toBeNull();
		expect(container.querySelector(".mjobs-note")?.textContent).toBe(
			"You can view these jobs, but not run, pause or resume them.",
		);
	});

	it("shows load errors with a retry", async () => {
		client.list.mockRejectedValueOnce(
			new JobsApiError(503, "Service unavailable"),
		);
		await mount();

		const status = container.querySelector<HTMLElement>(".mjobs-status")!;
		expect(status.hidden).toBe(false);
		expect(status.dataset["tone"]).toBe("error");
		expect(status.textContent).toBe(
			"Could not load the jobs: Service unavailable",
		);

		await view!.refresh();
		expect(status.hidden).toBe(true);
		expect(items()).toHaveLength(3);
	});

	it("goes back to the overview when the selected job is gone", async () => {
		history.replaceState(null, "", "/jobs/#job=retired");
		await mount();

		expect(location.hash).toBe("");
		expect(container.querySelector(".mjobs-overview")).not.toBeNull();
	});

	it("formats dates for the visitor's locale and names the server's time zone", async () => {
		vi.spyOn(navigator, "languages", "get").mockReturnValue([
			"en-GB",
			"en",
		]);
		client.list.mockImplementation(() =>
			Promise.resolve({
				jobs: client.jobs,
				canOperate: true,
				serverTime: NOW,
				timezone: "Pacific/Chatham",
			}),
		);
		await mount();
		view!.select("feeds");
		await settle();

		const started =
			container.querySelector(".mjobs-runs .mjobs-link")?.textContent ??
			"";
		expect(started).toMatch(/^7 Dec 2026, \d\d:\d\d$/);
		expect(container.querySelector(".mjobs-facts")?.textContent).toContain(
			"· Pacific/Chatham",
		);
	});

	it("speaks German", async () => {
		document.documentElement.lang = "de";
		await mount();

		expect(items()[1]).toEqual(["stops", "Fehlgeschlagen"]);
		expect(
			container.querySelector<HTMLInputElement>("input[type=search]")
				?.placeholder,
		).toBe("Jobs durchsuchen");
	});
});
