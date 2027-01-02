import { h } from "./dom.js";
import { icon } from "./icons.js";
import { resolveText } from "./text.js";
export function renderContent(content, lang) {
    const value = typeof content === "function" ? content(lang) : content;
    // Nodes are inserted as given (not copied) so interactive content keeps its
    // listeners; a closed dialog releases them for the next open.
    if (value instanceof Node) {
        return value;
    }
    const fragment = document.createDocumentFragment();
    for (const paragraph of resolveText(value, lang).split(/\n{2,}/)) {
        if (paragraph.trim()) {
            fragment.append(h("p", null, paragraph.trim()));
        }
    }
    return fragment;
}
let dialogCounter = 0;
/**
 * Opens a modal on top of the shell using the native `<dialog>` element
 * (focus containment, Escape, top layer). The element is removed on close.
 */
export function openDialog(host, spec, lang, closeLabel) {
    const titleId = `msa-dialog-title-${++dialogCounter}`;
    const dialog = h("dialog", {
        class: `msa-dialog${spec.wide ? " msa-dialog--wide" : ""}`,
        "aria-labelledby": titleId,
    });
    const closeButton = h("button", {
        type: "button",
        class: "msa-btn msa-btn--quiet msa-btn--icon",
        "aria-label": closeLabel,
        title: closeLabel,
    }, icon("close"));
    let closed = false;
    const close = () => {
        if (closed) {
            return;
        }
        closed = true;
        if (dialog.open && typeof dialog.close === "function") {
            dialog.close();
        }
        dialog.remove();
        spec.onClose?.();
    };
    const footer = spec.actions?.length
        ? h("div", { class: "msa-dialog__actions" }, spec.actions.map((action) => {
            const button = h("button", {
                type: "button",
                class: `msa-btn${action.primary ? " msa-btn--primary" : ""}`,
                autofocus: action.autofocus,
            }, resolveText(action.label, lang));
            button.addEventListener("click", () => {
                if (action.onSelect?.() !== false) {
                    close();
                }
            });
            return button;
        }))
        : null;
    dialog.append(h("div", { class: "msa-dialog__head" }, h("h2", { class: "msa-dialog__title", id: titleId }, resolveText(spec.title, lang)), closeButton), h("div", { class: "msa-dialog__body" }, renderContent(spec.body, lang)));
    if (footer) {
        dialog.append(footer);
    }
    closeButton.addEventListener("click", close);
    dialog.addEventListener("close", close);
    dialog.addEventListener("click", (event) => {
        // Backdrop clicks land on the dialog element itself.
        if (event.target === dialog) {
            close();
        }
    });
    host.append(dialog);
    if (typeof dialog.showModal === "function") {
        dialog.showModal();
    }
    else {
        dialog.setAttribute("open", "");
    }
    return { element: dialog, close };
}
