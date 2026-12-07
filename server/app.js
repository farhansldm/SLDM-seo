import cors from "cors";
import express from "express";
import path from "node:path";
import { fileURLToPath } from "node:url";

import { createAuthRouter } from "./routes/auth.js";
import { healthRouter } from "./routes/health.js";
import { createKeywordRouter } from "./routes/keywords.js";
import { createSeoDashboardRouter } from "./routes/seoDashboard.js";
import { createAuditRouter } from "./routes/audits.js";
import { createClientRouter } from "./routes/clients.js";
import { createWebsiteRouter } from "./routes/websites.js";
import { createTaskRouter } from "./routes/tasks.js";
import { createReportRouter } from "./routes/reports.js";
import { createAiRouter } from "./routes/ai.js";
import { env } from "./config/env.js";
import { attachRequestId, sendError } from "./http/errors.js";
import { apiSecurityHeaders, corsOptions, enforceHttps, spaSecurityHeaders } from "./middleware/security.js";

const projectRoot = path.resolve(path.dirname(fileURLToPath(import.meta.url)), "..");
const distDirectory = path.join(projectRoot, "dist");

export function createApp(options = {}) {
  const app = express();

  app.disable("x-powered-by");
  if (env.TRUST_PROXY) app.set("trust proxy", 1);
  app.use(attachRequestId);
  app.use(enforceHttps);

  app.use("/api", apiSecurityHeaders);
  app.use("/api", cors(corsOptions()));
  app.use("/api", express.json({ limit: env.JSON_BODY_LIMIT }));

  app.use("/api/v1", healthRouter);
  app.use("/api/v1/auth", createAuthRouter(options));
  app.use("/api/v1", createClientRouter(options));
  app.use("/api/v1", createWebsiteRouter(options));
  app.use("/api/v1", createKeywordRouter(options));
  app.use("/api/v1", createSeoDashboardRouter(options));
  app.use("/api/v1", createAuditRouter(options));
  app.use("/api/v1", createTaskRouter(options));
  app.use("/api/v1", createReportRouter(options));
  app.use("/api/v1", createAiRouter(options));

  app.use("/api", (req, res) => {
    res.status(404).json({ error: "Not found", path: req.path });
  });

  if (env.NODE_ENV === "production") {
    app.use(spaSecurityHeaders);
    app.use(express.static(distDirectory, { index: false, maxAge: "1h" }));
    app.get("/{*splat}", (_req, res) => {
      res.sendFile(path.join(distDirectory, "index.html"));
    });
  } else {
    app.use(apiSecurityHeaders);
    app.use((req, res) => {
      res.status(404).json({ error: "Not found", path: req.path });
    });
  }

  app.use((error, _req, res, next) => {
    void next;
    return sendError(res, error);
  });

  return app;
}
