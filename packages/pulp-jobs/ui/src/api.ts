import type {Job, JobDetails, JobList, Run} from "./types.js";

export type JobsClientOptions = {
	/** URL of the jobs API, such as `api/` or `/admin/jobs/api/`. */
	endpoint: string;
	/** Sent with changes as `X-CSRF-Token`, for hosts that check one. */
	csrfToken?: string;
	fetch?: typeof fetch;
};

export type JobsClient = {
	list(signal?: AbortSignal): Promise<JobList>;
	job(name: string, signal?: AbortSignal): Promise<JobDetails>;
	run(job: string, id: string, signal?: AbortSignal): Promise<Run>;
	start(
		job: string,
		options?: Readonly<Record<string, string>>,
	): Promise<Job>;
	pause(job: string): Promise<Job>;
	resume(job: string): Promise<Job>;
};

/** An answer from the API other than 2xx, with its `error` message. */
export class JobsApiError extends Error {
	/** HTTP status, or 0 when the request did not get an answer. */
	readonly status: number;

	constructor(status: number, message: string) {
		super(message);
		this.name = "JobsApiError";
		this.status = status;
	}
}

function cookie(name: string): string | undefined {
	if (typeof document === "undefined") {
		return undefined;
	}

	for (const part of document.cookie.split(";")) {
		const [key, ...value] = part.trim().split("=");
		if (key === name) {
			return decodeURIComponent(value.join("="));
		}
	}

	return undefined;
}

export function createJobsClient(options: JobsClientOptions): JobsClient {
	const base = options.endpoint.endsWith("/")
		? options.endpoint
		: `${options.endpoint}/`;
	const doFetch = options.fetch ?? globalThis.fetch.bind(globalThis);
	const job = (name: string) => `jobs/${encodeURIComponent(name)}`;

	async function request<T>(
		path: string,
		init: RequestInit = {},
	): Promise<T> {
		let response: Response;
		try {
			response = await doFetch(base + path, {
				credentials: "same-origin",
				...init,
				headers: {Accept: "application/json", ...init.headers},
			});
		} catch (error) {
			if (error instanceof DOMException && error.name === "AbortError") {
				throw error;
			}

			throw new JobsApiError(0, (error as Error).message);
		}

		const text = await response.text();
		let data: unknown = null;
		try {
			data = text === "" ? null : JSON.parse(text);
		} catch {
			// Not JSON, such as a login page or a proxy error.
		}

		if (!response.ok) {
			const message =
				data !== null &&
				typeof data === "object" &&
				typeof (data as {error?: unknown}).error === "string"
					? (data as {error: string}).error
					: `${response.status} ${response.statusText}`.trim();
			throw new JobsApiError(response.status, message);
		}

		if (data === null || typeof data !== "object") {
			throw new JobsApiError(
				response.status,
				"The answer is not JSON. Is the endpoint right?",
			);
		}

		return data as T;
	}

	async function change(path: string, body: object = {}): Promise<Job> {
		const headers: Record<string, string> = {
			"Content-Type": "application/json",
		};
		if (options.csrfToken) {
			headers["X-CSRF-Token"] = options.csrfToken;
		}

		const xsrf = cookie("XSRF-TOKEN");
		if (xsrf) {
			headers["X-XSRF-Token"] = xsrf;
		}

		const data = await request<{job: Job}>(path, {
			method: "POST",
			headers,
			body: JSON.stringify(body),
		});

		return data.job;
	}

	return {
		list: (signal) => request<JobList>("jobs", {signal}),
		job: (name, signal) => request<JobDetails>(job(name), {signal}),
		run: async (name, id, signal) =>
			(
				await request<{run: Run}>(
					`${job(name)}/runs/${encodeURIComponent(id)}`,
					{signal},
				)
			).run,
		start: (name, runOptions) =>
			change(`${job(name)}/run`, runOptions ? {options: runOptions} : {}),
		pause: (name) => change(`${job(name)}/pause`),
		resume: (name) => change(`${job(name)}/resume`),
	};
}
