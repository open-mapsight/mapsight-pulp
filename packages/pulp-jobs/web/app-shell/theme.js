import { readPreference, writePreference } from "./storage.js";
/**
 * Light/dark handling shared by all shells on a page. An explicit choice sets
 * `data-theme` on the root element (and is stored); "system" removes it so CSS
 * follows `prefers-color-scheme`, matching the Mapsight brand token contract.
 */
export function createThemeController(storageKey, root = document.documentElement) {
    const media = globalThis.matchMedia?.("(prefers-color-scheme: dark)");
    const stored = readPreference(storageKey);
    let preference = stored === "light" || stored === "dark" ? stored : "system";
    const listeners = new Set();
    const systemTheme = () => media?.matches ? "dark" : "light";
    const resolve = () => preference === "system" ? systemTheme() : preference;
    let resolved = resolve();
    const apply = () => {
        if (preference === "system") {
            delete root.dataset["theme"];
        }
        else {
            root.dataset["theme"] = preference;
        }
        const next = resolve();
        const changed = next !== resolved;
        resolved = next;
        root.dataset["resolvedTheme"] = resolved;
        if (changed) {
            for (const listener of listeners) {
                listener(resolved);
            }
        }
    };
    const onSystemChange = () => {
        if (preference === "system") {
            apply();
        }
    };
    media?.addEventListener?.("change", onSystemChange);
    apply();
    return {
        get preference() {
            return preference;
        },
        get resolved() {
            return resolved;
        },
        set(next) {
            preference = next;
            writePreference(storageKey, next === "system" ? null : next);
            apply();
        },
        toggle() {
            this.set(resolved === "dark" ? "light" : "dark");
        },
        subscribe(listener) {
            listeners.add(listener);
            return () => listeners.delete(listener);
        },
        destroy() {
            media?.removeEventListener?.("change", onSystemChange);
            listeners.clear();
        },
    };
}
