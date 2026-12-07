export function resolveText(text, lang) {
    if (text === undefined) {
        return "";
    }
    if (typeof text === "string") {
        return text;
    }
    return text[lang] ?? text["en"] ?? Object.values(text)[0] ?? "";
}
export const SHELL_STRINGS = {
    en: {
        skipToContent: "Skip to content",
        about: "About",
        aboutApp: "About {name}",
        imprint: "Imprint",
        privacy: "Privacy",
        accessibility: "Accessibility",
        license: "License",
        source: "Source code",
        builtWith: "Built with",
        close: "Close",
        themeToDark: "Switch to dark theme",
        themeToLight: "Switch to light theme",
        languageLabel: "Language",
        collapsePane: "Collapse panel",
        expandPane: "Expand panel",
        resizePane: "Resize panel",
        version: "Version",
        dismiss: "Dismiss",
        more: "More",
        menu: "Menu",
    },
    de: {
        skipToContent: "Zum Inhalt springen",
        about: "Über",
        aboutApp: "Über {name}",
        imprint: "Impressum",
        privacy: "Datenschutz",
        accessibility: "Barrierefreiheit",
        license: "Lizenz",
        source: "Quellcode",
        builtWith: "Erstellt mit",
        close: "Schließen",
        themeToDark: "Zum dunklen Design wechseln",
        themeToLight: "Zum hellen Design wechseln",
        languageLabel: "Sprache",
        collapsePane: "Bereich einklappen",
        expandPane: "Bereich ausklappen",
        resizePane: "Bereichsgröße ändern",
        version: "Version",
        dismiss: "Ausblenden",
        more: "Mehr",
        menu: "Menü",
    },
};
/** Native language names, used for the language switch. */
export const LANGUAGE_NAMES = {
    de: "Deutsch",
    en: "English",
    fr: "Français",
    nl: "Nederlands",
    pl: "Polski",
};
export function shellString(key, lang, overrides, vars) {
    const raw = overrides?.[lang]?.[key] ??
        SHELL_STRINGS[lang]?.[key] ??
        SHELL_STRINGS["en"][key];
    if (!vars) {
        return raw;
    }
    return raw.replace(/\{(\w+)\}/g, (match, name) => vars[name] ?? match);
}
