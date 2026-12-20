import { lazy, Suspense } from "react";
import { Navigate, Route, Routes } from "react-router-dom";

import { AuthProvider } from "../features/auth/AuthProvider.jsx";
import { LoginPage } from "../features/auth/LoginPage.jsx";
import { ProtectedRoute } from "../features/auth/ProtectedRoute.jsx";
import { DashboardPage } from "../features/dashboard/DashboardPage.jsx";
import { WorkspaceProvider } from "../features/workspace/WorkspaceProvider.jsx";
import { AppShell } from "./AppShell.jsx";
import { ToastProvider } from "../components/ui/index.js";

const ProjectsPage = lazy(() => import("../features/projects/ProjectsPage.jsx").then((module) => ({ default: module.ProjectsPage })));
const ClientsPage = lazy(() => import("../features/clients/ClientsPage.jsx").then((module) => ({ default: module.ClientsPage })));
const WebsitesPage = lazy(() => import("../features/websites/WebsitesPage.jsx").then((module) => ({ default: module.WebsitesPage })));
const KeywordPage = lazy(() => import("../features/keywords/KeywordPage.jsx").then((module) => ({ default: module.KeywordPage })));
const SeoDashboardPage = lazy(() => import("../features/seo-dashboard/SeoDashboardPage.jsx").then((module) => ({ default: module.SeoDashboardPage })));
const TechnicalAuditPage = lazy(() => import("../features/audits/TechnicalAuditPage.jsx").then((module) => ({ default: module.TechnicalAuditPage })));
const TasksPage = lazy(() => import("../features/tasks/TasksPage.jsx").then((module) => ({ default: module.TasksPage })));
const ReportsPage = lazy(() => import("../features/reports/ReportsPage.jsx").then((module) => ({ default: module.ReportsPage })));
const AiWorkspacePage = lazy(() => import("../features/ai/AiWorkspacePage.jsx").then((module) => ({ default: module.AiWorkspacePage })));

const allCompanyRoles = ["admin", "seo_lead", "analyst", "content_writer"];
const leadAndAdmin = ["admin", "seo_lead"];
const auditAndPerformanceRoles = ["admin", "seo_lead", "analyst"];

export function App() {
  return (
    <AuthProvider>
      <ToastProvider><Suspense fallback={<main aria-busy="true" className="route-loading" role="status">Loading workspace...</main>}><Routes>
        <Route path="/login" element={<LoginPage />} />
        <Route
          element={
            <ProtectedRoute allowedRoles={allCompanyRoles}>
              <WorkspaceProvider>
                <AppShell />
              </WorkspaceProvider>
            </ProtectedRoute>
          }
        >
          <Route index element={<DashboardPage />} />
          <Route path="projects" element={<ProtectedRoute allowedRoles={allCompanyRoles}><ProjectsPage /></ProtectedRoute>} />
          <Route path="clients" element={<ProtectedRoute allowedRoles={allCompanyRoles}><ClientsPage /></ProtectedRoute>} />
          <Route path="websites" element={<ProtectedRoute allowedRoles={allCompanyRoles}><WebsitesPage /></ProtectedRoute>} />
          <Route path="keywords" element={<ProtectedRoute allowedRoles={allCompanyRoles}><KeywordPage /></ProtectedRoute>} />
          <Route path="seo-dashboard" element={<ProtectedRoute allowedRoles={auditAndPerformanceRoles}><SeoDashboardPage /></ProtectedRoute>} />
          <Route path="audits" element={<ProtectedRoute allowedRoles={auditAndPerformanceRoles}><TechnicalAuditPage /></ProtectedRoute>} />
          <Route path="tasks" element={<ProtectedRoute allowedRoles={allCompanyRoles}><TasksPage /></ProtectedRoute>} />
          <Route path="reports" element={<ProtectedRoute allowedRoles={leadAndAdmin}><ReportsPage /></ProtectedRoute>} />
          <Route path="ai" element={<ProtectedRoute allowedRoles={allCompanyRoles}><AiWorkspacePage /></ProtectedRoute>} />
        </Route>
      </Routes></Suspense></ToastProvider>
    </AuthProvider>
  );
}
