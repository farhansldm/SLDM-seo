import { evaluateCrawledSite, scoreFromChecks } from "../../shared/seoAuditEngine.js";
import { canAccessClient } from "../../shared/tenantScope.js";

const mockPages = [
  {
    path: "/",
    statusCode: 200,
    title: "Home",
    metaDescription: "SEO services for growth-focused companies.",
    h1: "SEO Growth Services",
    canonicalUrl: "/",
    isIndexable: true,
    wordCount: 820,
    loadTimeMs: 1150,
    depth: 0,
    hasViewport: true,
    hasJsonLd: true,
    schemaTypes: ["Organization"],
    missingOpenGraph: [],
    mixedContentUrls: [],
  },
  {
    path: "/services",
    statusCode: 200,
    title: "Services",
    metaDescription: "",
    h1: "SEO Services",
    canonicalUrl: "/services",
    isIndexable: true,
    wordCount: 260,
    loadTimeMs: 2850,
    depth: 1,
    hasViewport: true,
    hasJsonLd: false,
    missingOpenGraph: ["og:image"],
    mixedContentUrls: [],
  },
  {
    path: "/blog/old-post",
    statusCode: 404,
    title: "Old SEO Post",
    metaDescription: "Legacy post.",
    h1: "Old SEO Post",
    canonicalUrl: "/blog/old-post",
    isIndexable: false,
    wordCount: 120,
    loadTimeMs: 920,
    depth: 2,
    robotsBlocked: true,
    hasViewport: true,
    hasJsonLd: false,
    missingOpenGraph: [],
    mixedContentUrls: [],
  },
  {
    path: "/pricing",
    statusCode: 301,
    title: "Services",
    metaDescription: "SEO pricing and plans.",
    h1: "Pricing",
    canonicalUrl: "/plans",
    isIndexable: true,
    wordCount: 430,
    loadTimeMs: 1600,
    depth: 1,
    redirected: true,
    hasViewport: true,
    hasJsonLd: false,
    missingOpenGraph: [],
    mixedContentUrls: [],
  },
  {
    path: "/case-study",
    statusCode: 200,
    title: "",
    metaDescription: "",
    h1: "Case Study | Results | Growth",
    canonicalUrl: "/case-study?ref=nav",
    isIndexable: true,
    wordCount: 190,
    loadTimeMs: 3600,
    depth: 2,
    h1Count: 2,
    missingAltImages: 2,
    hasViewport: true,
    hasJsonLd: false,
    missingOpenGraph: ["og:title", "og:description"],
    mixedContentUrls: [],
  },
];

function fullUrl(domain, path) {
  return `https://${domain}${path}`;
}

function toSeoIssue(check, url) {
  return {
    issueType: check.checkType,
    severity: check.severity,
    affectedUrl: url,
    description: check.description,
  };
}

function toUrlSignals(page) {
  return {
    h2s: page.h2s ?? [],
    h3s: page.h3s ?? [],
    bodySnippet: page.bodySnippet ?? "",
    schemaTypes: page.schemaTypes ?? [],
    internalLinksOut: page.internalLinksOut ?? [],
    hasViewport: page.hasViewport ?? null,
    hasJsonLd: page.hasJsonLd ?? null,
    missingOpenGraph: page.missingOpenGraph ?? [],
    mixedContentUrls: page.mixedContentUrls ?? [],
    redirectChain: page.redirectChain ?? [],
  };
}

function summarizeRun(run) {
  const urls = run.crawledUrls ?? [];
  const checks = urls.flatMap((url) => url.checks ?? []);
  const openChecks = checks.filter((check) => check.status !== "resolved" && check.status !== "pass" && check.severity !== "info");
  return {
    id: run.id,
    status: run.status,
    startedAt: run.startedAt,
    completedAt: run.completedAt,
    totalUrls: run.totalUrls,
    source: run.source,
    errorMessage: run.errorMessage ?? null,
    diagnostics: run.diagnostics ?? null,
    score: run.status === "completed" ? scoreFromChecks(openChecks) : null,
    checks: {
      total: openChecks.length,
      critical: openChecks.filter((check) => check.severity === "critical").length,
      high: openChecks.filter((check) => check.severity === "high").length,
      medium: openChecks.filter((check) => check.severity === "medium").length,
      low: openChecks.filter((check) => check.severity === "low").length,
    },
  };
}

function assertWebsiteAccess(user, website) {
  if (!website || website.client.agencyId !== user.agencyId || !canAccessClient(user, website.clientId)) {
    const error = new Error("Website not found or access denied");
    error.statusCode = 404;
    throw error;
  }
}

export class TechnicalAuditService {
  constructor(repository, auditDispatcher = null, siteCrawler = null) {
    this.repository = repository;
    this.auditDispatcher = auditDispatcher;
    this.siteCrawler = siteCrawler;
  }

  buildMockCrawl(domain) {
    const pages = mockPages.map((page) => ({
      ...page,
      url: fullUrl(domain, page.path),
      canonicalUrl: page.canonicalUrl?.startsWith("/") ? fullUrl(domain, page.canonicalUrl) : page.canonicalUrl,
    }));
    return evaluateCrawledSite({ pages });
  }

  async runAudit(user, websiteId) {
    const website = await this.repository.findWebsiteById(websiteId);
    assertWebsiteAccess(user, website);
    const crawlRun = await this.repository.createQueuedCrawlRun({
      agencyId: website.client.agencyId,
      clientId: website.clientId,
      websiteId,
      source: this.siteCrawler ? "live" : "mock",
      triggeredBy: user.id,
    });
    const job = { crawlRunId: crawlRun.id, websiteId, triggeredBy: user.id };

    if (this.auditDispatcher) {
      try {
        await this.auditDispatcher.dispatch(job);
        return { crawlRun, summary: summarizeRun(crawlRun), comparison: null, queued: true };
      } catch (error) {
        await this.repository.failCrawlRun(crawlRun.id, error.message);
        throw error;
      }
    }

    return this.processAuditJob(job, user);
  }

  async processAuditJob(job, user = null) {
    const website = await this.repository.findWebsiteById(job.websiteId);
    if (!website) throw new Error("Website not found for audit job");

    try {
      let evaluated;
      if (this.siteCrawler) {
        const crawlResult = typeof this.siteCrawler.crawlSite === "function"
          ? await this.siteCrawler.crawlSite(website.domain)
          : { pages: await this.siteCrawler.crawl(website.domain) };
        evaluated = evaluateCrawledSite(crawlResult);
      } else {
        evaluated = this.buildMockCrawl(website.domain);
      }

      const crawledUrls = evaluated.pages.map((page) => ({
        ...page,
        signals: toUrlSignals(page),
      }));

      const { crawlRun, seoAudit } = await this.repository.completeCrawlRun({
        crawlRunId: job.crawlRunId,
        websiteId: job.websiteId,
        overallScore: evaluated.score,
        triggeredBy: job.triggeredBy,
        crawledUrls,
        issues: evaluated.allChecks.map((check) => toSeoIssue(check, check.affectedUrl)),
        diagnostics: evaluated.diagnostics,
      });
      const comparison = user ? await this.compareLatest(user, job.websiteId, crawlRun.id) : null;
      return { crawlRun, seoAudit, summary: summarizeRun(crawlRun), comparison, queued: false };
    } catch (error) {
      await this.repository.failCrawlRun(job.crawlRunId, error.message);
      throw error;
    }
  }

  async listRuns(user, websiteId) {
    const website = await this.repository.findWebsiteById(websiteId);
    assertWebsiteAccess(user, website);
    const runs = await this.repository.listCrawlRuns(websiteId);
    return { website: { id: website.id, domain: website.domain }, runs: runs.map(summarizeRun) };
  }

  async getRun(user, crawlRunId) {
    const run = await this.repository.findCrawlRun(crawlRunId);
    assertWebsiteAccess(user, run?.website);
    return { run, summary: summarizeRun(run), comparison: await this.compareLatest(user, run.websiteId, run.id) };
  }

  async compareLatest(_user, websiteId, currentRunId = null) {
    const runs = (await this.repository.listCrawlRuns(websiteId)).filter((run) => run.status === "completed");
    const current = currentRunId ? runs.find((run) => run.id === currentRunId) : runs[0];
    const previous = runs.find((run) => run.id !== current?.id) ?? null;
    if (!current || !previous) return null;
    const currentSummary = summarizeRun(current);
    const previousSummary = summarizeRun(previous);
    return {
      previousRunId: previous.id,
      scoreDelta: currentSummary.score - previousSummary.score,
      issueDelta: currentSummary.checks.total - previousSummary.checks.total,
      criticalDelta: currentSummary.checks.critical - previousSummary.checks.critical,
    };
  }

  async createTaskFromCheck(user, checkId) {
    const check = await this.repository.findTechnicalCheck(checkId);
    const website = check?.crawledUrl?.crawlRun?.website;
    assertWebsiteAccess(user, website);
    const priority = check.severity === "critical" || check.severity === "high" ? "high" : check.severity ?? "medium";
    const task = await this.repository.createTaskFromCheck({
      clientId: website.clientId,
      websiteId: website.id,
      createdBy: user.id,
      title: `${check.checkType}: ${check.description}`,
      priority,
    });
    return { task };
  }

  async setCheckResolution(user, checkId, resolved) {
    const check = await this.repository.findTechnicalCheck(checkId);
    const website = check?.crawledUrl?.crawlRun?.website;
    assertWebsiteAccess(user, website);
    const updated = await this.repository.updateTechnicalCheck(checkId, {
      status: resolved ? "resolved" : "open",
      resolvedAt: resolved ? new Date() : null,
    });
    const run = await this.repository.findCrawlRun(check.crawledUrl.crawlRunId);
    const summary = run ? summarizeRun(run) : null;
    if (summary && typeof this.repository.updateWebsiteScore === "function") {
      await this.repository.updateWebsiteScore(website.id, summary.score);
    }
    return { check: updated, ...(summary ? { summary } : {}) };
  }
}
