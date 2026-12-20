import {
  Bot,
  Building2,
  ClipboardCheck,
  FileBarChart,
  Gauge,
  Globe2,
  KeyRound,
  LayoutDashboard,
  ListChecks,
} from "lucide-react";

const allCompanyRoles = ["admin", "seo_lead", "analyst", "content_writer"];
const leadAndAdmin = ["admin", "seo_lead"];
const auditAndPerformanceRoles = ["admin", "seo_lead", "analyst"];

export const navigationGroups = [
  {
    label: "Workspace",
    items: [
      { label: "Overview", path: "/", icon: LayoutDashboard, roles: allCompanyRoles },
      { label: "Clients", path: "/clients", icon: Building2, roles: allCompanyRoles },
      { label: "Websites", path: "/websites", icon: Globe2, roles: allCompanyRoles },
      { label: "Projects & Team", path: "/projects", icon: Globe2, roles: allCompanyRoles },
    ],
  },
  {
    label: "Intelligence",
    items: [
      { label: "SEO performance", path: "/seo-dashboard", icon: Gauge, roles: auditAndPerformanceRoles },
      { label: "Keywords", path: "/keywords", icon: KeyRound, roles: allCompanyRoles },
      { label: "Technical audits", path: "/audits", icon: ClipboardCheck, roles: auditAndPerformanceRoles },
      { label: "AI analyst", path: "/ai", icon: Bot, roles: allCompanyRoles },
    ],
  },
  {
    label: "Delivery",
    items: [
      { label: "Tasks and alerts", path: "/tasks", icon: ListChecks, roles: allCompanyRoles },
      { label: "Reports", path: "/reports", icon: FileBarChart, roles: leadAndAdmin },
    ],
  },
];

/**
 * @param {string | undefined} role
 */
export function navigationForRole(role) {
  if (!role) return [];
  return navigationGroups
    .map((group) => ({ ...group, items: group.items.filter((item) => item.roles.includes(role)) }))
    .filter((group) => group.items.length);
}

/**
 * @param {string} pathname
 */
export function titleForPath(pathname) {
  const item = navigationGroups.flatMap((group) => group.items).find(({ path }) => path === pathname);
  if (item) return item.label;
  return "Workspace";
}
