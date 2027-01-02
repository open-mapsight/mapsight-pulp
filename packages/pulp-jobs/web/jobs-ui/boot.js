/**
 * Starts the dashboard on a page rendered by `JobsDashboard` (mapsight/pulp-jobs): reads its
 * settings from the `#pulp-jobs` element's data attributes, so the page needs no inline script.
 */
import { createJobsApp } from "./app.js";
const root = document.getElementById("pulp-jobs");
if (root) {
    const { api, title, csrfToken, homeUrl, homeLabel } = root.dataset;
    root.remove();
    createJobsApp(document.body, {
        endpoint: api ?? "api/",
        title,
        csrfToken,
        home: homeUrl
            ? { label: homeLabel ?? homeUrl, href: homeUrl }
            : undefined,
    });
}
