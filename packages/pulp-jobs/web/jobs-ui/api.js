/** An answer from the API other than 2xx, with its `error` message. */
export class JobsApiError extends Error {
    /** HTTP status, or 0 when the request did not get an answer. */
    status;
    constructor(status, message) {
        super(message);
        this.name = "JobsApiError";
        this.status = status;
    }
}
function cookie(name) {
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
export function createJobsClient(options) {
    const base = options.endpoint.endsWith("/")
        ? options.endpoint
        : `${options.endpoint}/`;
    const doFetch = options.fetch ?? globalThis.fetch.bind(globalThis);
    const job = (name) => `jobs/${encodeURIComponent(name)}`;
    async function request(path, init = {}) {
        let response;
        try {
            response = await doFetch(base + path, {
                credentials: "same-origin",
                ...init,
                headers: { Accept: "application/json", ...init.headers },
            });
        }
        catch (error) {
            if (error instanceof DOMException && error.name === "AbortError") {
                throw error;
            }
            throw new JobsApiError(0, error.message);
        }
        const text = await response.text();
        let data = null;
        try {
            data = text === "" ? null : JSON.parse(text);
        }
        catch {
            // Not JSON, such as a login page or a proxy error.
        }
        if (!response.ok) {
            const message = data !== null &&
                typeof data === "object" &&
                typeof data.error === "string"
                ? data.error
                : `${response.status} ${response.statusText}`.trim();
            throw new JobsApiError(response.status, message);
        }
        if (data === null || typeof data !== "object") {
            throw new JobsApiError(response.status, "The answer is not JSON. Is the endpoint right?");
        }
        return data;
    }
    async function change(path, body = {}) {
        const headers = {
            "Content-Type": "application/json",
        };
        if (options.csrfToken) {
            headers["X-CSRF-Token"] = options.csrfToken;
        }
        const xsrf = cookie("XSRF-TOKEN");
        if (xsrf) {
            headers["X-XSRF-Token"] = xsrf;
        }
        const data = await request(path, {
            method: "POST",
            headers,
            body: JSON.stringify(body),
        });
        return data.job;
    }
    return {
        list: (signal) => request("jobs", { signal }),
        job: (name, signal) => request(job(name), { signal }),
        run: async (name, id, signal) => (await request(`${job(name)}/runs/${encodeURIComponent(id)}`, { signal })).run,
        start: (name, runOptions) => change(`${job(name)}/run`, runOptions ? { options: runOptions } : {}),
        pause: (name) => change(`${job(name)}/pause`),
        resume: (name) => change(`${job(name)}/resume`),
    };
}
