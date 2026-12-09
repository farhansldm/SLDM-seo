import { ChevronLeft, ChevronRight } from "lucide-react";

import { Button, IconButton } from "./controls.jsx";

/** @param {...(string | false | null | undefined)} values */
function cx(...values) {
  return values.filter(Boolean).join(" ");
}

/** @param {any} props */
export function PageHeader({ actions = null, description = "", eyebrow = "", title }) {
  return <header className="ui-page-header"><div><span className="ui-page-header__eyebrow">{eyebrow}</span><h1>{title}</h1>{description ? <p>{description}</p> : null}</div>{actions ? <div className="ui-page-header__actions">{actions}</div> : null}</header>;
}

/** @param {any} props */
export function Toolbar({ children, className = "", label = "Page tools" }) {
  return <section aria-label={label} className={cx("ui-toolbar", className)}>{children}</section>;
}

/** @param {any} props */
export function FilterBar({ children, className = "" }) {
  return <div className={cx("ui-filter-bar", className)}>{children}</div>;
}

/** @param {any} props */
export function Tabs({ active, ariaLabel = "Views", items, onChange }) {
  /** @param {import("react").KeyboardEvent} event */
  function onKeyDown(event) {
    if (!["ArrowLeft", "ArrowRight", "Home", "End"].includes(event.key)) return;
    event.preventDefault();
    const index = items.findIndex((/** @type {any} */ item) => item.value === active);
    if (index < 0) return;
    if (event.key === "Home") onChange(items[0].value);
    else if (event.key === "End") onChange(items[items.length - 1].value);
    else if (event.key === "ArrowRight") onChange(items[(index + 1) % items.length].value);
    else onChange(items[(index - 1 + items.length) % items.length].value);
  }

  return (
    <div aria-label={ariaLabel} className="ui-tabs" onKeyDown={onKeyDown} role="tablist">
      {items.map((/** @type {any} */ item) => (
        <button
          aria-controls={`panel-${item.value}`}
          aria-selected={active === item.value}
          id={`tab-${item.value}`}
          key={item.value}
          onClick={() => onChange(item.value)}
          role="tab"
          tabIndex={active === item.value ? 0 : -1}
          type="button"
        >
          {item.icon ? <item.icon aria-hidden="true" size={16} /> : null}
          {item.label}
        </button>
      ))}
    </div>
  );
}

/** @param {any} props */
export function Badge({ children, tone = "neutral" }) {
  return <span className={`ui-badge ui-badge--${tone}`}>{children}</span>;
}

/** @param {any} props */
export function StatusIndicator({ label, status = "neutral" }) {
  return <span className={`ui-status ui-status--${status}`}><i aria-hidden="true" />{label}</span>;
}

/** @param {any} props */
export function Panel({ actions = null, children, className = "", description = "", title = "" }) {
  return <section className={cx("ui-panel", className)}>{title || actions ? <header className="ui-panel__header"><div>{title ? <h2>{title}</h2> : null}{description ? <p>{description}</p> : null}</div>{actions}</header> : null}{children}</section>;
}

/** @param {any} props */
export function KpiCard({ change = "", changeTone = "neutral", label, value }) {
  return <article className="ui-kpi"><span>{label}</span><strong>{value}</strong>{change ? <small className={`ui-kpi__change ui-kpi__change--${changeTone}`}>{change}</small> : null}</article>;
}

/** @param {any} props */
export function DataTable({ caption, columns, empty = null, rows, rowClassName = undefined, rowKey = "id" }) {
  if (!rows.length) return empty ?? null;
  return (
    <div className="ui-table-wrap">
      <table className="ui-table">
        <caption className="sr-only">{caption}</caption>
        <thead>
          <tr>{columns.map((/** @type {any} */ column) => <th key={column.key} scope="col">{column.label}</th>)}</tr>
        </thead>
        <tbody>
          {rows.map((/** @type {any} */ row) => (
            <tr className={rowClassName ? rowClassName(row) : undefined} key={typeof rowKey === "function" ? rowKey(row) : row[rowKey]}>
              {columns.map((/** @type {any} */ column) => <td data-label={column.label} key={column.key}>{column.render ? column.render(row) : row[column.key]}</td>)}
            </tr>
          ))}
        </tbody>
      </table>
    </div>
  );
}

/** @param {any} props */
export function Pagination({ onPageChange, page, pageCount }) {
  return <nav aria-label="Pagination" className="ui-pagination"><IconButton disabled={page <= 1} icon={ChevronLeft} label="Previous page" onClick={() => onPageChange(page - 1)} /><span>Page {page} of {pageCount}</span><IconButton disabled={page >= pageCount} icon={ChevronRight} label="Next page" onClick={() => onPageChange(page + 1)} /></nav>;
}

/** @param {any} props */
export function ContextSummary({ label, value }) {
  return <div className="ui-context"><span>{label}</span><strong>{value}</strong></div>;
}

/** @param {any} props */
export function ConfirmationActions({ cancelLabel = "Cancel", confirmLabel = "Confirm", destructive = false, onCancel, onConfirm }) {
  return <div className="ui-confirm-actions"><Button onClick={onCancel} variant="secondary">{cancelLabel}</Button><Button onClick={onConfirm} variant={destructive ? "danger" : "primary"}>{confirmLabel}</Button></div>;
}
