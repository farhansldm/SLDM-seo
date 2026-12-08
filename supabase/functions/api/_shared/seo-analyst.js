import { taskStatusLabel } from "./seoDisplay.js";
import { generateSeoIntelligence } from "./seoIntelligenceEngine.js";
import { generateHybridSeoAnalysis } from "./geminiSeo.js";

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

function evidenceRow(category, kind, label, value, verified = true) {
  return { category, kind, verified, label, value };
}

export function makeEvidence({ type = "audit_summary", website, keywords = [], rankings = [], checks = [], metrics = [], tasks = [], competitors = [], backlinks = [] }) {
  const terms = new Map(keywords.map((row) => [row.id, text(row.keyword)]));
  const severity = ["critical", "high", "medium", "low"];
  const includeKeywords = ["keyword_expansion", "content_brief", "ranking_explanation", "report_summary", "audit_summary"].includes(type);
  const includeTasks = ["audit_summary", "report_summary"].includes(type);
  const includeCompetitors = ["backlink_prospects", "report_summary", "ranking_explanation"].includes(type);

  return [
    ...(website ? [evidenceRow("Website & Technical Audit", "website", text(website.domain), [text(website.businessCategory), text(website.primaryCountry)].filter(Boolean).join(" / ") || "Selected website", true)] : []),
    ...checks.filter((row) => row.status === "open").sort((a, b) => severity.indexOf(a.severity) - severity.indexOf(b.severity)).slice(0, 8)
      .map((row) => evidenceRow("Website & Technical Audit", "audit", `${text(row.severity)}: ${text(row.checkType)}`, [text(row.description), text(row.recommendation)].filter(Boolean).join(" "), true)),
    ...(includeKeywords
      ? keywords.slice(0, 12).map((row) => evidenceRow("Tracked Keywords", "keyword", text(row.keyword), [text(row.intent), text(row.location), text(row.device), text(row.targetPage)].filter(Boolean).join(" / ") || "Tracked term", true))
      : []),
    ...rankings.filter((row) => row.source && row.source !== "mock" && typeof row.rankPosition === "number")
      .slice(0, 12).map((row) => evidenceRow("Measured Rankings & Traffic", "ranking", terms.get(row.keywordId) || "Tracked keyword", `${text(row.recordedAt, 10)}: position ${row.rankPosition} (${text(row.source, 40)})`, true)),
    ...metrics.filter((row) => row.source && row.source !== "mock").slice(0, 8).map((row) => evidenceRow("Measured Rankings & Traffic", "performance", `${text(row.recordedAt, 10)} / ${text(row.source, 40)}`,
      ["clicks", "impressions", "organicSessions"].filter((name) => row[name] != null).map((name) => `${name}: ${row[name]}`).join(", ") || "No measured values", true)),
    ...backlinks.filter((row) => row.source && row.source !== "mock" && row.sourceUrl).slice(0, 8)
      .map((row) => evidenceRow("Verified Backlinks", "backlink", text(row.sourceUrl), `Recorded link to ${text(row.targetUrl) || "unspecified page"} (${text(row.source, 40)})`, true)),
    ...(includeCompetitors
      ? competitors.slice(0, 5).map((row) => evidenceRow("Manual Competitor Watchlist (Unverified)", "competitor", text(row.domain), "Manual watchlist only — not verified ranking or backlink evidence", false))
      : []),
    ...(includeTasks
      ? tasks.slice(0, 10).map((row) => evidenceRow("Internal Agency Tasks", "task", text(row.title), `Status: ${taskStatusLabel(text(row.status))}; priority: ${text(row.priority)}`, true))
      : []),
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

function assembleWorkspaceContext({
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
  competitorBacklinks = [],
  instructions = "",
}) {
  const allVerifiedBacklinks = [
    ...backlinks.filter((b) => b.source && b.source !== "mock"),
    ...competitorBacklinks.filter((b) => b.source && b.source !== "mock"),
  ];
  const evidence = makeEvidence({ type, website, keywords, rankings, checks, metrics, tasks, competitors, backlinks: allVerifiedBacklinks });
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

  const compLinksSource = competitorBacklinks.length ? competitorBacklinks : backlinks;
  const enrichedWebsite = website
    ? {
        ...website,
        keywords: enrichedKeywords,
        pageMetrics: metrics,
        backlinks: backlinks.filter((b) => !b.competitorId),
        competitors: competitors.map((c) => ({ ...c, backlinks: compLinksSource.filter((b) => b.competitorId === c.id && b.source !== "mock") })),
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

  return { evidence, baseDraft, enrichedClient, enrichedWebsite, effectiveCrawl };
}

function formatHybridResult(intel, { evidence, baseDraft }) {
  const byCat = new Map();
  for (const row of evidence.slice(0, 16)) {
    const cat = row.category || "Workspace Evidence";
    if (!byCat.has(cat)) byCat.set(cat, []);
    byCat.get(cat).push(`- ${row.label}: ${row.value} [${row.id}]`);
  }
  const groupedBlocks = [...byCat.entries()].map(([cat, lines]) => `### ${cat}\n${lines.join("\n")}`);
  const outputText = groupedBlocks.length
    ? `${intel.text}\n\n## Cited workspace evidence\n${groupedBlocks.join("\n\n")}`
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
    provider: intel.provider ?? "local",
    model: intel.model ?? null,
    providerRequestId: intel.providerRequestId ?? null,
    usage: intel.usage ?? null,
    fallbackReason: intel.fallbackReason ?? null,
  };
}

export function generateRichWorkspaceDraft(params) {
  const ctx = assembleWorkspaceContext(params);
  const intel = generateSeoIntelligence({
    type: params.type,
    client: ctx.enrichedClient,
    website: ctx.enrichedWebsite,
    crawlRun: ctx.effectiveCrawl,
    instructions: params.instructions ?? "",
  });
  return formatHybridResult(intel, ctx);
}

export async function generateHybridWorkspaceDraft(params) {
  const ctx = assembleWorkspaceContext(params);
  const intel = await generateHybridSeoAnalysis({
    type: params.type,
    client: ctx.enrichedClient,
    website: ctx.enrichedWebsite,
    crawlRun: ctx.effectiveCrawl,
    instructions: params.instructions ?? "",
    apiKey: params.apiKey,
    model: params.model,
    timeoutMs: params.timeoutMs,
    fetchImpl: params.fetchImpl,
  });
  return formatHybridResult(intel, ctx);
}
