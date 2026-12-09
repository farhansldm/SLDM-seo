import { readdirSync, statSync } from "node:fs";
import { join } from "node:path";
import { describe, expect, it } from "vitest";

import { navigationForRole, titleForPath } from "../../frontend/src/app/navigation.js";

function labelsFor(role) {
  return navigationForRole(role).flatMap((group) => group.items.map((item) => item.label));
}

function pathsFor(role) {
  return navigationForRole(role).flatMap((group) => group.items.map((item) => item.path));
}

describe("role-specific navigation smoke", () => {
  it("gives administrators and SEO leads the full internal company workspace", () => {
    for (const role of ["admin", "seo_lead"]) {
      expect(labelsFor(role)).toEqual(expect.arrayContaining([
        "Overview",
        "Projects & Team",
        "SEO performance",
        "Keywords",
        "Technical audits",
        "AI analyst",
        "Tasks and alerts",
        "Reports",
      ]));
      expect(pathsFor(role)).toEqual(expect.arrayContaining([
        "/",
        "/projects",
        "/seo-dashboard",
        "/keywords",
        "/audits",
        "/ai",
        "/tasks",
        "/reports",
      ]));
      expect(labelsFor(role)).not.toContain("Client portal");
    }
  });

  it("gives analysts audit and performance workspaces without report approval", () => {
    expect(pathsFor("analyst")).toEqual(expect.arrayContaining([
      "/",
      "/projects",
      "/seo-dashboard",
      "/keywords",
      "/audits",
      "/ai",
      "/tasks",
    ]));
    expect(pathsFor("analyst")).not.toContain("/reports");
  });

  it("keeps content writers focused on keywords, AI drafts, projects, and tasks", () => {
    expect(labelsFor("content_writer")).toEqual(expect.arrayContaining([
      "Overview",
      "Projects & Team",
      "Keywords",
      "AI analyst",
      "Tasks and alerts",
    ]));
    expect(labelsFor("content_writer")).not.toContain("SEO performance");
    expect(labelsFor("content_writer")).not.toContain("Technical audits");
    expect(labelsFor("content_writer")).not.toContain("Reports");
  });

  it("resolves breadcrumb titles for every navigable route", () => {
    for (const path of new Set(["/", "/projects", "/seo-dashboard", "/keywords", "/audits", "/ai", "/tasks", "/reports"])) {
      expect(titleForPath(path)).not.toBe("Workspace");
    }
  });
});

describe("production bundle budget in public_html", () => {
  it("keeps the main entry and vendor chunks within agreed size limits", () => {
    const assetsDir = join(process.cwd(), "..", "public_html", "assets");
    let files = [];
    try {
      files = readdirSync(assetsDir).filter((name) => name.endsWith(".js"));
    } catch {
      expect.fail("Production build assets were not found in public_html/assets. Run npm run build inside frontend first.");
    }

    const sizes = Object.fromEntries(files.map((name) => [name, statSync(join(assetsDir, name)).size]));
    const total = Object.values(sizes).reduce((sum, size) => sum + size, 0);
    const largest = Math.max(...Object.values(sizes));

    expect(total).toBeLessThan(2_200_000);
    expect(largest).toBeLessThan(550_000);
    expect(files.some((name) => name.includes("react-vendor"))).toBe(true);
    expect(files.some((name) => name.includes("charts-vendor") || name.includes("LineChart") || name.includes("CartesianGrid"))).toBe(true);
  });
});
