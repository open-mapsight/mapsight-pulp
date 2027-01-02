import { h } from "./dom.js";
import { icon } from "./icons.js";
import { resolveText } from "./text.js";
/**
 * One-line status under the bar: loading progress, results and errors in one
 * place instead of banners. Errors are announced assertively.
 */
export function createStatus(progressBar, lang, dismissLabel) {
    const text = h("span", { class: "msa-status__text" });
    const actionSlot = h("span", { class: "msa-status__actions" });
    const element = h("div", {
        class: "msa-status",
        role: "status",
        "aria-live": "polite",
        hidden: true,
    }, h("span", { class: "msa-status__dot", "aria-hidden": "true" }), text, actionSlot);
    const fill = progressBar.firstElementChild;
    let current = null;
    let timer;
    const render = () => {
        if (!current) {
            element.hidden = true;
            progressBar.hidden = true;
            delete element.dataset["tone"];
            return;
        }
        const tone = current.tone ?? "info";
        element.hidden = false;
        element.dataset["tone"] = tone;
        element.setAttribute("role", tone === "error" ? "alert" : "status");
        text.textContent = resolveText(current.text, lang());
        actionSlot.replaceChildren();
        if (current.action) {
            const { onSelect, label } = current.action;
            const button = h("button", {
                type: "button",
                class: "msa-btn msa-btn--quiet msa-btn--small",
            }, resolveText(label, lang()));
            button.addEventListener("click", onSelect);
            actionSlot.append(button);
        }
        if (current.dismissible ?? (tone === "warn" || tone === "error")) {
            const button = h("button", {
                type: "button",
                class: "msa-btn msa-btn--quiet msa-btn--icon msa-btn--small",
                "aria-label": dismissLabel(),
                title: dismissLabel(),
            }, icon("close"));
            button.addEventListener("click", () => controller.clear());
            actionSlot.append(button);
        }
        const progress = current.progress;
        if (progress === undefined) {
            progressBar.hidden = true;
        }
        else {
            progressBar.hidden = false;
            progressBar.toggleAttribute("data-indeterminate", progress === null);
            fill.style.setProperty("--msa-progress", String(Math.max(0, Math.min(1, progress ?? 0))));
        }
    };
    const controller = {
        element,
        show(spec) {
            clearTimeout(timer);
            current = spec;
            render();
            if (spec.timeout) {
                timer = setTimeout(() => {
                    if (current === spec) {
                        controller.clear();
                    }
                }, spec.timeout);
            }
        },
        clear() {
            clearTimeout(timer);
            current = null;
            render();
        },
        refresh: render,
    };
    return controller;
}
