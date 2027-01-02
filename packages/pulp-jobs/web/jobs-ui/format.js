import { resolveText } from "../app-shell/index.js";
import { STRINGS } from "./strings.js";
/** Resolves an interface string and fills its `{name}` placeholders. */
export function text(key, lang, vars = {}) {
    // Strings exist per language; a locale such as de-AT uses the German ones.
    return resolveText(STRINGS[key], lang.split("-")[0].toLowerCase()).replace(/\{(\w+)\}/g, (match, name) => (name in vars ? String(vars[name]) : match));
}
export function formatDateTime(iso, lang) {
    return new Intl.DateTimeFormat(lang, {
        dateStyle: "medium",
        timeStyle: "short",
    }).format(new Date(iso));
}
export function formatTime(iso, lang) {
    return new Intl.DateTimeFormat(lang, { timeStyle: "short" }).format(new Date(iso));
}
const RELATIVE_UNITS = [
    ["day", 86_400],
    ["hour", 3600],
    ["minute", 60],
];
/** "in 4 minutes", "2 hours ago", "now". */
export function formatRelative(iso, now, lang) {
    const seconds = (new Date(iso).getTime() - now.getTime()) / 1000;
    const format = new Intl.RelativeTimeFormat(lang, { numeric: "auto" });
    for (const [unit, size] of RELATIVE_UNITS) {
        if (Math.abs(seconds) >= size) {
            return format.format(Math.round(seconds / size), unit);
        }
    }
    return format.format(Math.round(seconds / 60), "minute");
}
/** "850 ms", "4.2 s", "3 min 4 s", "1 h 2 min". */
export function formatDuration(ms, lang) {
    if (ms < 1000) {
        return `${ms} ms`;
    }
    const seconds = ms / 1000;
    if (seconds < 10) {
        return `${new Intl.NumberFormat(lang, { maximumFractionDigits: 1 }).format(seconds)} s`;
    }
    return formatSpan(Math.round(seconds));
}
/** Whole seconds as "90 s", "15 min", "1 h 30 min", "2 d". */
export function formatSpan(seconds) {
    if (seconds < 60) {
        return `${seconds} s`;
    }
    if (seconds < 3600) {
        const rest = seconds % 60;
        return `${Math.floor(seconds / 60)} min${rest ? ` ${rest} s` : ""}`;
    }
    if (seconds < 86_400 || seconds % 86_400 !== 0) {
        const minutes = Math.round((seconds % 3600) / 60);
        return `${Math.floor(seconds / 3600)} h${minutes ? ` ${minutes} min` : ""}`;
    }
    return `${seconds / 86_400} d`;
}
/** "3 files · 1,204 rows". */
export function formatCounts(counts, lang) {
    const number = new Intl.NumberFormat(lang);
    return Object.entries(counts)
        .map(([name, value]) => `${number.format(value)} ${name}`)
        .join(" · ");
}
/** What a job's list entry shows first: running and failures before pause and off. */
export function jobState(job) {
    const last = job.lastRun?.status;
    if (last === "running") {
        return { key: "running", tone: "info", label: "stateRunning" };
    }
    if (last === "failed") {
        return { key: "failed", tone: "error", label: "stateFailed" };
    }
    if (job.paused) {
        return { key: "paused", tone: "warn", label: "statePaused" };
    }
    if (!job.enabled) {
        return { key: "disabled", tone: "muted", label: "stateDisabled" };
    }
    if (last === "succeeded") {
        return { key: "ok", tone: "ok", label: "stateOk" };
    }
    if (last === "skipped") {
        return { key: "skipped", tone: "muted", label: "stateSkipped" };
    }
    return { key: "never", tone: "muted", label: "stateNever" };
}
export function statusTone(status) {
    return status === "succeeded"
        ? "ok"
        : status === "failed"
            ? "error"
            : status === "running"
                ? "info"
                : "muted";
}
export function statusLabel(status) {
    return status === "succeeded"
        ? "statusSucceeded"
        : status === "failed"
            ? "stateFailed"
            : status === "running"
                ? "stateRunning"
                : "stateSkipped";
}
export function triggerLabel(trigger) {
    return trigger === "schedule"
        ? "triggerSchedule"
        : trigger === "manual"
            ? "triggerManual"
            : "triggerCli";
}
/** The run's result in one line: its message, else its counts. */
export function runResult(run, lang) {
    return run.message ?? formatCounts(run.counts, lang);
}
function numbers(field, max) {
    if (!/^\d+(,\d+)*$/.test(field)) {
        return null;
    }
    const values = field.split(",").map(Number);
    return values.every((value) => value <= max) ? values : null;
}
function weekdays(field, lang) {
    const names = (day) => new Intl.DateTimeFormat(lang, { weekday: "short" }).format(
    // 2023-01-01 was a Sunday, so day n of the week is January 1 + n.
    new Date(Date.UTC(2023, 0, 1 + (day % 7), 12)));
    const range = /^(\d)-(\d)$/.exec(field);
    if (range) {
        return `${names(Number(range[1]))}–${names(Number(range[2]))}`;
    }
    const list = numbers(field, 7);
    return list ? list.map(names).join(", ") : null;
}
/**
 * Describes common cron expressions in words ("Every 5 minutes", "Daily at 03:10"). Returns
 * `null` for anything else, so callers show the expression itself.
 */
export function describeCron(cron, lang) {
    const fields = cron.trim().split(/\s+/);
    if (fields.length !== 5) {
        return null;
    }
    const [minute, hour, day, month, weekday] = fields;
    const pad = (value) => String(value).padStart(2, "0");
    if (month !== "*") {
        return null;
    }
    if (hour === "*" && day === "*" && weekday === "*") {
        if (minute === "*") {
            return text("everyMinute", lang);
        }
        const every = /^\*\/(\d+)$/.exec(minute);
        if (every) {
            return text("everyMinutes", lang, { n: every[1] });
        }
        const at = numbers(minute, 59);
        return at && at.length === 1
            ? text("hourlyAt", lang, { minute: pad(at[0]) })
            : null;
    }
    const minutes = numbers(minute, 59);
    if (!minutes || minutes.length !== 1) {
        return null;
    }
    const everyHours = /^\*\/(\d+)$/.exec(hour);
    if (everyHours && day === "*" && weekday === "*") {
        return text("everyHours", lang, {
            n: everyHours[1],
            minute: pad(minutes[0]),
        });
    }
    const hours = numbers(hour, 23);
    if (!hours) {
        return null;
    }
    const times = hours.map((h) => `${pad(h)}:${pad(minutes[0])}`).join(", ");
    if (day === "*" && weekday === "*") {
        return text("dailyAt", lang, { times });
    }
    if (day === "*") {
        const days = weekdays(weekday, lang);
        return days ? text("weeklyAt", lang, { days, times }) : null;
    }
    const days = numbers(day, 31);
    return days && weekday === "*"
        ? text("monthlyAt", lang, { days: days.join(", "), times })
        : null;
}
