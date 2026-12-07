import { svgIcon } from "./dom.js";
/**
 * Stroke icons on a 24 px grid, drawn for this package. Colour and stroke
 * width come from CSS (`.msa-icon`), so they follow theme and state.
 */
export const ICONS = {
    chevronDown: ["M6 9l6 6 6-6"],
    chevronStart: ["M15 6l-6 6 6 6"],
    close: ["M6 6l12 12", "M18 6L6 18"],
    sun: [
        "M12 8a4 4 0 1 0 0 8a4 4 0 1 0 0-8z",
        "M12 2v2",
        "M12 20v2",
        "M4.9 4.9l1.4 1.4",
        "M17.7 17.7l1.4 1.4",
        "M2 12h2",
        "M20 12h2",
        "M4.9 19.1l1.4-1.4",
        "M17.7 6.3l1.4-1.4",
    ],
    moon: ["M20 14.5A8 8 0 0 1 9.5 4a8 8 0 1 0 10.5 10.5z"],
    panelStart: ["M4 4h16v16H4z", "M9 4v16", "M15 10l-2 2 2 2"],
    panelEnd: ["M4 4h16v16H4z", "M15 4v16", "M9 10l2 2-2 2"],
    panelStartOpen: ["M4 4h16v16H4z", "M9 4v16", "M13 10l2 2-2 2"],
    panelEndOpen: ["M4 4h16v16H4z", "M15 4v16", "M11 10l-2 2 2 2"],
    panelBottom: ["M4 4h16v16H4z", "M4 15h16", "M10 8l2 2 2-2"],
    panelBottomOpen: ["M4 4h16v16H4z", "M4 15h16", "M10 10l2-2 2 2"],
    info: ["M12 3a9 9 0 1 0 0 18a9 9 0 1 0 0-18z", "M12 11v5", "M12 8h.01"],
    download: ["M12 4v11", "M7 10l5 5 5-5", "M5 20h14"],
    print: ["M7 9V3h10v6", "M7 17H4V9h16v8h-3", "M7 13h10v8H7z"],
    upload: ["M12 15V4", "M7 9l5-5 5 5", "M5 20h14"],
    open: ["M3 7V5h7l2 2h9v12H3z", "M3 10h18"],
    external: ["M14 4h6v6", "M20 4l-9 9", "M18 14v6H4V6h6"],
    more: ["M5 12h.01", "M12 12h.01", "M19 12h.01"],
    menu: ["M4 7h16", "M4 12h16", "M4 17h16"],
    search: [
        "M10.5 4a6.5 6.5 0 1 0 0 13a6.5 6.5 0 1 0 0-13z",
        "M20 20l-4.8-4.8",
    ],
    layers: ["M12 3l9 5-9 5-9-5z", "M3 13l9 5 9-5"],
    fit: ["M4 9V4h5", "M15 4h5v5", "M20 15v5h-5", "M9 20H4v-5"],
    help: [
        "M12 3a9 9 0 1 0 0 18a9 9 0 1 0 0-18z",
        "M9.5 9.5a2.5 2.5 0 1 1 3.5 2.3c-.6.3-1 .9-1 1.6v.6",
        "M12 17h.01",
    ],
    play: ["M7 4l13 8-13 8z"],
    pause: ["M8 5v14", "M16 5v14"],
    refresh: ["M20 12a8 8 0 1 1-2.3-5.7", "M20 4v5h-5"],
    globe: [
        "M12 3a9 9 0 1 0 0 18a9 9 0 1 0 0-18z",
        "M3 12h18",
        "M12 3c2.5 2.6 3.8 5.6 3.8 9s-1.3 6.4-3.8 9c-2.5-2.6-3.8-5.6-3.8-9S9.5 5.6 12 3z",
    ],
    undo: ["M9 14L4 9l5-5", "M4 9h10.5a5.5 5.5 0 0 1 0 11H11"],
    redo: ["M15 14l5-5-5-5", "M20 9H9.5a5.5 5.5 0 0 0 0 11H13"],
    list: [
        "M9 6h11",
        "M9 12h11",
        "M9 18h11",
        "M4 6h.01",
        "M4 12h.01",
        "M4 18h.01",
    ],
    map: ["M3 6l6-2 6 2 6-2v14l-6 2-6-2-6 2z", "M9 4v14", "M15 6v14"],
    filter: ["M4 5h16l-6 7v6l-4 2v-8z"],
    keyboard: [
        "M3 6h18v12H3z",
        "M7 10h.01",
        "M11 10h.01",
        "M15 10h.01",
        "M8 14h8",
    ],
};
export function icon(name, className) {
    return svgIcon(ICONS[name], className);
}
