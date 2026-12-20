import { describe, expect, it } from "vitest";

import { navigationForRole, titleForPath } from "../../frontend/src/app/navigation.js";

function labelsFor(role) {
  return navigationForRole(role).flatMap((group) => group.items.map((item) => item.label));
}

describe("application navigation", () => {
  it("shows internal company SEO & reporting tools to administrators and SEO leads", () => {
    expect(labelsFor("admin")).toEqual(
      expect.arrayContaining(["Overview", "Clients", "Websites", "Projects & Team", "SEO performance", "Keywords", "Technical audits", "AI analyst", "Tasks and alerts", "Reports"]),
    );
    expect(labelsFor("seo_lead")).toEqual(
      expect.arrayContaining(["Overview", "Projects & Team", "Reports"]),
    );
  });

  it("restricts reports from analysts and content writers", () => {
    expect(labelsFor("analyst")).not.toContain("Reports");
    expect(labelsFor("analyst")).toContain("Technical audits");
    expect(labelsFor("content_writer")).not.toContain("Reports");
    expect(labelsFor("content_writer")).not.toContain("Technical audits");
    expect(labelsFor("content_writer")).toEqual(
      expect.arrayContaining(["Overview", "Clients", "Websites", "Projects & Team", "Keywords", "AI analyst", "Tasks and alerts"]),
    );
  });

  it("returns no navigation for unknown or unauthenticated roles", () => {
    expect(labelsFor(undefined)).toEqual([]);
    expect(labelsFor("client")).toEqual([]);
  });

  it("uses readable breadcrumb titles for known and legacy-mapped routes", () => {
    expect(titleForPath("/projects")).toBe("Projects & Team");
    expect(titleForPath("/clients")).toBe("Clients");
    expect(titleForPath("/websites")).toBe("Websites");
    expect(titleForPath("/seo-dashboard")).toBe("SEO performance");
    expect(titleForPath("/unknown")).toBe("Workspace");
  });
});
