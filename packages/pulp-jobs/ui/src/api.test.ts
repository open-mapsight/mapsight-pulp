import {afterEach, describe, expect, it, vi} from "vitest";

import {JobsApiError, createJobsClient} from "./api.js";

function respond(status: number, body: unknown, statusText = ""): Response {
	return new Response(
		typeof body === "string" ? body : JSON.stringify(body),
		{
			status,
			statusText,
		},
	);
}

describe("createJobsClient", () => {
	afterEach(() => {
		document.cookie = "XSRF-TOKEN=; expires=Thu, 01 Jan 1970 00:00:00 GMT";
	});

	it("reads jobs, a job and a run", async () => {
		const fetch = vi.fn(() =>
			Promise.resolve(
				respond(200, {
					jobs: [],
					canOperate: false,
					serverTime: "",
					run: {id: "r 1"},
				}),
			),
		);
		const client = createJobsClient({endpoint: "/admin/jobs/api", fetch});

		await client.list();
		await client.job("a/b");
		expect(await client.run("a/b", "r 1")).toEqual({id: "r 1"});

		expect(
			fetch.mock.calls.map((call) => (call as unknown as [string])[0]),
		).toEqual([
			"/admin/jobs/api/jobs",
			"/admin/jobs/api/jobs/a%2Fb",
			"/admin/jobs/api/jobs/a%2Fb/runs/r%201",
		]);
		const init = (
			fetch.mock.calls[0] as unknown as [string, RequestInit]
		)[1];
		expect(init.credentials).toBe("same-origin");
		expect(init.headers).toEqual({Accept: "application/json"});
	});

	it("sends changes as JSON with CSRF headers", async () => {
		document.cookie = "XSRF-TOKEN=cookie%3Dvalue";
		const fetch = vi.fn(() =>
			Promise.resolve(respond(202, {job: {name: "feeds"}})),
		);
		const client = createJobsClient({
			endpoint: "api/",
			csrfToken: "token",
			fetch,
		});

		expect(await client.start("feeds", {since: "2026-12-01"})).toEqual({
			name: "feeds",
		});
		await client.pause("feeds");

		const [url, init] = fetch.mock.calls[0] as unknown as [
			string,
			RequestInit,
		];
		expect(url).toBe("api/jobs/feeds/run");
		expect(init.method).toBe("POST");
		expect(init.body).toBe('{"options":{"since":"2026-12-01"}}');
		expect(init.headers).toEqual({
			Accept: "application/json",
			"Content-Type": "application/json",
			"X-CSRF-Token": "token",
			"X-XSRF-Token": "cookie=value",
		});
		expect(
			(fetch.mock.calls[1] as unknown as [string, RequestInit])[1].body,
		).toBe("{}");
	});

	it("turns failures into JobsApiError", async () => {
		const answers = [
			respond(409, {error: '"feeds" is running already.'}),
			respond(502, "<html>Bad gateway</html>", "Bad Gateway"),
			respond(200, "<html>Login</html>"),
		];
		const client = createJobsClient({
			endpoint: "api/",
			fetch: vi.fn(() => Promise.resolve(answers.shift()!)),
		});

		await expect(client.start("feeds")).rejects.toEqual(
			new JobsApiError(409, '"feeds" is running already.'),
		);
		await expect(client.list()).rejects.toMatchObject({
			status: 502,
			message: "502 Bad Gateway",
		});
		await expect(client.list()).rejects.toMatchObject({
			status: 200,
			message: "The answer is not JSON. Is the endpoint right?",
		});

		const offline = createJobsClient({
			endpoint: "api/",
			fetch: vi.fn(() =>
				Promise.reject(new TypeError("Failed to fetch")),
			),
		});
		await expect(offline.list()).rejects.toMatchObject({
			status: 0,
			message: "Failed to fetch",
		});
	});
});
