import { openDialog, renderContent, } from "./dialog.js";
import { h } from "./dom.js";
import { icon } from "./icons.js";
import { createLanguageController } from "./lang.js";
import { createMenuBar, createMenuButton, } from "./menu.js";
import { bindPanes } from "./panes.js";
import { createStatus } from "./status.js";
import { LANGUAGE_NAMES, resolveText, shellString, } from "./text.js";
import { createThemeController } from "./theme.js";
const MAPSIGHT_URL = "https://open-mapsight.org/";
let shellCounter = 0;
/**
 * Mounts the shared Mapsight tool chrome into `target` and returns slots and
 * controllers. Everything is plain DOM: React or other UI mounts into
 * `shell.main`, static pages pass their nodes via `content`.
 */
export function createAppShell(target, options) {
    const storageKey = options.storageKey ?? "msa";
    let aboutOptions = options.about;
    let legalOptions = options.legal;
    const lang = createLanguageController(options.languages ?? ["en", "de"], options.defaultLanguage ?? "en", `${storageKey}:lang`);
    const theme = createThemeController(`${storageKey}:theme`);
    const t = (text) => resolveText(text, lang.current);
    const s = (key, vars) => shellString(key, lang.current, options.strings, vars);
    const mainId = `msa-main-${++shellCounter}`;
    const main = h("main", { class: "msa-main", id: mainId, tabindex: "-1" });
    const toolbar = h("div", { class: "msa-bar__tools" });
    const actionsSlot = h("div", { class: "msa-bar__actions" });
    const footerMeta = h("div", { class: "msa-foot__meta" });
    const progress = h("div", { class: "msa-progress", hidden: true, "aria-hidden": "true" }, h("div", { class: "msa-progress__fill" }));
    const status = createStatus(progress, () => lang.current, () => s("dismiss"));
    const skip = h("a", { class: "msa-skip", href: `#${mainId}` });
    const markButton = h("button", { type: "button", class: "msa-mark" });
    const nameEl = h("span", { class: "msa-bar__name" });
    const langButton = h("button", {
        type: "button",
        class: "msa-btn msa-btn--quiet msa-btn--lang",
    });
    const themeButton = h("button", {
        type: "button",
        class: "msa-btn msa-btn--quiet msa-btn--icon",
    });
    const menubar = createMenuBar(options.menus ?? [], t, "");
    let menus = options.menus ?? [];
    // When the bar runs out of room, all menus collapse into one button with
    // a group per menu (see fitBar).
    const compactSpec = () => ({
        id: "menu",
        label: s("menu"),
        icon: "menu",
        iconOnly: true,
        items: () => menus.flatMap((menu, index) => [
            ...(index ? [{ type: "separator" }] : []),
            { type: "group", label: menu.label },
            ...(typeof menu.items === "function"
                ? menu.items()
                : menu.items),
        ]),
    });
    const compactMenu = createMenuButton(compactSpec(), t);
    compactMenu.element.classList.add("msa-bar__menu");
    const footName = h("strong", { class: "msa-foot__name" });
    const footLinks = h("nav", { class: "msa-foot__links" });
    const bar = h("header", { class: "msa-bar" }, markButton, options.showName === false ? null : nameEl, menubar.element, compactMenu.element, toolbar, h("div", { class: "msa-bar__end" }, actionsSlot, lang.available.length > 1 ? langButton : null, themeButton), progress);
    const footer = h("footer", { class: "msa-foot" }, footName, footerMeta, footLinks);
    const root = h("div", { class: "msa-app", "data-msa-app": "" }, skip, bar, status.element, main, footer);
    if (options.content) {
        main.append(...options.content);
    }
    let actions = options.actions ?? [];
    const fitBar = () => {
        const wasCompact = bar.hasAttribute("data-msa-compact");
        bar.removeAttribute("data-msa-compact");
        // The bar itself, or a slot squeezed below its content (overlap).
        const overflows = (element) => element.scrollWidth > element.clientWidth + 1;
        const compact = menus.length > 0 &&
            (overflows(bar) ||
                overflows(toolbar) ||
                overflows(menubar.element));
        bar.toggleAttribute("data-msa-compact", compact);
        if (compact !== wasCompact) {
            menubar.close();
            compactMenu.close();
        }
    };
    const barObserver = typeof ResizeObserver === "function"
        ? new ResizeObserver(() => fitBar())
        : null;
    const actionButtons = new Map();
    const read = (value, fallback) => value === undefined
        ? fallback
        : typeof value === "function"
            ? value()
            : value;
    let moreMenu = null;
    const renderActions = () => {
        moreMenu?.destroy();
        moreMenu = null;
        actionsSlot.replaceChildren();
        actionButtons.clear();
        for (const action of actions) {
            const iconOnly = action.iconOnly ?? (Boolean(action.icon) && !action.primary);
            // Labelled actions with an icon shrink to the icon on narrow screens.
            const collapsible = Boolean(action.icon) && !iconOnly;
            const label = t(action.label);
            const button = h("button", {
                type: "button",
                class: [
                    "msa-btn",
                    action.primary ? "msa-btn--primary" : "msa-btn--quiet",
                    iconOnly ? "msa-btn--icon" : "",
                    collapsible ? "msa-btn--collapsible" : "",
                ]
                    .filter(Boolean)
                    .join(" "),
                "aria-label": iconOnly ? label : undefined,
                title: action.hint
                    ? `${label} (${action.hint})`
                    : iconOnly || collapsible
                        ? label
                        : undefined,
                "data-msa-action": action.id,
                "data-msa-overflow": action.overflow,
            }, action.icon ? icon(action.icon) : null, iconOnly ? null : h("span", { class: "msa-btn__label" }, label));
            button.addEventListener("click", () => action.onSelect());
            actionButtons.set(action.id, button);
            actionsSlot.append(button);
        }
        const overflow = actions.filter((action) => action.overflow);
        if (overflow.length) {
            moreMenu = createMenuButton({
                id: "more",
                label: s("more"),
                icon: "more",
                iconOnly: true,
                items: () => overflow.map((action) => ({
                    id: action.id,
                    label: action.label,
                    icon: action.icon,
                    hint: action.hint,
                    disabled: action.disabled,
                    checked: action.pressed,
                    onSelect: action.onSelect,
                })),
            }, t);
            moreMenu.element.classList.add("msa-bar__more");
            actionsSlot.append(moreMenu.element);
        }
        refreshActions();
    };
    const refreshActions = () => {
        for (const action of actions) {
            const button = actionButtons.get(action.id);
            if (!button) {
                continue;
            }
            button.disabled = read(action.disabled, false);
            if (action.pressed !== undefined) {
                button.setAttribute("aria-pressed", String(read(action.pressed, false)));
            }
        }
    };
    const legalPages = () => {
        const legal = legalOptions ?? {};
        const href = (page) => page && typeof page === "object" && "href" in page
            ? t(page.href)
            : null;
        const pages = [
            ["about", s("about"), null],
        ];
        if (legal.imprint) {
            pages.push(["imprint", s("imprint"), href(legal.imprint)]);
        }
        if (legal.privacy) {
            pages.push(["privacy", s("privacy"), href(legal.privacy)]);
        }
        if (legal.accessibility) {
            pages.push([
                "accessibility",
                s("accessibility"),
                href(legal.accessibility),
            ]);
        }
        if (legal.license?.body || legal.license?.href) {
            pages.push([
                "license",
                s("license"),
                legal.license.body ? null : t(legal.license.href),
            ]);
        }
        if (legal.source) {
            pages.push(["source", s("source"), t(legal.source.href)]);
        }
        return pages;
    };
    const renderChrome = () => {
        const name = t(options.name);
        skip.textContent = s("skipToContent");
        nameEl.textContent = name;
        footName.textContent = name;
        markButton.replaceChildren(options.mark?.() ??
            h("span", { class: "msa-mark__initial", "aria-hidden": "true" }, name.charAt(0)));
        markButton.setAttribute("aria-label", s("aboutApp", { name }));
        markButton.title = options.tagline
            ? `${name} – ${t(options.tagline)}`
            : name;
        menubar.element.setAttribute("aria-label", name);
        const other = lang.available[(lang.available.indexOf(lang.current) + 1) %
            lang.available.length];
        const otherName = LANGUAGE_NAMES[other] ?? other;
        langButton.textContent = other.toUpperCase();
        langButton.setAttribute("lang", other);
        langButton.setAttribute("aria-label", otherName);
        langButton.title = `${s("languageLabel")}: ${otherName}`;
        const toDark = theme.resolved === "light";
        themeButton.replaceChildren(icon(toDark ? "moon" : "sun"));
        themeButton.setAttribute("aria-label", s(toDark ? "themeToDark" : "themeToLight"));
        themeButton.title = s(toDark ? "themeToDark" : "themeToLight");
        footLinks.setAttribute("aria-label", s("about"));
        footLinks.replaceChildren(...legalPages().map(([kind, label, href]) => href
            ? h("a", {
                class: "msa-foot__link",
                href,
                rel: kind === "source" ? "noopener" : undefined,
            }, label)
            : h("button", {
                type: "button",
                class: "msa-foot__link",
                "data-msa-legal": kind,
            }, label)), h("span", { class: "msa-foot__by" }, `${s("builtWith")} `, h("a", { href: MAPSIGHT_URL, rel: "noopener" }, "Mapsight")));
        if (options.documentTitle !== false) {
            document.title = options.tagline
                ? `${name} – ${t(options.tagline)}`
                : name;
        }
    };
    const aboutBody = () => {
        const name = t(options.name);
        const about = aboutOptions ?? {};
        const license = legalOptions?.license;
        const fragment = document.createDocumentFragment();
        if (options.tagline) {
            fragment.append(h("p", { class: "msa-lead" }, t(options.tagline)));
        }
        if (about.body) {
            fragment.append(renderContent(about.body, lang.current));
        }
        const facts = h("dl", { class: "msa-facts" });
        if (about.version) {
            facts.append(h("dt", null, s("version")), h("dd", null, about.version));
        }
        if (license) {
            facts.append(h("dt", null, s("license")), h("dd", null, license.href
                ? h("a", { href: t(license.href), rel: "noopener" }, license.name)
                : license.name));
        }
        const source = t(legalOptions?.source?.href);
        if (source) {
            facts.append(h("dt", null, s("source")), h("dd", null, h("a", { href: source, rel: "noopener" }, source.replace(/^https?:\/\//, ""))));
        }
        if (facts.childElementCount) {
            fragment.append(facts);
        }
        const links = [...(about.links ?? [])];
        fragment.append(h("p", { class: "msa-about__links" }, ...links.flatMap((link) => [
            h("a", { href: t(link.href), rel: "noopener" }, t(link.label)),
            " • ",
        ]), `${s("builtWith")} `, h("a", { href: MAPSIGHT_URL, rel: "noopener" }, "Mapsight")));
        return { title: s("aboutApp", { name }), body: fragment };
    };
    const openLegal = (kind) => {
        if (kind === "about") {
            const { title, body } = aboutBody();
            shell.dialog({ title, body });
            return;
        }
        const legal = legalOptions ?? {};
        const page = kind === "license" ? legal.license?.body : legal[kind];
        if (!page) {
            return;
        }
        if (typeof page === "object" &&
            "href" in page &&
            !(page instanceof Node)) {
            globalThis.location.assign(t(page.href));
            return;
        }
        shell.dialog({ title: s(kind), body: page, wide: true });
    };
    const onFooterClick = (event) => {
        const button = event.target.closest("[data-msa-legal]");
        if (button) {
            openLegal(button.dataset["msaLegal"]);
        }
    };
    markButton.addEventListener("click", () => openLegal("about"));
    langButton.addEventListener("click", () => lang.next());
    themeButton.addEventListener("click", () => theme.toggle());
    footer.addEventListener("click", onFooterClick);
    skip.addEventListener("click", () => queueMicrotask(() => main.focus()));
    const unsubscribeLang = lang.subscribe(() => {
        renderChrome();
        menubar.update(menus);
        compactMenu.update(compactSpec());
        renderActions();
        status.refresh();
        fitBar();
    });
    const unsubscribeTheme = theme.subscribe(renderChrome);
    renderChrome();
    renderActions();
    target.append(root);
    barObserver?.observe(bar);
    fitBar();
    // Web fonts change label widths after the first measurement.
    void document.fonts?.ready.then(() => fitBar());
    const shell = {
        root,
        main,
        toolbar,
        footerMeta,
        status,
        get language() {
            return lang.current;
        },
        get theme() {
            return theme.resolved;
        },
        t,
        setLanguage: (next) => lang.set(next),
        toggleTheme: () => theme.toggle(),
        setMenus(next) {
            menus = next;
            menubar.update(menus);
            compactMenu.close();
            fitBar();
        },
        setActions(next) {
            actions = next;
            renderActions();
            fitBar();
        },
        setAbout(next) {
            aboutOptions = next;
            renderChrome();
        },
        setLegal(next) {
            legalOptions = next;
            renderChrome();
        },
        closeMenus: () => menubar.close(),
        refresh: refreshActions,
        dialog: (spec) => openDialog(root, spec, lang.current, s("close")),
        openLegal,
        bindPanes(container) {
            const labels = () => ({
                expand: s("expandPane"),
                resize: s("resizePane"),
            });
            const panes = bindPanes(container, storageKey, { labels: labels() });
            // After the host's own listeners, so pane titles are already updated.
            const unsubscribe = lang.subscribe(() => queueMicrotask(() => panes.refresh(labels())));
            return {
                ...panes,
                destroy() {
                    unsubscribe();
                    panes.destroy();
                },
            };
        },
        onLanguageChange: (listener) => lang.subscribe(listener),
        onThemeChange: (listener) => theme.subscribe(listener),
        destroy() {
            unsubscribeLang();
            unsubscribeTheme();
            barObserver?.disconnect();
            menubar.destroy();
            compactMenu.destroy();
            moreMenu?.destroy();
            theme.destroy();
            footer.removeEventListener("click", onFooterClick);
            root.remove();
        },
    };
    return shell;
}
