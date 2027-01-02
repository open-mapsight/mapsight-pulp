import { h } from "./dom.js";
import { icon } from "./icons.js";
import { readPreference, writePreference } from "./storage.js";
const DEFAULT_LABELS = {
    expand: "Expand panel",
    resize: "Resize panel",
};
const DEFAULTS = {
    x: { min: 220, max: 560, size: 320 },
    y: { min: 120, max: 640, size: 280 },
};
const RAIL_ICONS = {
    start: "panelStartOpen",
    end: "panelEndOpen",
    top: "chevronDown",
    bottom: "panelBottomOpen",
};
const EDITABLE = 'input, textarea, select, [contenteditable]:not([contenteditable="false"])';
const num = (value, fallback) => {
    const parsed = Number(value);
    return Number.isFinite(parsed) && parsed > 0 ? parsed : fallback;
};
const sideOf = (value) => value === "end" || value === "top" || value === "bottom" ? value : "start";
function collapseOf(pane, axis) {
    const value = pane.dataset["msaPaneCollapse"];
    if (value === "hide" || value === "rail") {
        return value;
    }
    if (axis === "x") {
        return "rail";
    }
    return value === "head" ||
        pane.querySelector(":scope > .msa-pane__head") !== null
        ? "head"
        : "hide";
}
/**
 * Collapsible, resizable panes. Markup contract:
 *
 * - `<aside class="msa-pane" data-msa-pane="start|end|top|bottom"
 *   data-msa-pane-id="list">` with optional `data-msa-pane-min|max|size` (px),
 *   `data-msa-pane-collapse="rail|head|hide"`, `data-msa-pane-key="["` and
 *   `data-msa-pane-label`. Start/end panes resize their width; top/bottom
 *   panes (inside a column such as `.msa-stage`) resize their height.
 * - `<div class="msa-splitter" data-msa-splitter="list">` between pane and
 *   stage. Role, orientation, focusability and value attributes are set here.
 * - Any `<button data-msa-pane-toggle="list">` toggles the pane.
 *
 * Collapsed start/end panes keep a rail with an expand button (rendered here
 * unless the pane already has a `.msa-pane__rail` child); top/bottom panes
 * with a `.msa-pane__head` keep that head. Sizes and collapsed state persist
 * per pane id under `storageKey`.
 */
export function bindPanes(container, storageKey, options = {}) {
    let labels = { ...DEFAULT_LABELS, ...options.labels };
    const panes = new Map();
    const namedSplitters = new WeakSet();
    const splitters = (id) => container.querySelectorAll(`[data-msa-splitter="${CSS.escape(id)}"]`);
    const toggles = (id) => document.querySelectorAll(`[data-msa-pane-toggle="${CSS.escape(id)}"]`);
    const isCollapsed = (state) => state.pane.hasAttribute("data-collapsed");
    const paneLabel = (state) => state.pane.dataset["msaPaneLabel"] ??
        state.pane.querySelector(".msa-pane__title")?.textContent?.trim() ??
        state.pane.getAttribute("aria-label") ??
        state.id;
    const emit = (state) => {
        container.dispatchEvent(new CustomEvent("msa:panechange", {
            bubbles: true,
            detail: {
                id: state.id,
                collapsed: isCollapsed(state),
                size: state.size,
            },
        }));
    };
    function describe(state) {
        const label = paneLabel(state);
        const hint = state.key ? ` (${state.key})` : "";
        if (state.rail && state.generatedRail) {
            state.rail.replaceChildren(icon(RAIL_ICONS[state.side]), h("span", { class: "msa-pane__rail-label" }, label));
            state.rail.setAttribute("aria-label", `${labels.expand}: ${label}`);
            state.rail.title = `${labels.expand}: ${label}${hint}`;
        }
        for (const splitter of splitters(state.id)) {
            if (!splitter.hasAttribute("aria-label") ||
                namedSplitters.has(splitter)) {
                namedSplitters.add(splitter);
                splitter.setAttribute("aria-label", `${labels.resize}: ${label}`);
            }
        }
    }
    function setSize(state, size, persist = true) {
        const clamped = Math.round(Math.min(state.max, Math.max(state.min, size)));
        state.size = clamped;
        state.pane.style.setProperty("--msa-pane-size", `${clamped}px`);
        for (const splitter of splitters(state.id)) {
            splitter.setAttribute("aria-valuemin", String(state.min));
            splitter.setAttribute("aria-valuemax", String(state.max));
        }
        reportSize(state, clamped);
        if (persist) {
            writePreference(`${storageKey}:pane:${state.id}:size`, String(clamped));
        }
    }
    /** `aria-valuenow` follows the drawn size, which flex may shrink. */
    function reportSize(state, size) {
        for (const splitter of splitters(state.id)) {
            splitter.setAttribute("aria-valuenow", String(Math.round(size)));
        }
    }
    const observer = typeof ResizeObserver === "function"
        ? new ResizeObserver((entries) => {
            for (const entry of entries) {
                const state = Array.from(panes.values()).find((candidate) => candidate.pane === entry.target);
                if (state && !isCollapsed(state)) {
                    const box = entry.borderBoxSize?.[0];
                    const size = box
                        ? state.axis === "x"
                            ? box.inlineSize
                            : box.blockSize
                        : state.axis === "x"
                            ? entry.contentRect.width
                            : entry.contentRect.height;
                    if (size > 0) {
                        reportSize(state, size);
                    }
                }
            }
        })
        : null;
    function syncToggles(state) {
        const collapsed = isCollapsed(state);
        for (const toggle of toggles(state.id)) {
            toggle.setAttribute("aria-expanded", String(!collapsed));
            if (state.pane.id) {
                toggle.setAttribute("aria-controls", state.pane.id);
            }
            if (state.key) {
                toggle.setAttribute("aria-keyshortcuts", state.key);
            }
        }
        for (const splitter of splitters(state.id)) {
            splitter.hidden = collapsed;
        }
    }
    function setCollapsed(id, collapsed, persist = true) {
        const state = panes.get(id);
        if (!state || isCollapsed(state) === collapsed) {
            return;
        }
        const active = document.activeElement;
        // Focus on the pane or its splitter (Enter collapses from there).
        const hadFocus = active instanceof HTMLElement &&
            (state.pane.contains(active) ||
                Array.from(splitters(id)).includes(active));
        state.pane.toggleAttribute("data-collapsed", collapsed);
        syncToggles(state);
        if (persist) {
            writePreference(`${storageKey}:pane:${id}:collapsed`, collapsed ? "1" : "0");
        }
        // Keep keyboard focus on something visible: the rail, head toggle or an
        // outside toggle after collapsing; the pane's own toggle (or splitter)
        // after expanding from the rail.
        if (hadFocus) {
            const outside = Array.from(toggles(id)).find((toggle) => !state.pane.contains(toggle));
            const target = collapsed
                ? (state.rail ??
                    state.pane.querySelector(".msa-pane__head [data-msa-pane-toggle]") ??
                    outside)
                : (state.pane.querySelector("[data-msa-pane-toggle]:not(.msa-pane__rail)") ?? splitters(id)[0]);
            target?.focus();
        }
        emit(state);
    }
    for (const pane of container.querySelectorAll("[data-msa-pane]")) {
        const id = pane.dataset["msaPaneId"] ?? pane.dataset["msaPane"];
        const side = sideOf(pane.dataset["msaPane"]);
        const axis = side === "start" || side === "end" ? "x" : "y";
        const defaults = DEFAULTS[axis];
        const collapse = collapseOf(pane, axis);
        pane.dataset["msaPaneCollapse"] = collapse;
        let rail = pane.querySelector(":scope > .msa-pane__rail");
        let generatedRail = false;
        if (!rail && collapse === "rail") {
            rail = h("button", {
                type: "button",
                class: "msa-pane__rail",
                "data-msa-pane-toggle": id,
            });
            pane.prepend(rail);
            generatedRail = true;
        }
        const state = {
            id,
            pane,
            side,
            axis,
            collapse,
            min: num(pane.dataset["msaPaneMin"], defaults.min),
            max: num(pane.dataset["msaPaneMax"], defaults.max),
            initial: num(pane.dataset["msaPaneSize"], defaults.size),
            size: 0,
            key: pane.dataset["msaPaneKey"] || null,
            rail,
            generatedRail,
        };
        panes.set(id, state);
        for (const splitter of splitters(id)) {
            splitter.setAttribute("role", "separator");
            splitter.setAttribute("aria-orientation", axis === "x" ? "vertical" : "horizontal");
            if (!splitter.hasAttribute("tabindex")) {
                splitter.tabIndex = 0;
            }
            if (pane.id) {
                splitter.setAttribute("aria-controls", pane.id);
            }
        }
        const stored = Number(readPreference(`${storageKey}:pane:${id}:size`));
        setSize(state, Number.isFinite(stored) && stored > 0 ? stored : state.initial, false);
        describe(state);
        const collapsed = readPreference(`${storageKey}:pane:${id}:collapsed`);
        if (collapsed === "1") {
            state.pane.setAttribute("data-collapsed", "");
        }
        syncToggles(state);
    }
    const stateFor = (target, selector) => {
        const element = target instanceof Element
            ? target.closest(selector)
            : null;
        const id = element?.dataset["msaPaneToggle"] ??
            element?.dataset["msaSplitter"];
        const state = id === undefined ? undefined : panes.get(id);
        return state && element ? { element, state } : null;
    };
    const onClick = (event) => {
        const hit = stateFor(event.target, "[data-msa-pane-toggle]");
        if (hit) {
            setCollapsed(hit.state.id, !isCollapsed(hit.state));
        }
    };
    const onDoubleClick = (event) => {
        const hit = stateFor(event.target, "[data-msa-splitter]");
        if (hit) {
            setSize(hit.state, hit.state.initial);
            emit(hit.state);
        }
    };
    const onPointerDown = (event) => {
        const hit = stateFor(event.target, "[data-msa-splitter]");
        if (!hit || event.button !== 0) {
            return;
        }
        event.preventDefault();
        const { element: splitter, state } = hit;
        const horizontal = state.axis === "x";
        const rect = state.pane.getBoundingClientRect();
        const startPos = horizontal ? event.clientX : event.clientY;
        const startSize = horizontal ? rect.width : rect.height;
        const rtl = horizontal && getComputedStyle(container).direction === "rtl";
        const sign = (state.side === "start" || state.side === "top" ? 1 : -1) *
            (rtl ? -1 : 1);
        splitter.setPointerCapture?.(event.pointerId);
        const root = document.documentElement;
        root.classList.add("msa-resizing");
        root.classList.toggle("msa-resizing--rows", !horizontal);
        const onMove = (move) => {
            const pos = horizontal ? move.clientX : move.clientY;
            setSize(state, startSize + (pos - startPos) * sign, false);
        };
        const onUp = () => {
            splitter.removeEventListener("pointermove", onMove);
            root.classList.remove("msa-resizing", "msa-resizing--rows");
            setSize(state, state.size);
            emit(state);
        };
        splitter.addEventListener("pointermove", onMove);
        splitter.addEventListener("pointerup", onUp, { once: true });
        splitter.addEventListener("pointercancel", onUp, { once: true });
    };
    const onSplitterKey = (event) => {
        const hit = stateFor(event.target, "[data-msa-splitter]");
        if (!hit) {
            return;
        }
        const { state } = hit;
        const grow = {
            start: "ArrowRight",
            end: "ArrowLeft",
            top: "ArrowDown",
            bottom: "ArrowUp",
        }[state.side];
        const shrink = {
            start: "ArrowLeft",
            end: "ArrowRight",
            top: "ArrowUp",
            bottom: "ArrowDown",
        }[state.side];
        const step = event.shiftKey ? 64 : 16;
        const next = event.key === grow
            ? state.size + step
            : event.key === shrink
                ? state.size - step
                : event.key === "Home"
                    ? state.min
                    : event.key === "End"
                        ? state.max
                        : null;
        if (next !== null) {
            event.preventDefault();
            setSize(state, next);
            emit(state);
        }
        else if (event.key === "Enter") {
            event.preventDefault();
            setCollapsed(state.id, true);
        }
    };
    // Single-key pane shortcuts (`data-msa-pane-key`), ignored while typing,
    // with modifiers, or once another handler took the key.
    const onShortcut = (event) => {
        if (event.defaultPrevented ||
            event.ctrlKey ||
            event.metaKey ||
            event.altKey ||
            event.isComposing) {
            return;
        }
        const target = event.target instanceof Element ? event.target : null;
        if (target?.closest(EDITABLE) || target?.closest("dialog[open]")) {
            return;
        }
        for (const state of panes.values()) {
            if (state.key && event.key === state.key) {
                event.preventDefault();
                setCollapsed(state.id, !isCollapsed(state));
                return;
            }
        }
    };
    for (const state of panes.values()) {
        observer?.observe(state.pane);
    }
    document.addEventListener("click", onClick);
    document.addEventListener("keydown", onShortcut);
    container.addEventListener("dblclick", onDoubleClick);
    container.addEventListener("pointerdown", onPointerDown);
    container.addEventListener("keydown", onSplitterKey);
    return {
        toggle(id, collapsed) {
            const state = panes.get(id);
            if (state) {
                setCollapsed(id, collapsed ?? !isCollapsed(state));
            }
        },
        isCollapsed: (id) => {
            const state = panes.get(id);
            return state ? isCollapsed(state) : false;
        },
        setSize(id, size) {
            const state = panes.get(id);
            if (state) {
                setSize(state, size);
                emit(state);
            }
        },
        refresh(next) {
            if (next) {
                labels = { ...labels, ...next };
            }
            for (const state of panes.values()) {
                describe(state);
                syncToggles(state);
            }
        },
        destroy() {
            observer?.disconnect();
            document.removeEventListener("click", onClick);
            document.removeEventListener("keydown", onShortcut);
            container.removeEventListener("dblclick", onDoubleClick);
            container.removeEventListener("pointerdown", onPointerDown);
            container.removeEventListener("keydown", onSplitterKey);
            for (const state of panes.values()) {
                if (state.generatedRail) {
                    state.rail?.remove();
                }
            }
        },
    };
}
