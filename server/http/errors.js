import { randomUUID } from "node:crypto";

export function attachRequestId(req, res, next) {
  const requestId = req.get("x-request-id") || randomUUID();
  res.locals.requestId = requestId;
  res.setHeader("X-Request-Id", requestId);
  next();
}

export function sendError(res, error) {
  const requestId = res.locals.requestId;
  const statusCode = error?.statusCode ?? (error?.type === "entity.too.large" ? 413 : 500);
  const code = error?.code ?? (statusCode >= 500 ? "internal_error" : statusCode === 422 ? "validation_error" : statusCode === 404 ? "not_found" : statusCode === 409 ? "conflict" : statusCode === 403 ? "forbidden" : statusCode === 401 ? "unauthorized" : "request_error");
  if (statusCode >= 500) {
    console.error(JSON.stringify({
      requestId,
      code,
      message: error?.message,
      stack: error?.stack,
    }));
  }
  return res.status(statusCode).json({
    error: statusCode === 500 ? "Internal server error" : (error?.message ?? "Request failed"),
    code,
    requestId,
    ...(error?.issues ? { issues: error.issues } : {}),
  });
}
