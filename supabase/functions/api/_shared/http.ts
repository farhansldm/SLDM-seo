export class HttpError extends Error {
  status: number;
  details?: unknown;

  constructor(status: number, message: string, details?: unknown) {
    super(message);
    this.status = status;
    this.details = details;
  }
}

const allowedOrigin = (globalThis as { Deno?: { env?: { get?: (key: string) => string | undefined } } }).Deno?.env?.get?.("ALLOWED_ORIGIN")?.trim() || "*";

export const corsHeaders = {
  "Access-Control-Allow-Origin": allowedOrigin,
  "Access-Control-Allow-Headers":
    "authorization, x-client-info, apikey, content-type",
  "Access-Control-Allow-Methods": "GET, POST, PATCH, DELETE, OPTIONS",
};

export function json(
  data: unknown,
  status = 200,
  extraHeaders: Record<string, string> = {},
) {
  return new Response(JSON.stringify(data), {
    status,
    headers: {
      ...corsHeaders,
      "Content-Type": "application/json",
      "Cache-Control": "no-store",
      "X-Content-Type-Options": "nosniff",
      "X-Frame-Options": "DENY",
      "Referrer-Policy": "strict-origin-when-cross-origin",
      ...extraHeaders,
    },
  });
}

function errorCode(status: number) {
  if (status >= 500) return "internal_error";
  if (status === 422) return "validation_error";
  if (status === 404) return "not_found";
  if (status === 409) return "conflict";
  if (status === 403) return "forbidden";
  if (status === 401) return "unauthorized";
  return "request_error";
}

export function fail(error: unknown, requestId = crypto.randomUUID()) {
  const headers = { "X-Request-Id": requestId };
  if (error instanceof HttpError) {
    if (error.status >= 500) {
      console.error(JSON.stringify({ requestId, code: "internal_error", message: error.message }));
    }
    return json(
      {
        error: error.status === 500 ? "Internal server error" : error.message,
        code: errorCode(error.status),
        requestId,
        ...(error.details ? { issues: error.details } : {}),
      },
      error.status,
      headers,
    );
  }
  console.error(JSON.stringify({
    requestId,
    code: "internal_error",
    message: error instanceof Error ? error.message : String(error),
    stack: error instanceof Error ? error.stack : undefined,
  }));
  return json({ error: "Internal server error", code: "internal_error", requestId }, 500, headers);
}

export async function body(req: Request) {
  try {
    return (await req.json()) as Record<string, unknown>;
  } catch {
    throw new HttpError(422, "Invalid JSON request body");
  }
}

export function requiredString(
  value: unknown,
  field: string,
  min = 1,
  max = 250,
) {
  if (
    typeof value !== "string" ||
    value.trim().length < min ||
    value.trim().length > max
  ) {
    throw new HttpError(422, "Invalid request", [
      { field, message: `Must contain ${min}-${max} characters` },
    ]);
  }
  return value.trim();
}
