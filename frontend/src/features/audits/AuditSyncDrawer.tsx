import { CheckCircle2, Clock3, Download, FileSpreadsheet, FileText, Loader2, X, XCircle } from "lucide-react";

import { Badge, Button } from "../../components/ui/index.js";

export interface AuditJobSummary {
  id?: string | null;
  status: string;
  progressPct: number;
  progressMessage?: string | null;
}

export interface AuditSyncDrawerProps {
  open: boolean;
  onClose: () => void;
  domain?: string | null;
  auditRunId?: string | null;
  runStatus?: string | null;
  job?: AuditJobSummary | null;
  crawledCount?: number;
  totalIssues?: number;
  isExporting?: boolean;
  onExport?: (format: "csv" | "html" | "pdf") => void;
  onRefresh?: () => void;
}

const STEPS = [
  { key: "queue", label: "Queue job dispatched to MySQL worker", threshold: 5 },
  { key: "robots", label: "Verify DNS pinning, SSRF guards & robots.txt", threshold: 25 },
  { key: "crawl", label: "Crawl sitemap URLs & measure DOM pixel widths", threshold: 70 },
  { key: "score", label: "Compute deterministic score & prepare reports", threshold: 100 },
];

export function AuditSyncDrawer({
  open,
  onClose,
  domain,
  auditRunId,
  runStatus,
  job,
  crawledCount = 0,
  totalIssues = 0,
  isExporting = false,
  onExport,
  onRefresh,
}: AuditSyncDrawerProps) {
  if (!open) return null;

  const status = runStatus || job?.status || "pending";
  const isCompleted = status === "completed";
  const isFailed = status === "failed";
  const pct = isCompleted ? 100 : Math.max(0, Math.min(100, Number(job?.progressPct ?? (status === "processing" ? 35 : 5))));

  return (
    <aside aria-label="Live audit and sync progress drawer" className="audit-sync-drawer" role="dialog">
      <div className="audit-sync-drawer__backdrop" onClick={onClose} />
      <div className="audit-sync-drawer__panel">
        <header className="audit-sync-drawer__header">
          <div>
            <small>Technical Crawl &amp; Export Pipeline</small>
            <h2>{domain || "Active project audit"}</h2>
          </div>
          <Button aria-label="Close progress drawer" icon={X} onClick={onClose} size="sm" variant="secondary">
            Close
          </Button>
        </header>

        <div className="audit-sync-drawer__status">
          <Badge tone={isCompleted ? "success" : isFailed ? "danger" : "info"}>
            {isCompleted ? "Completed" : isFailed ? "Failed" : status === "processing" ? "Crawling live" : "Queued"}
          </Badge>
          <span>{pct}% complete</span>
          {crawledCount > 0 ? <span>{crawledCount} pages audited</span> : null}
          {isCompleted ? <span>{totalIssues} findings logged</span> : null}
        </div>

        <div aria-valuemax={100} aria-valuemin={0} aria-valuenow={pct} className="progress-track" role="progressbar">
          <div
            className={`progress-fill${isCompleted ? " is-complete" : isFailed ? " is-failed" : ""}`}
            style={{ width: `${pct}%` }}
          />
        </div>

        <p className="audit-sync-drawer__message">
          {job?.progressMessage || (isCompleted ? "Audit finished and private exports are ready." : "Waiting for next cPanel cron tick.")}
        </p>

        <ol className="audit-step-list">
          {STEPS.map((step) => {
            const done = isCompleted || pct >= step.threshold;
            const active = !isCompleted && !isFailed && !done && pct >= step.threshold - 25;
            return (
              <li className={`audit-step${done ? " is-done" : active ? " is-active" : ""}`} key={step.key}>
                {isFailed && active ? (
                  <XCircle size={16} aria-hidden="true" />
                ) : done ? (
                  <CheckCircle2 size={16} aria-hidden="true" />
                ) : active ? (
                  <Loader2 className="spin" size={16} aria-hidden="true" />
                ) : (
                  <Clock3 size={16} aria-hidden="true" />
                )}
                <span>{step.label}</span>
              </li>
            );
          })}
        </ol>

        <div className="audit-sync-drawer__footer">
          {onRefresh ? (
            <Button disabled={isExporting} onClick={onRefresh} size="sm" variant="secondary">
              Refresh Status
            </Button>
          ) : null}

          {auditRunId && isCompleted && onExport ? (
            <div className="audit-sync-drawer__exports">
              <Button disabled={isExporting} icon={FileSpreadsheet} onClick={() => onExport("csv")} size="sm" variant="secondary">
                Download CSV
              </Button>
              <Button disabled={isExporting} icon={FileText} onClick={() => onExport("html")} size="sm" variant="secondary">
                HTML Report
              </Button>
              <Button disabled={isExporting} icon={Download} onClick={() => onExport("pdf")} size="sm">
                PDF Report
              </Button>
            </div>
          ) : null}
        </div>
      </div>
    </aside>
  );
}
