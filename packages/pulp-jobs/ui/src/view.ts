import {
	type PaneController,
	type StatusSpec,
	bindPanes,
	h,
	icon,
} from "@mapsight/app-shell";

import {JobsApiError, type JobsClient} from "./api.js";
import {
	type Tone,
	describeCron,
	formatDateTime,
	formatDuration,
	formatRelative,
	formatSpan,
	jobState,
	runResult,
	statusLabel,
	statusTone,
	text,
	triggerLabel,
} from "./format.js";
import type {StringKey} from "./strings.js";
import type {Job, JobDetails, JobList, Run, RunSummary} from "./types.js";

export type JobsViewOptions = {
	client: JobsClient;
	/** The current language (default: the document's, else English). */
	language?: () => string;
	/** Status line for messages (default: a line inside the view). */
	status?: {show(spec: StatusSpec): void; clear(): void};
	/** Binds the panes (default: `bindPanes()` with `storageKey`). */
	bindPanes?: (container: HTMLElement) => PaneController;
	storageKey?: string;
	/** Keep the selected job and run in the URL hash (default: true). */
	hash?: boolean;
	/** Milliseconds between refreshes (default 15 s; 3 s while a run is going). */
	interval?: number;
};

export type JobsView = {
	readonly element: HTMLElement;
	/** Reloads the jobs, the selected job and its run. */
	refresh(): Promise<void>;
	/** Selects a job (and a run of it), or the overview with `null`. */
	select(job: string | null, run?: string | null): void;
	/** Renders again, for example after a language change. */
	render(): void;
	destroy(): void;
};

type Filter = "failed" | "paused" | "disabled";

const FILTERS: ReadonlyArray<[Filter, StringKey]> = [
	["failed", "stateFailed"],
	["paused", "statePaused"],
	["disabled", "stateDisabled"],
];

const FAST_INTERVAL = 3000;

/** A run started here that has not shown up after this long is reported as not started. */
const START_TIMEOUT = 60_000;

function badge(tone: Tone, label: string): HTMLElement {
	return h(
		"span",
		{
			class: "msa-badge mjobs-badge",
			"data-tone": tone === "info" ? undefined : tone,
		},
		label,
	);
}

function errorMessage(error: unknown): string {
	return error instanceof Error ? error.message : String(error);
}

/**
 * Mounts the jobs dashboard into `container`: the job list in a side pane, the selected job with its
 * schedule and runs, and the output of a run in a bottom pane. Works inside the Mapsight app shell
 * (`createJobsApp()`) or on any page that loads `app-shell.css` and `jobs-ui.css`.
 */
export function mountJobs(
	container: HTMLElement,
	options: JobsViewOptions,
): JobsView {
	const {client} = options;
	const language = () =>
		options.language?.() ??
		(document.documentElement.lang.split("-")[0] || "en");
	/**
	 * The visitor's locale for the current language, such as en-GB for English, so dates and
	 * numbers follow their conventions. Strings only use the language part.
	 */
	const lang = () => {
		const base = language();

		return (
			navigator.languages.find(
				(candidate) => candidate.split("-")[0]?.toLowerCase() === base,
			) ?? base
		);
	};
	const browserZone = Intl.DateTimeFormat().resolvedOptions().timeZone;
	const t = (
		key: StringKey,
		vars?: Readonly<Record<string, string | number>>,
	) => text(key, lang(), vars);
	const useHash = options.hash ?? true;
	const interval = options.interval ?? 15_000;

	let list: JobList | null = null;
	let details: JobDetails | null = null;
	let run: Run | null = null;
	let selected: string | null = null;
	let selectedRun: string | null = null;
	let search = "";
	const filters = new Set<Filter>();
	const busy = new Set<string>();
	/** Jobs started here, with the time, to report when their run ends. */
	const watching = new Map<string, number>();
	let clockSkew = 0;
	let loadError: string | null = null;
	let timer: ReturnType<typeof setTimeout> | undefined;
	let controller = new AbortController();
	let destroyed = false;

	const now = () => new Date(Date.now() + clockSkew);

	// ---------- Skeleton (built once, so panes keep their state) ----------

	const listTitle = h("h2", {
		class: "msa-pane__title",
		id: "mjobs-list-title",
	});
	const listCount = h("span", {class: "msa-badge"});
	const listToggle = h(
		"button",
		{
			type: "button",
			class: "msa-btn msa-btn--quiet msa-btn--icon msa-btn--small msa-pane__toggle",
			"data-msa-pane-toggle": "mjobs-list",
		},
		icon("chevronStart"),
	);
	const searchInput = h("input", {
		type: "search",
		class: "msa-input",
		autocomplete: "off",
		spellcheck: "false",
	});
	const filterBar = h("div", {class: "mjobs-filters", role: "group"});
	const jobList = h("ul", {class: "mjobs-list", role: "list"});
	const listEmpty = h("p", {class: "mjobs-empty msa-muted", hidden: true});
	const inlineStatus = h("p", {
		class: "mjobs-status",
		role: "status",
		"aria-live": "polite",
		hidden: true,
	});

	const detail = h("div", {class: "mjobs-detail", tabindex: "-1"});

	const outputTitle = h("h2", {
		class: "msa-pane__title",
		id: "mjobs-output-title",
	});
	const outputMeta = h("span", {class: "mjobs-output__meta msa-muted"});
	const outputToggle = h(
		"button",
		{
			type: "button",
			class: "msa-btn msa-btn--quiet msa-btn--icon msa-btn--small msa-pane__toggle",
			"data-msa-pane-toggle": "mjobs-output",
		},
		icon("chevronDown"),
	);
	const outputBody = h("div", {class: "msa-pane__body mjobs-output"});

	const element = h(
		"div",
		{class: "msa-workspace mjobs"},
		h(
			"aside",
			{
				class: "msa-pane mjobs-list-pane",
				id: "mjobs-list",
				"aria-labelledby": "mjobs-list-title",
				"data-msa-pane": "start",
				"data-msa-pane-id": "mjobs-list",
				"data-msa-pane-key": "[",
				"data-msa-pane-size": 340,
				"data-msa-pane-min": 240,
				"data-msa-pane-max": 560,
			},
			h(
				"div",
				{class: "msa-pane__head"},
				listTitle,
				listCount,
				listToggle,
			),
			h(
				"div",
				{class: "msa-pane__body mjobs-list-body"},
				h(
					"div",
					{class: "mjobs-list-tools"},
					h(
						"div",
						{class: "msa-search"},
						icon("search"),
						searchInput,
					),
					filterBar,
				),
				jobList,
				listEmpty,
			),
		),
		h("div", {class: "msa-splitter", "data-msa-splitter": "mjobs-list"}),
		h(
			"section",
			{class: "msa-stage"},
			h("div", {class: "msa-stage__main"}, inlineStatus, detail),
			h("div", {
				class: "msa-splitter",
				"data-msa-splitter": "mjobs-output",
			}),
			h(
				"section",
				{
					class: "msa-pane mjobs-output-pane",
					id: "mjobs-output",
					"aria-labelledby": "mjobs-output-title",
					"data-msa-pane": "bottom",
					"data-msa-pane-id": "mjobs-output",
					"data-msa-pane-key": "\\",
					"data-msa-pane-collapse": "head",
					"data-msa-pane-size": 240,
					"data-msa-pane-min": 120,
				},
				h(
					"div",
					{class: "msa-pane__head"},
					outputTitle,
					outputMeta,
					outputToggle,
				),
				outputBody,
			),
		),
	);

	container.append(element);
	const panes = options.bindPanes
		? options.bindPanes(element)
		: bindPanes(element, options.storageKey ?? "pulp-jobs");

	// ---------- Status ----------

	function showStatus(spec: StatusSpec): void {
		if (options.status) {
			options.status.show(spec);

			return;
		}

		inlineStatus.hidden = false;
		inlineStatus.dataset["tone"] = spec.tone ?? "info";
		inlineStatus.textContent =
			typeof spec.text === "string"
				? spec.text
				: (spec.text[lang()] ?? "");
		if (spec.timeout) {
			const shown = inlineStatus.textContent;
			setTimeout(() => {
				if (inlineStatus.textContent === shown) {
					clearStatus();
				}
			}, spec.timeout);
		}
	}

	function clearStatus(): void {
		if (options.status) {
			options.status.clear();
		} else {
			inlineStatus.hidden = true;
			inlineStatus.textContent = "";
		}
	}

	// ---------- Rendering ----------

	/** Keeps keyboard focus on the same item when a part is rendered again. */
	function keepFocus(render: () => void): void {
		const active = document.activeElement;
		const key =
			active instanceof HTMLElement && element.contains(active)
				? active.dataset["focusKey"]
				: undefined;
		render();
		if (key) {
			element
				.querySelector<HTMLElement>(
					`[data-focus-key="${CSS.escape(key)}"]`,
				)
				?.focus();
		}
	}

	function visibleJobs(): ReadonlyArray<Job> {
		const query = search.trim().toLowerCase();

		return (list?.jobs ?? []).filter((job) => {
			if (filters.size > 0) {
				const state = jobState(job).key;
				const matches =
					(filters.has("failed") && state === "failed") ||
					(filters.has("paused") && job.paused) ||
					(filters.has("disabled") && !job.enabled);
				if (!matches) {
					return false;
				}
			}

			return (
				query === "" ||
				[job.name, job.description, job.target].some((value) =>
					value.toLowerCase().includes(query),
				)
			);
		});
	}

	function scheduleText(job: Job): string {
		if (!job.schedule) {
			return t("unscheduled");
		}

		return (
			describeCron(job.schedule.cron, lang()) ?? job.schedule.expression
		);
	}

	function renderList(): void {
		const jobs = list?.jobs ?? [];
		listTitle.textContent = t("jobs");
		listCount.textContent = String(jobs.length);
		searchInput.placeholder = t("searchJobs");
		searchInput.setAttribute("aria-label", t("searchJobs"));
		filterBar.setAttribute("aria-label", t("filterJobs"));
		listToggle.setAttribute("aria-label", t("jobs"));

		filterBar.replaceChildren(
			...FILTERS.flatMap(([filter, label]) => {
				const count = jobs.filter((job) =>
					filter === "failed"
						? jobState(job).key === "failed"
						: filter === "paused"
							? job.paused
							: !job.enabled,
				).length;
				if (count === 0 && !filters.has(filter)) {
					return [];
				}

				const chip = h(
					"button",
					{
						type: "button",
						class: "msa-chip",
						"aria-pressed": filters.has(filter) ? "true" : "false",
						"data-focus-key": `filter:${filter}`,
					},
					`${t(label)} ${count}`,
				);
				chip.addEventListener("click", () => {
					if (filters.has(filter)) {
						filters.delete(filter);
					} else {
						filters.add(filter);
					}

					keepFocus(renderList);
				});

				return [chip];
			}),
		);

		const visible = visibleJobs();
		const current = now();
		jobList.replaceChildren(
			...visible.map((job) => {
				const state = jobState(job);
				const when = job.nextRun
					? `${scheduleText(job)} · ${formatRelative(job.nextRun, current, lang())}`
					: scheduleText(job);
				const button = h(
					"button",
					{
						type: "button",
						class: "mjobs-item",
						"aria-current":
							job.name === selected ? "true" : undefined,
						"data-focus-key": `job:${job.name}`,
						"data-state": state.key,
					},
					h(
						"span",
						{class: "mjobs-item__top"},
						h("span", {class: "mjobs-item__name"}, job.name),
						badge(state.tone, t(state.label)),
					),
					job.description
						? h(
								"span",
								{class: "mjobs-item__desc"},
								job.description,
							)
						: null,
					h("span", {class: "mjobs-item__when msa-muted"}, when),
				);
				button.addEventListener("click", () => select(job.name));

				return h("li", null, button);
			}),
		);

		listEmpty.hidden = visible.length > 0 || list === null;
		listEmpty.textContent =
			jobs.length === 0 ? t("noJobs") : t("noMatches");
	}

	function actionButton(
		label: StringKey,
		iconName: "play" | "pause" | "refresh",
		onClick: () => void,
		{
			primary = false,
			disabled = false,
			key,
		}: {primary?: boolean; disabled?: boolean; key: string},
	): HTMLButtonElement {
		const button = h(
			"button",
			{
				type: "button",
				class: `msa-btn${primary ? " msa-btn--primary" : ""}`,
				disabled,
				"data-focus-key": key,
			},
			icon(iconName),
			h("span", null, t(label)),
		);
		button.addEventListener("click", onClick);

		return button;
	}

	function fact(
		label: StringKey,
		...value: Array<Node | string | null>
	): Array<HTMLElement> {
		return [h("dt", null, t(label)), h("dd", null, ...value)];
	}

	function renderOverview(): void {
		const jobs = list?.jobs ?? [];
		const failed = jobs.filter((job) => jobState(job).key === "failed");
		const upcoming = jobs
			.filter((job) => job.nextRun !== null)
			.toSorted((a, b) => (a.nextRun! < b.nextRun! ? -1 : 1))
			.slice(0, 6);
		const current = now();
		const link = (job: Job, extra: string) => {
			const button = h(
				"button",
				{
					type: "button",
					class: "mjobs-link",
					"data-focus-key": `overview:${job.name}`,
				},
				job.name,
			);
			button.addEventListener("click", () => select(job.name));

			return h(
				"li",
				null,
				button,
				h("span", {class: "msa-muted"}, ` · ${extra}`),
			);
		};

		detail.replaceChildren(
			h(
				"div",
				{class: "mjobs-overview"},
				h(
					"p",
					{class: "msa-muted"},
					list === null ? t("loading") : t("selectJob"),
				),
				failed.length > 0
					? h(
							"section",
							{class: "mjobs-section"},
							h(
								"h3",
								null,
								badge("error", t("stateFailed")),
								" ",
								String(failed.length),
							),
							h(
								"ul",
								{class: "mjobs-plain"},
								failed.map((job) =>
									link(
										job,
										job.lastRun
											? runResult(job.lastRun, lang())
											: "",
									),
								),
							),
						)
					: null,
				upcoming.length > 0
					? h(
							"section",
							{class: "mjobs-section"},
							h("h3", null, t("nextRun")),
							h(
								"ul",
								{class: "mjobs-plain"},
								upcoming.map((job) =>
									link(
										job,
										`${formatRelative(job.nextRun!, current, lang())} (${formatDateTime(job.nextRun!, lang())})`,
									),
								),
							),
						)
					: null,
			),
		);
	}

	function renderDetail(): void {
		const job =
			details?.job.name === selected
				? details.job
				: list?.jobs.find((candidate) => candidate.name === selected);

		if (!selected || !job) {
			renderOverview();

			return;
		}

		const canOperate = details?.canOperate ?? list?.canOperate ?? false;
		const state = jobState(job);
		const running = job.lastRun?.status === "running";
		const isBusy = busy.has(job.name);
		const current = now();

		const actions = canOperate
			? h(
					"div",
					{class: "mjobs-actions"},
					job.paused
						? actionButton(
								"resume",
								"play",
								() => void operate(job.name, "resume"),
								{
									disabled: isBusy,
									key: "action:resume",
								},
							)
						: actionButton(
								"pause",
								"pause",
								() => void operate(job.name, "pause"),
								{
									disabled: isBusy || job.schedule === null,
									key: "action:pause",
								},
							),
					actionButton(
						"runNow",
						"play",
						() => void operate(job.name, "run"),
						{
							primary: true,
							disabled:
								isBusy || running || watching.has(job.name),
							key: "action:run",
						},
					),
				)
			: null;

		const schedule = job.schedule
			? [
					describeCron(job.schedule.cron, lang()) ??
						job.schedule.expression,
					" ",
					h(
						"code",
						{
							class: "mjobs-code msa-muted",
							title: `cron: ${job.schedule.cron}\nsystemd: ${job.schedule.calendar}`,
						},
						job.schedule.expression,
					),
					// Schedules run in the server's time zone.
					list?.timezone && list.timezone !== browserZone
						? h("span", {class: "msa-muted"}, ` · ${list.timezone}`)
						: null,
				]
			: [t("unscheduled")];

		const nextRun = job.nextRun
			? `${formatDateTime(job.nextRun, lang())} (${formatRelative(job.nextRun, current, lang())})`
			: job.paused
				? `${t("noNextRun")} · ${t("statePaused")}`
				: !job.enabled
					? `${t("noNextRun")} · ${t("stateDisabled")}`
					: t("noNextRun");

		const runs = details?.job.name === job.name ? details.runs : [];

		detail.replaceChildren(
			h(
				"header",
				{class: "mjobs-head"},
				h(
					"div",
					{class: "mjobs-head__title"},
					h(
						"h2",
						null,
						job.name,
						" ",
						badge(state.tone, t(state.label)),
					),
					job.description
						? h("p", {class: "msa-muted"}, job.description)
						: null,
				),
				actions,
			),
			...(canOperate
				? []
				: [h("p", {class: "mjobs-note msa-muted"}, t("viewOnly"))]),
			h(
				"dl",
				{class: "mjobs-facts"},
				fact(
					"does",
					h(
						"code",
						{class: "mjobs-code"},
						`${job.kind} ${job.target}`,
					),
				),
				fact("schedule", ...schedule),
				fact("nextRun", nextRun),
				job.randomizedDelay > 0
					? fact(
							"randomizedDelay",
							t("upTo", {span: formatSpan(job.randomizedDelay)}),
						)
					: [],
				fact(
					"timeout",
					job.timeout ? formatSpan(job.timeout) : t("none"),
				),
			),
			h("h3", {class: "mjobs-subhead"}, t("runs")),
			runs.length === 0
				? h(
						"p",
						{class: "msa-muted"},
						details?.job.name === job.name
							? t("noRuns")
							: t("loading"),
					)
				: runTable(runs),
		);
	}

	function runTable(runs: ReadonlyArray<RunSummary>): HTMLElement {
		const shownRun = selectedRun ?? runs[0]?.id ?? null;

		return h(
			"div",
			{class: "mjobs-table-wrap"},
			h(
				"table",
				{class: "mjobs-runs"},
				h(
					"thead",
					null,
					h(
						"tr",
						null,
						(
							[
								"started",
								"trigger",
								"status",
								"duration",
								"result",
							] as const
						).map((key) => h("th", {scope: "col"}, t(key))),
					),
				),
				h(
					"tbody",
					null,
					runs.map((summary) => {
						const open = h(
							"button",
							{
								type: "button",
								class: "mjobs-link",
								"aria-pressed":
									summary.id === shownRun ? "true" : "false",
								"data-focus-key": `run:${summary.id}`,
								title: summary.id,
							},
							formatDateTime(summary.startedAt, lang()),
						);
						open.addEventListener("click", () =>
							select(selected, summary.id),
						);

						return h(
							"tr",
							{
								"data-selected":
									summary.id === shownRun ? "" : undefined,
							},
							h("td", null, open),
							h("td", null, t(triggerLabel(summary.trigger))),
							h(
								"td",
								null,
								badge(
									statusTone(summary.status),
									t(statusLabel(summary.status)),
								),
							),
							h(
								"td",
								{class: "mjobs-num"},
								summary.durationMs === null
									? "–"
									: formatDuration(
											summary.durationMs,
											lang(),
										),
							),
							h(
								"td",
								{class: "mjobs-result"},
								runResult(summary, lang()),
							),
						);
					}),
				),
			),
		);
	}

	function renderOutput(): void {
		outputTitle.textContent = t("output");
		outputToggle.setAttribute("aria-label", t("output"));

		const runs = details?.job.name === selected ? details.runs : [];
		const shownId = selectedRun ?? runs[0]?.id ?? null;
		const summary =
			runs.find((candidate) => candidate.id === shownId) ?? null;

		outputMeta.textContent = summary
			? `${formatDateTime(summary.startedAt, lang())} · ${t(statusLabel(summary.status))}`
			: "";

		if (!summary) {
			outputBody.replaceChildren(
				h(
					"p",
					{class: "mjobs-empty msa-muted"},
					t(selected ? "noRuns" : "selectRun"),
				),
			);

			return;
		}

		if (summary.status === "running") {
			outputBody.replaceChildren(
				h(
					"p",
					{class: "mjobs-empty msa-muted"},
					t("outputWhileRunning"),
				),
			);

			return;
		}

		if (!run || run.id !== summary.id) {
			outputBody.replaceChildren(
				h("p", {class: "mjobs-empty msa-muted"}, t("loading")),
			);

			return;
		}

		const lines = run.output === "" ? [] : run.output.split("\n");
		outputBody.replaceChildren(
			lines.length === 0
				? h(
						"p",
						{class: "mjobs-empty msa-muted"},
						run.message ?? t("noOutput"),
					)
				: h(
						"pre",
						{
							class: "mjobs-log",
							tabindex: "0",
							"aria-labelledby": "mjobs-output-title",
						},
						lines.map((line) => {
							const level = /^\[(\w+)\]/.exec(line)?.[1];

							return h(
								"span",
								{class: "mjobs-log__line", "data-level": level},
								line,
								"\n",
							);
						}),
					),
		);
	}

	function render(): void {
		keepFocus(() => {
			renderList();
			renderDetail();
			renderOutput();
		});
	}

	// ---------- Data ----------

	function reportFinishedRuns(): void {
		for (const [name, since] of watching) {
			const job = list?.jobs.find((candidate) => candidate.name === name);
			const last = job?.lastRun;
			const startedSince =
				last !== null &&
				last !== undefined &&
				new Date(last.startedAt).getTime() >= since - 5000;

			if (!startedSince && now().getTime() - since > START_TIMEOUT) {
				watching.delete(name);
				showStatus({tone: "warn", text: t("notStarted", {name})});
				continue;
			}

			if (!job || !last) {
				continue;
			}

			if (last.status !== "running" && startedSince) {
				watching.delete(name);
				showStatus({
					tone:
						last.status === "failed"
							? "error"
							: last.status === "succeeded"
								? "ok"
								: "info",
					text: t("finished_", {
						name,
						status: t(statusLabel(last.status)),
					}),
					timeout: last.status === "failed" ? undefined : 6000,
				});
			}
		}
	}

	async function load(): Promise<void> {
		controller.abort();
		controller = new AbortController();
		const {signal} = controller;
		const name = selected;

		const [nextList, nextDetails] = await Promise.all([
			client.list(signal),
			name
				? client.job(name, signal).catch((error: unknown) => {
						if (
							error instanceof JobsApiError &&
							error.status === 404
						) {
							return null;
						}

						throw error;
					})
				: Promise.resolve(null),
		]);

		list = nextList;
		clockSkew = new Date(nextList.serverTime).getTime() - Date.now();
		details = nextDetails;
		if (name && !nextDetails && selected === name) {
			// The job is gone, for example after a deployment.
			selected = null;
			selectedRun = null;
			run = null;
			writeHash();
		}

		const runs = details?.runs ?? [];
		const shownId = selectedRun ?? runs[0]?.id ?? null;
		const summary = runs.find((candidate) => candidate.id === shownId);
		if (
			name &&
			summary &&
			summary.status !== "running" &&
			(run?.id !== summary.id || run.status !== summary.status)
		) {
			run = await client.run(name, summary.id, signal).catch(() => null);
		}
	}

	async function refresh(): Promise<void> {
		clearTimeout(timer);
		try {
			await load();
			if (loadError !== null) {
				loadError = null;
				clearStatus();
			}

			reportFinishedRuns();
		} catch (error) {
			if (error instanceof DOMException && error.name === "AbortError") {
				return;
			}

			loadError = errorMessage(error);
			showStatus({
				tone: "error",
				text: t("loadFailed", {error: loadError}),
				action: {label: t("retry"), onSelect: () => void refresh()},
			});
		}

		if (destroyed) {
			return;
		}

		render();
		scheduleRefresh();
	}

	function scheduleRefresh(soon = false): void {
		clearTimeout(timer);
		if (destroyed || document.hidden) {
			return;
		}

		const active =
			soon ||
			watching.size > 0 ||
			(selected !== null &&
				list?.jobs.find((job) => job.name === selected)?.lastRun
					?.status === "running");
		timer = setTimeout(
			() => void refresh(),
			soon ? 1000 : active ? Math.min(FAST_INTERVAL, interval) : interval,
		);
	}

	async function operate(
		name: string,
		action: "run" | "pause" | "resume",
	): Promise<void> {
		busy.add(name);
		render();
		try {
			const job =
				action === "run"
					? await client.start(name)
					: action === "pause"
						? await client.pause(name)
						: await client.resume(name);

			if (list) {
				list = {
					...list,
					jobs: list.jobs.map((candidate) =>
						candidate.name === name ? job : candidate,
					),
				};
			}

			if (details?.job.name === name) {
				details = {...details, job};
			}

			if (action === "run") {
				watching.set(name, Date.now() + clockSkew);
			}

			showStatus({
				tone: action === "run" ? "busy" : "ok",
				text: t(
					action === "run"
						? "started_"
						: action === "pause"
							? "paused_"
							: "resumed_",
					{name},
				),
				timeout: action === "run" ? undefined : 6000,
			});
		} catch (error) {
			showStatus({
				tone: "error",
				text: t("actionFailed", {name, error: errorMessage(error)}),
			});
		} finally {
			busy.delete(name);
		}

		await refresh();
		if (action === "run" && watching.has(name)) {
			// The run records its start within a moment; show it without waiting a full interval.
			scheduleRefresh(true);
		}
	}

	// ---------- Selection and URL ----------

	function readHash(): {job: string | null; run: string | null} {
		const params = new URLSearchParams(location.hash.slice(1));

		return {job: params.get("job"), run: params.get("run")};
	}

	function writeHash(): void {
		if (!useHash) {
			return;
		}

		const params = new URLSearchParams();
		if (selected) {
			params.set("job", selected);
		}

		if (selected && selectedRun) {
			params.set("run", selectedRun);
		}

		const hash = params.toString();
		if (location.hash.slice(1) !== hash) {
			history.replaceState(
				null,
				"",
				hash ? `#${hash}` : `${location.pathname}${location.search}`,
			);
		}
	}

	function select(job: string | null, runId: string | null = null): void {
		const jobChanged = job !== selected;
		selected = job;
		selectedRun = runId;
		if (jobChanged) {
			details = null;
			run = null;
		}

		writeHash();
		render();
		if (jobChanged) {
			detail.scrollTop = 0;
			// Below 800 px the panes stack: show the job instead of the top of the list.
			if (job && window.matchMedia?.("(max-width: 800px)").matches) {
				detail.scrollIntoView({block: "start"});
			}
		}

		void refresh();
	}

	searchInput.addEventListener("input", () => {
		search = searchInput.value;
		renderList();
	});

	const onHashChange = () => {
		const {job, run: runId} = readHash();
		if (job !== selected || runId !== selectedRun) {
			select(job, runId);
		}
	};

	const onVisibility = () => {
		if (document.hidden) {
			clearTimeout(timer);
		} else {
			void refresh();
		}
	};

	if (useHash) {
		window.addEventListener("hashchange", onHashChange);
		const initial = readHash();
		selected = initial.job;
		selectedRun = initial.run;
	}

	document.addEventListener("visibilitychange", onVisibility);

	showStatus({tone: "busy", text: t("loading"), progress: null});
	render();
	const ready = refresh().then(() => {
		if (loadError === null) {
			clearStatus();
		}
	});

	return {
		element,
		refresh: () => ready.then(refresh),
		select,
		render,
		destroy: () => {
			destroyed = true;
			clearTimeout(timer);
			controller.abort();
			window.removeEventListener("hashchange", onHashChange);
			document.removeEventListener("visibilitychange", onVisibility);
			panes.destroy();
			element.remove();
		},
	};
}
