import { Router } from "express";

import { SupabaseAuthProvider } from "../auth/supabase.js";
import { authenticate } from "../middleware/authenticate.js";
import { requireAnyPermission } from "../middleware/requirePermission.js";
import { PrismaSeoDashboardRepository } from "../repositories/seoDashboardRepository.js";
import { PrismaUserRepository } from "../repositories/userRepository.js";
import { sendError } from "../http/errors.js";
import { SeoDashboardService } from "../services/seoDashboardService.js";

function handleError(res, error) {
  return sendError(res, error);
}

export function createSeoDashboardRouter({
  userRepository = new PrismaUserRepository(),
  seoDashboardRepository = new PrismaSeoDashboardRepository(),
  authProvider = new SupabaseAuthProvider(),
  seoDashboardService,
} = {}) {
  const router = Router();
  const service = seoDashboardService ?? new SeoDashboardService(seoDashboardRepository);
  const canViewDashboard = requireAnyPermission(
    "dashboard:view_own_safe",
    "website:manage_all",
    "website:manage_assigned",
    "website:view_assigned",
    "website:view_own_safe",
  );

  router.use(authenticate(userRepository, authProvider));
  router.use(canViewDashboard);

  router.get("/websites/:websiteId/seo-dashboard", async (req, res) => {
    try {
      return res.json(await service.getWebsiteDashboard(req.auth, req.params.websiteId));
    } catch (error) {
      return handleError(res, error);
    }
  });

  router.get("/websites/:websiteId/seo-dashboard/summary", async (req, res) => {
    try {
      return res.json(await service.getWebsiteSummary(req.auth, req.params.websiteId));
    } catch (error) {
      return handleError(res, error);
    }
  });

  router.get("/websites/:websiteId/seo-dashboard/traffic-trend", async (req, res) => {
    try {
      return res.json(await service.getTrafficTrend(req.auth, req.params.websiteId));
    } catch (error) {
      return handleError(res, error);
    }
  });

  return router;
}
