import { h } from "./dom.js";
import { icon } from "./icons.js";
const read = (value, fallback) => value === undefined
    ? fallback
    : typeof value === "function"
        ? value()
        : value;
const ITEM_SELECTOR = '[role="menuitem"],[role="menuitemcheckbox"],[role="menuitemradio"]';
let menuCounter = 0;
/**
 * WAI-ARIA menu button behaviour for `.msa-menu` wrappers inside `container`.
 * Works on server-rendered markup as well as on menus built from specs: each
 * wrapper holds one `.msa-menu__trigger` and one `.msa-menu__pop`.
 */
export function bindMenus(container, options = {}) {
    let open = null;
    const parts = (menu) => ({
        trigger: menu.querySelector(".msa-menu__trigger"),
        pop: menu.querySelector(".msa-menu__pop"),
    });
    const menus = () => Array.from(container.querySelectorAll(".msa-menu"));
    const items = (pop) => Array.from(pop.querySelectorAll(ITEM_SELECTOR)).filter((item) => item.getAttribute("aria-disabled") !== "true");
    const close = (focusTrigger = false) => {
        if (!open) {
            return;
        }
        const { trigger, pop } = parts(open);
        pop.hidden = true;
        pop.classList.remove("msa-menu__pop--end");
        trigger.setAttribute("aria-expanded", "false");
        open = null;
        if (focusTrigger) {
            trigger.focus();
        }
    };
    const openMenu = (menu, focus) => {
        if (open && open !== menu) {
            close();
        }
        options.beforeOpen?.(menu);
        const { trigger, pop } = parts(menu);
        pop.hidden = false;
        trigger.setAttribute("aria-expanded", "true");
        open = menu;
        const rect = pop.getBoundingClientRect();
        if (rect.right > (globalThis.innerWidth || rect.right) - 8) {
            pop.classList.add("msa-menu__pop--end");
        }
        const list = items(pop);
        if (focus === "first") {
            list[0]?.focus();
        }
        else if (focus === "last") {
            list.at(-1)?.focus();
        }
    };
    const neighbour = (menu, step) => {
        const all = menus();
        const index = all.indexOf(menu);
        return all[(index + step + all.length) % all.length];
    };
    const onClick = (event) => {
        const target = event.target;
        const trigger = target.closest(".msa-menu__trigger");
        if (trigger && container.contains(trigger)) {
            const menu = trigger.closest(".msa-menu");
            if (open === menu) {
                close();
            }
            else {
                openMenu(menu, event.detail === 0 ? "first" : "none");
            }
            return;
        }
        const item = target.closest(ITEM_SELECTOR);
        if (item && open?.contains(item)) {
            if (item.getAttribute("aria-disabled") === "true") {
                return;
            }
            close(true);
            item.dispatchEvent(new CustomEvent("msa:select", { bubbles: true }));
        }
    };
    const onDocumentPointer = (event) => {
        if (open && !open.contains(event.target)) {
            close();
        }
    };
    const onPointerOver = (event) => {
        if (!open || event.pointerType === "touch") {
            return;
        }
        const trigger = event.target.closest(".msa-menu__trigger");
        const menu = trigger?.closest(".msa-menu");
        if (menu && menu !== open && container.contains(menu)) {
            openMenu(menu, "none");
            trigger.focus();
        }
    };
    const onKeyDown = (event) => {
        const target = event.target;
        const trigger = target.closest(".msa-menu__trigger");
        if (trigger && container.contains(trigger)) {
            const menu = trigger.closest(".msa-menu");
            if (event.key === "ArrowDown") {
                event.preventDefault();
                openMenu(menu, "first");
            }
            else if (event.key === "ArrowUp") {
                event.preventDefault();
                openMenu(menu, "last");
            }
            else if (event.key === "Escape" && open) {
                close(true);
            }
            return;
        }
        if (!open || !open.contains(target)) {
            return;
        }
        const list = items(parts(open).pop);
        const index = list.indexOf(target);
        switch (event.key) {
            case "ArrowDown":
                event.preventDefault();
                list[(index + 1) % list.length]?.focus();
                break;
            case "ArrowUp":
                event.preventDefault();
                list[(index - 1 + list.length) % list.length]?.focus();
                break;
            case "Home":
                event.preventDefault();
                list[0]?.focus();
                break;
            case "End":
                event.preventDefault();
                list.at(-1)?.focus();
                break;
            case "Escape":
                event.preventDefault();
                close(true);
                break;
            case "Tab":
                close();
                break;
            case "ArrowLeft":
            case "ArrowRight": {
                event.preventDefault();
                const next = neighbour(open, event.key === "ArrowRight" ? 1 : -1);
                parts(next).trigger.focus();
                openMenu(next, "first");
                break;
            }
            case "Enter":
            case " ":
                event.preventDefault();
                target.click();
                break;
            default:
                if (event.key.length === 1 && /\S/.test(event.key)) {
                    const key = event.key.toLowerCase();
                    const start = index + 1;
                    const match = [
                        ...list.slice(start),
                        ...list.slice(0, start),
                    ].find((item) => item.textContent?.trim().toLowerCase().startsWith(key));
                    match?.focus();
                }
        }
    };
    container.addEventListener("click", onClick);
    container.addEventListener("keydown", onKeyDown);
    container.addEventListener("pointerover", onPointerOver);
    document.addEventListener("pointerdown", onDocumentPointer, true);
    document.addEventListener("focusin", onDocumentPointer);
    return {
        close: () => close(),
        destroy() {
            close();
            container.removeEventListener("click", onClick);
            container.removeEventListener("keydown", onKeyDown);
            container.removeEventListener("pointerover", onPointerOver);
            document.removeEventListener("pointerdown", onDocumentPointer, true);
            document.removeEventListener("focusin", onDocumentPointer);
        },
    };
}
function renderItems(pop, spec, t, handlers) {
    pop.replaceChildren();
    handlers.clear();
    for (const item of read(spec.items, [])) {
        if (item.type === "separator") {
            pop.append(h("div", { role: "separator", class: "msa-menu__sep" }));
            continue;
        }
        if (item.type === "group") {
            pop.append(h("div", { class: "msa-menu__group", role: "presentation" }, t(item.label)));
            continue;
        }
        const checked = item.checked === undefined ? undefined : read(item.checked, false);
        const disabled = read(item.disabled, false);
        const el = h("button", {
            type: "button",
            class: "msa-menu__item",
            role: checked === undefined
                ? "menuitem"
                : item.radio
                    ? "menuitemradio"
                    : "menuitemcheckbox",
            "aria-checked": checked === undefined ? undefined : String(checked),
            "aria-disabled": disabled ? "true" : undefined,
            tabindex: "-1",
            "data-msa-item": item.id,
        }, h("span", { class: "msa-menu__check", "aria-hidden": "true" }, checked ? (item.radio ? "●" : "✓") : ""), item.icon ? icon(item.icon) : null, h("span", { class: "msa-menu__label" }, t(item.label)), item.hint
            ? h("span", { class: "msa-menu__hint" }, t(item.hint))
            : null);
        if (item.onSelect) {
            handlers.set(el, item.onSelect);
        }
        pop.append(el);
    }
}
/** Builds a menubar from specs and binds the menu button behaviour. */
export function createMenuBar(specs, t, label, options = {}) {
    const landmark = options.landmark ?? true;
    const triggerClass = options.triggerClass ?? "msa-btn--quiet";
    const element = landmark
        ? h("nav", { class: "msa-menubar", "aria-label": label })
        : h("div", { class: "msa-menubar msa-menubar--inline" });
    const handlers = new Map();
    let current = specs;
    const byMenu = new WeakMap();
    const render = () => {
        element.replaceChildren();
        for (const spec of current) {
            const id = `msa-menu-${++menuCounter}`;
            const trigger = h("button", {
                type: "button",
                class: `msa-menu__trigger msa-btn ${triggerClass}${spec.iconOnly ? " msa-btn--icon" : ""}`,
                "aria-haspopup": "menu",
                "aria-expanded": "false",
                "aria-controls": id,
                "aria-label": spec.iconOnly ? t(spec.label) : undefined,
                title: spec.iconOnly ? t(spec.label) : undefined,
                "data-msa-menu": spec.id,
            }, spec.icon ? icon(spec.icon) : null, spec.iconOnly ? null : h("span", null, t(spec.label)), spec.iconOnly
                ? null
                : icon("chevronDown", "msa-icon msa-menu__caret"));
            const pop = h("div", {
                class: "msa-menu__pop",
                role: "menu",
                id,
                "aria-label": t(spec.label),
                hidden: true,
            });
            const menu = h("div", { class: "msa-menu" }, trigger, pop);
            byMenu.set(menu, spec);
            element.append(menu);
        }
    };
    const behaviour = bindMenus(element, {
        beforeOpen(menu) {
            const spec = byMenu.get(menu);
            if (spec) {
                renderItems(menu.querySelector(".msa-menu__pop"), spec, t, handlers);
            }
        },
    });
    const onSelect = (event) => {
        handlers.get(event.target)?.();
    };
    element.addEventListener("msa:select", onSelect);
    render();
    return {
        element,
        update(specs) {
            behaviour.close();
            current = specs;
            render();
        },
        close: () => behaviour.close(),
        destroy() {
            element.removeEventListener("msa:select", onSelect);
            behaviour.destroy();
        },
    };
}
/**
 * A single menu button outside the menubar, e.g. a split button's dropdown or
 * a toolbar overflow menu. No landmark; same keyboard behaviour.
 */
export function createMenuButton(spec, t, options = {}) {
    const bar = createMenuBar([spec], t, "", { ...options, landmark: false });
    return {
        element: bar.element,
        update: (next) => bar.update([next]),
        close: () => bar.close(),
        destroy: () => bar.destroy(),
    };
}
