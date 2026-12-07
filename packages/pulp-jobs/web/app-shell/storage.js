/**
 * localStorage wrapper that never throws: private windows, blocked storage and
 * sandboxed frames simply lose the preference.
 */
export function readPreference(key) {
    try {
        return window.localStorage?.getItem(key) ?? null;
    }
    catch {
        return null;
    }
}
export function writePreference(key, value) {
    try {
        if (value === null) {
            window.localStorage?.removeItem(key);
        }
        else {
            window.localStorage?.setItem(key, value);
        }
    }
    catch {
        // Preference is not persisted; the in-memory state still applies.
    }
}
