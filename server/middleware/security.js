import { env } from "../config/env.js";

function commonHeaders() {
  const headers = {
    "Cross-Origin-Resource-Policy": "same-site",
    "Referrer-Policy": "strict-origin-when-cross-origin",
    "X-Content-Type-Options": "nosniff",
    "X-Frame-Options": "DENY",
  };
  if (env.NODE_ENV === "production") {
    headers["Strict-Transport-Security"] = "max-age=31536000; includeSubDomains";
  }
  return headers;
}

export function apiSecurityHeaders(_req, res, next) {
  res.set({
    ...commonHeaders(),
    "Cache-Control": "no-store, no-cache, must-revalidate, private",
    "Content-Security-Policy": "default-src 'none'; frame-ancestors 'none'",
    "Pragma": "no-cache",
    "Referrer-Policy": "no-referrer",
  });
  next();
}

export function spaSecurityHeaders(_req, res, next) {
  const supabaseOrigin = (() => {
    try { return new URL(env.SUPABASE_URL).origin; } catch { return ""; }
  })();
  const connectSources = ["'self'", supabaseOrigin, "https://*.supabase.co", "wss://*.supabase.co"].filter(Boolean).join(" ");
  res.set({
    ...commonHeaders(),
    "Content-Security-Policy": [
      "default-src 'self'",
      "script-src 'self'",
      "style-src 'self' 'unsafe-inline'",
      "img-src 'self' data: blob: https:",
      `connect-src ${connectSources}`,
      "font-src 'self' data:",
      "object-src 'none'",
      "base-uri 'self'",
      "frame-ancestors 'none'",
    ].join("; "),
  });
  next();
}

export const securityHeaders = apiSecurityHeaders;

export function enforceHttps(req, res, next) {
  if (!env.FORCE_HTTPS || env.NODE_ENV !== "production") return next();
  const forwardedProto = req.get("x-forwarded-proto")?.split(",")[0]?.trim().toLowerCase();
  const isHttps = req.secure || forwardedProto === "https";
  if (isHttps) return next();
  if (req.method === "GET" || req.method === "HEAD") {
    const host = req.get("host");
    if (host) return res.redirect(301, `https://${host}${req.originalUrl}`);
  }
  return res.status(403).json({ error: "HTTPS is required" });
}

export function corsOptions() {
  const origins = env.CORS_ORIGINS.split(",").map((origin) => origin.trim()).filter(Boolean);
  return {
    origin(origin, callback) {
      if (!origin || origins.includes(origin)) return callback(null, true);
      const error = new Error("Origin is not allowed by CORS policy");
      error.statusCode = 403;
      return callback(error);
    },
    methods: ["GET", "POST", "PUT", "PATCH", "DELETE", "OPTIONS"],
    allowedHeaders: ["Authorization", "Content-Type"],
    credentials: true,
    maxAge: 86400,
  };
}
