import { readPreference, writePreference } from "./storage.js";
/**
 * Picks the start language from `?lang=`, then the stored choice, then the
 * browser languages, then the default, and mirrors it to `<html lang>`.
 */
export function createLanguageController(available, defaultLanguage, storageKey, root = document.documentElement) {
    if (available.length === 0) {
        throw new Error("createLanguageController: no languages");
    }
    const supported = (lang) => {
        if (!lang) {
            return null;
        }
        const base = lang.toLowerCase().split("-")[0];
        return available.includes(base) ? base : null;
    };
    const fromUrl = (() => {
        try {
            return new URL(globalThis.location?.href ?? "").searchParams.get("lang");
        }
        catch {
            return null;
        }
    })();
    const fromBrowser = (globalThis.navigator?.languages ?? [])
        .map((lang) => supported(lang))
        .find((lang) => lang !== null);
    let current = supported(fromUrl) ??
        supported(readPreference(storageKey)) ??
        fromBrowser ??
        supported(defaultLanguage) ??
        available[0];
    const listeners = new Set();
    root.lang = current;
    return {
        get current() {
            return current;
        },
        available,
        set(lang) {
            const next = supported(lang);
            if (!next || next === current) {
                return;
            }
            current = next;
            root.lang = current;
            writePreference(storageKey, current);
            for (const listener of listeners) {
                listener(current);
            }
        },
        next() {
            const index = available.indexOf(current);
            this.set(available[(index + 1) % available.length]);
        },
        subscribe(listener) {
            listeners.add(listener);
            return () => listeners.delete(listener);
        },
    };
}
