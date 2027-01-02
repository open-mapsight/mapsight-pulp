/**
 * Minimal element factory. Never writes `style` attributes or HTML strings, so
 * pages with a strict Content Security Policy work unchanged.
 */
export function h(tag, attrs, ...children) {
    const el = document.createElement(tag);
    if (attrs) {
        for (const [name, value] of Object.entries(attrs)) {
            if (value === undefined || value === null || value === false) {
                continue;
            }
            if (name === "style") {
                throw new Error("h(): style attributes are not CSP-safe");
            }
            el.setAttribute(name, value === true ? "" : String(value));
        }
    }
    append(el, children);
    return el;
}
export function append(parent, children) {
    for (const child of children) {
        if (Array.isArray(child)) {
            append(parent, child);
        }
        else if (child instanceof Node) {
            parent.appendChild(child);
        }
        else if (typeof child === "string" || typeof child === "number") {
            parent.appendChild(document.createTextNode(String(child)));
        }
    }
}
const SVG_NS = "http://www.w3.org/2000/svg";
/** Parses trusted, package-internal SVG path data into an icon element. */
export function svgIcon(paths, className = "msa-icon") {
    const svg = document.createElementNS(SVG_NS, "svg");
    svg.setAttribute("viewBox", "0 0 24 24");
    svg.setAttribute("aria-hidden", "true");
    svg.setAttribute("focusable", "false");
    svg.setAttribute("class", className);
    for (const d of paths) {
        const path = document.createElementNS(SVG_NS, "path");
        path.setAttribute("d", d);
        svg.appendChild(path);
    }
    return svg;
}
