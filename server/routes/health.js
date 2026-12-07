import { Router } from "express";

import { prisma } from "../db/prisma.js";

export const healthRouter = Router();

healthRouter.get("/health", (_req, res) => {
  res.json({ status: "ok" });
});

healthRouter.get("/health/ready", async (_req, res) => {
  try {
    await prisma.role.count();
    return res.json({ status: "ready", database: "connected" });
  } catch {
    return res.status(503).json({ status: "degraded", database: "unavailable" });
  }
});
