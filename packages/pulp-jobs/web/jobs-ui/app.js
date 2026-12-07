import { createAppShell, resolveText, } from "../app-shell/index.js";
import { createJobsClient } from "./api.js";
import { text } from "./format.js";
import { STRINGS } from "./strings.js";
import { mountJobs } from "./view.js";
const LANGUAGES = ["en", "de"];
const SOURCE = "https://github.com/open-mapsight/mapsight/tree/main/packages/jobs-ui";
/**
 * The jobs dashboard as a page of its own: the Mapsight app shell with the jobs view in its main
 * area, a Refresh action and an optional link back to the host application.
 */
export function createJobsApp(target, options) {
    const storageKey = options.storageKey ?? "pulp-jobs";
    // Menus and actions are built before the view; they only run after it exists.
    const refresh = () => void view.refresh();
    const menuItems = [
        {
            id: "refresh",
            label: STRINGS.refresh,
            icon: "refresh",
            hint: "R",
            onSelect: refresh,
        },
    ];
    if (options.home) {
        const { home } = options;
        menuItems.push({ type: "separator" }, {
            id: "home",
            label: Object.fromEntries(LANGUAGES.map((lang) => [
                lang,
                text("back", lang, {
                    name: resolveText(home.label, lang),
                }),
            ])),
            icon: "external",
            onSelect: () => location.assign(home.href),
        });
    }
    const shell = createAppShell(target, {
        name: options.title ?? STRINGS.appName,
        tagline: STRINGS.tagline,
        storageKey,
        languages: [...LANGUAGES],
        menus: [{ id: "jobs", label: STRINGS.jobs, items: menuItems }],
        actions: [
            {
                id: "refresh",
                label: STRINGS.refresh,
                icon: "refresh",
                iconOnly: true,
                hint: "R",
                onSelect: refresh,
            },
        ],
        legal: options.legal ?? {
            license: { name: "MIT", href: "https://opensource.org/license/mit" },
            source: { href: SOURCE },
        },
    });
    const view = mountJobs(shell.main, {
        client: createJobsClient({
            endpoint: options.endpoint,
            csrfToken: options.csrfToken,
        }),
        language: () => shell.language,
        status: shell.status,
        bindPanes: (element) => shell.bindPanes(element),
        storageKey,
    });
    const unsubscribe = shell.onLanguageChange(() => view.render());
    const onKey = (event) => {
        const target = event.target;
        const typing = target instanceof HTMLElement &&
            (target.isContentEditable ||
                ["INPUT", "SELECT", "TEXTAREA"].includes(target.tagName));
        if (event.key === "r" &&
            !typing &&
            !event.ctrlKey &&
            !event.metaKey &&
            !event.altKey) {
            event.preventDefault();
            refresh();
        }
    };
    document.addEventListener("keydown", onKey);
    return {
        shell,
        view,
        destroy: () => {
            document.removeEventListener("keydown", onKey);
            unsubscribe();
            view.destroy();
            shell.destroy();
        },
    };
}
