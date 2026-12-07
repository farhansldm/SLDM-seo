import { generateSeoIntelligence } from "./seoIntelligenceEngine.js";

export const workflows = {
  keyword_expansion: { label: "Keyword research expansion", focus: "Cluster tracked terms by intent, suggest gaps and map them to appropriate pages. Treat suggested search demand as unmeasured." },
  backlink_prospects: { label: "Backlink prospect research", focus: "Distinguish verified links from opportunities. Suggest prospect categories, relevance checks and outreach angles without inventing domains." },
  ranking_explanation: { label: "Ranking explanation", focus: "Compare dated, measured positions for the same term. Separate observed changes from hypotheses and propose verification." },
  content_brief: { label: "Content brief", focus: "Propose audience, intent, page outline, questions and internal linking based on tracked terms and recorded URLs." },
  audit_summary: { label: "Technical audit summary", focus: "Prioritize actual audit findings by severity, propose specific remediation and explain how to verify the fix." },
  report_summary: { label: "Report executive summary", focus: "Separate measured performance, completed work, open risks and next priorities. Do not infer performance from sample data." },
};

const plans = {
  keyword_expansion: ["keyword", "Group the tracked terms by search intent and map each group to one landing page.", "Validate search volume and competition in a connected keyword source before prioritizing new terms."],
  backlink_prospects: ["backlink", "Check whether recorded source pages are relevant and still link to the site.", "Build a shortlist of relevant directories, industry associations and partners; verify each independently."],
  ranking_explanation: ["ranking", "Compare dated positions for the same keyword, market and device before attributing movement.", "Connect a measured ranking source and collect at least two comparable observations."],
  content_brief: ["keyword", "Write a page outline for the tracked search intent, with one primary heading and relevant service questions.", "Confirm the landing page and validate the customer's questions before drafting."],
  audit_summary: ["audit", "Address the highest-severity recorded finding and rerun the audit to verify it is resolved.", "Run a live audit to establish a baseline before claiming technical defects."],
  report_summary: ["task", "Distinguish completed tasks from work still open and reconcile any claims against the report period.", "Connect a performance source or verify the reporting period before stating outcomes."],
};

function text(value, max = 220) {
  return typeof value === "string" ? value.trim().slice(0, max) : "";
}

function evidenceRow(kind, label, value) {
  return { kind, label, value };
}

export function makeEvidence({ website, keywords = [], rankings = [], checks = [], metrics = [], tasks = [], competitors = [], backlinks = [] }) {
  const terms = new Map(keywords.map((row) => [row.id, text(row.keyword)]));
  const severity = ["critical", "high", "medium", "low"];
  return [
    ...(website ? [evidenceRow("website", text(website.domain), [text(website.businessCategory), text(website.primaryCountry)].filter(Boolean).join(" / ") || "Selected website")] : []),
    ...checks.filter((row) => row.status === "open").sort((a, b) => severity.indexOf(a.severity) - severity.indexOf(b.severity)).slice(0, 8)
      .map((row) => evidenceRow("audit", `${text(row.severity)}: ${text(row.checkType)}`, [text(row.description), text(row.recommendation)].filter(Boolean).join(" "))),
    ...keywords.slice(0, 12).map((row) => evidenceRow("keyword", text(row.keyword), [text(row.intent), text(row.location), text(row.device), text(row.targetPage)].filter(Boolean).join(" / ") || "Tracked term")),
    ...rankings.filter((row) => row.source && row.source !== "mock" && typeof row.rankPosition === "number")
      .slice(0, 12).map((row) => evidenceRow("ranking", terms.get(row.keywordId) || "Tracked keyword", `${text(row.recordedAt, 10)}: position ${row.rankPosition} (${text(row.source, 40)})`)),
    ...metrics.filter((row) => row.source && row.source !== "mock").slice(0, 8).map((row) => evidenceRow("performance", `${text(row.recordedAt, 10)} / ${text(row.source, 40)}`,
      ["clicks", "impressions", "organicSessions"].filter((name) => row[name] != null).map((name) => `${name}: ${row[name]}`).join(", ") || "No measured values")),
    ...tasks.slice(0, 10).map((row) => evidenceRow("task", text(row.title), `Status: ${text(row.status)}; priority: ${text(row.priority)}`)),
    ...competitors.slice(0, 5).map((row) => evidenceRow("competitor", text(row.domain), "Manually tracked domain; not evidence of a backlink or ranking")),
    ...backlinks.filter((row) => row.source && row.source !== "mock" && row.sourceUrl).slice(0, 8)
      .map((row) => evidenceRow("backlink", text(row.sourceUrl), `Recorded link to ${text(row.targetUrl) || "unspecified page"} (${text(row.source, 40)})`)),
  ].map((row, i) => ({ id: `E${i + 1}`, ...row }));
}

export function evidenceDraft(type, evidence, direction = "") {
  const [kind, action, missingAction] = plans[type];
  const terms = new Set(direction.toLowerCase().match(/[a-z0-9]{4,}/g) ?? []);
  const matches = (row) => [...terms].filter((term) => `${row.label} ${row.value}`.toLowerCase().includes(term)).length;
  const relevant = evidence.filter((row) => row.kind === kind);
  if (kind !== "audit") relevant.sort((a, b) => matches(b) - matches(a));
  relevant.splice(6);
  const extra = type === "report_summary" ? evidence.filter((row) => row.kind === "performance").slice(0, 3) : [];
  return {
    summary: relevant.length || extra.length
      ? "This draft summarizes workspace evidence. Recommendations still need internal review."
      : "There is not enough workspace evidence to make a verified finding for this workflow.",
    findings: [...relevant, ...extra].map((row) => ({ observation: `${row.label}: ${row.value}`, evidenceIds: [row.id] })),
    actions: relevant.length ? [action] : [missingAction],
    limitations: ["Uses only records already in this workspace. No external search or live rank data was retrieved by the analyst.",
      ...(!relevant.length ? [`No ${kind} evidence is available in this scope.`] : [])],
  };
}

export function draftAsText(draft) {
  return [draft.summary, "", "Findings", ...draft.findings.map((item) => `- ${item.observation} [${item.evidenceIds.join(", ")}]`),
    "", "Next actions", ...draft.actions.map((item) => `- ${item}`), "", "Limitations",
    ...draft.limitations.map((item) => `- ${item}`)].join("\n");
}

export function generateRichWorkspaceDraft({
  type,
  client,
  website = null,
  crawlRun = null,
  crawledUrls = [],
  checks = [],
  keywords = [],
  rankings = [],
  metrics = [],
  tasks = [],
  competitors = [],
  backlinks = [],
  instructions = "",
}) {
  const evidence = makeEvidence({ website, keywords, rankings, checks, metrics, tasks, competitors, backlinks });
  const baseDraft = evidenceDraft(type, evidence, instructions);

  const rankingsByKeyword = new Map();
  for (const row of rankings) {
    if (!rankingsByKeyword.has(row.keywordId)) rankingsByKeyword.set(row.keywordId, []);
    rankingsByKeyword.get(row.keywordId).push(row);
  }

  const enrichedKeywords = keywords.map((kw) => ({
    ...kw,
    rankings: rankingsByKeyword.get(kw.id) ?? kw.rankings ?? [],
  }));

  const checksByUrlId = new Map();
  const orphanChecks = [];
  for (const check of checks) {
    if (check.crawledUrlId) {
      if (!checksByUrlId.has(check.crawledUrlId)) checksByUrlId.set(check.crawledUrlId, []);
      checksByUrlId.get(check.crawledUrlId).push(check);
    } else {
      orphanChecks.push(check);
    }
  }

  const assembledUrls = crawledUrls.length
    ? crawledUrls.map((u) => ({ ...u, checks: checksByUrlId.get(u.id) ?? u.checks ?? [] }))
    : orphanChecks.length
      ? [{ url: website?.domain ? `https://${website.domain}` : "/", statusCode: 200, isIndexable: true, wordCount: 0, checks: orphanChecks }]
      : [];

  const effectiveCrawl = crawlRun
    ? { ...crawlRun, crawledUrls: assembledUrls }
    : assembledUrls.length
      ? { id: "edge-crawl", status: "completed", source: "live", crawledUrls: assembledUrls }
      : null;

  const enrichedWebsite = website
    ? {
        ...website,
        keywords: enrichedKeywords,
        pageMetrics: metrics,
        backlinks,
        competitors: competitors.map((c) => ({ ...c, backlinks: backlinks.filter((b) => b.competitorId === c.id) })),
        crawlRuns: effectiveCrawl ? [effectiveCrawl] : [],
      }
    : null;

  const enrichedClient = {
    ...(client ?? { companyName: website?.domain || "Workspace Client" }),
    websites: enrichedWebsite ? [enrichedWebsite] : [],
    tasks,
    reports: [],
    contentBriefs: [],
  };

  const intel = generateSeoIntelligence({
    type,
    client: enrichedClient,
    website: enrichedWebsite,
    crawlRun: effectiveCrawl,
    instructions,
  });

  const citationLines = evidence.slice(0, 12).map((row) => `- ${row.label}: ${row.value} [${row.id}]`);
  const outputText = citationLines.length
    ? `${intel.text}\n\n## Cited workspace evidence\n${citationLines.join("\n")}`
    : intel.text;

  return {
    text: outputText,
    evidence,
    draft: {
      summary: intel.draft?.summary || baseDraft.summary,
      findings: baseDraft.findings.length ? baseDraft.findings : (intel.draft?.findings ?? []),
      actions: [...new Set([...(intel.draft?.actions ?? []), ...(baseDraft.actions ?? [])])].slice(0, 6),
      limitations: [...new Set([...(intel.draft?.limitations ?? []), ...(baseDraft.limitations ?? [])])],
    },
    topics: intel.topics ?? [],
  };
}
