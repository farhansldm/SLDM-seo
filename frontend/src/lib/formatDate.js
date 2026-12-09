/** @type {Intl.DateTimeFormatOptions} */
const dateOptions = { day: "2-digit", month: "2-digit", year: "numeric" };
/** @type {Intl.DateTimeFormatOptions} */
const timeOptions = { day: "2-digit", month: "2-digit", year: "numeric", hour: "numeric", minute: "2-digit" };

/** @param {any} value */
export function parseTimestamp(value) {
  if (value == null || value === "") return null;
  if (value instanceof Date) return Number.isNaN(value.getTime()) ? null : value;
  const text = String(value).trim();
  if (/^\d{4}-\d{2}-\d{2}$/.test(text)) {
    const [year, month, day] = text.split("-").map(Number);
    return new Date(year, month - 1, day);
  }
  const hasZone = /(?:z|[+-]\d{2}:?\d{2})$/i.test(text);
  const withTime = /^\d{4}-\d{2}-\d{2}[ T]\d{2}:\d{2}/.test(text);
  const normalized = hasZone || !withTime ? text : `${text.replace(" ", "T")}Z`;
  const date = new Date(normalized);
  return Number.isNaN(date.getTime()) ? null : date;
}

/** @param {any} value */
export function formatDate(value, fallback = "") {
  const date = parseTimestamp(value);
  return date ? new Intl.DateTimeFormat("en-GB", dateOptions).format(date) : fallback;
}

/** @param {any} value */
export function formatDateTime(value, fallback = "") {
  const date = parseTimestamp(value);
  return date ? new Intl.DateTimeFormat("en-GB", timeOptions).format(date) : fallback;
}

/** @param {any} value */
export function dueDateLabel(value) {
  if (!value) return "No deadline";
  const date = parseTimestamp(value);
  if (!date) return "No deadline";
  const now = new Date();
  const targetDay = new Date(date.getFullYear(), date.getMonth(), date.getDate());
  const today = new Date(now.getFullYear(), now.getMonth(), now.getDate());
  const dayDiff = Math.round((targetDay.getTime() - today.getTime()) / 86400000);
  if (dayDiff < 0) return `${Math.abs(dayDiff)}d overdue`;
  if (dayDiff === 0) return date.getTime() < now.getTime() ? "Overdue today" : "Due today";
  return `Due in ${dayDiff}d`;
}

/**
 * @param {number | null | undefined} count
 * @param {string} singular
 */
export function countLabel(count, singular, plural = `${singular}s`) {
  const amount = Number(count ?? 0);
  return `${amount} ${amount === 1 ? singular : plural}`;
}
