import { describe, expect, it } from "vitest";

import { parseBacklinksCsv, parseMetricsCsv, parseRankingsCsv } from "../../frontend/src/shared/csv.js";
import { roles, hasPermission } from "../../frontend/src/shared/permissions.js";
import { countryDefaultLocale, displayReportSummary, displaySeoScore } from "../../frontend/src/shared/seoDisplay.js";

describe("Frontend shared SEO utilities", () => {
  it("parses GSC metrics, backlinks, and headerless/headered ranking CSV rows", () => {
    const metrics = parseMetricsCsv("Date,Page,Clicks,Impressions,CTR,Position,Organic Sessions\n2026-12-08,/services,\"1,200\",\"14,500\",8.2%,4.3,950");
    expect(metrics[0]).toMatchObject({ date: "2026-12-08", url: "/services", clicks: 1200, impressions: 14500, ctr: 0.082, avgPosition: 4.3, organicSessions: 950 });

    const today = new Date().toISOString().slice(0, 10);
    const ranks = parseRankingsCsv("sydney leads,4,2026-12-08\ncar wash,9");
    expect(ranks).toEqual([
      expect.objectContaining({ keyword: "sydney leads", rankPosition: 4, recordedAt: "2026-12-08" }),
      expect.objectContaining({ keyword: "car wash", rankPosition: 9, recordedAt: today }),
    ]);

    const links = parseBacklinksCsv("sourceUrl,targetUrl,DA,anchorText,rel\nhttps://directory.au/car-wash,https://rrcw.com.au/,52,RR Car Wash,nofollow");
    expect(links[0]).toMatchObject({ sourceUrl: "https://directory.au/car-wash", domainAuthority: 52, isDofollow: false });
  });

  it("maps markets, audit display labels, and role permissions accurately", () => {
    expect(countryDefaultLocale("Australia")).toBe("en-AU");
    expect(displaySeoScore(null, {})).toBe("No audit");
    expect(displayReportSummary("Site has an SEO health score of not audited yet.", { averageScore: null })).toBe("Site has not been audited yet.");
    expect(hasPermission(roles.CLIENT, "report:view_approved")).toBe(true);
    expect(hasPermission(roles.CLIENT, "ai:use_internal")).toBe(false);
  });
});
