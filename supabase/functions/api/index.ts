import { createDatabaseClient } from "./_shared/auth.ts";
import { corsHeaders, fail, json } from "./_shared/http.ts";
import { authRoutes } from "./auth.ts";
import { clientRoutes } from "./clients.ts";
import { websiteRoutes } from "./websites.ts";
import { keywordRoutes } from "./keywords.ts";
import { dashboardRoutes } from "./dashboard.ts";
import { auditRoutes } from "./audits.ts";
import { taskRoutes } from "./operations.ts";
import { aiRoutes, reportRoutes } from "./reports-ai.ts";

function apiPath(req: Request) {
  const pathname = new URL(req.url).pathname;
  const normalized = pathname.replace(/^.*\/api(?=\/|$)/, "");
  return normalized || "/";
}

function createTextPdf(text: string) {
  const escapePdf = (value: string) =>
    value
      .replaceAll("\\", "\\\\")
      .replaceAll("(", "\\(")
      .replaceAll(")", "\\)");
  const lines = text
    .split(/\r?\n/)
    .flatMap((line) => {
      if (!line) return [""];
      const wrapped = line.match(/.{1,82}(?:\s|$)/g);
      return wrapped?.map((part) => part.trim()) ?? [line];
    })
    .slice(0, 40);
  const commands = ["BT", "/F1 11 Tf", "48 744 Td", "16 TL"];
  lines.forEach((line, index) =>
    commands.push(`${index ? "T* " : ""}(${escapePdf(line)}) Tj`),
  );
  commands.push("ET");
  const stream = commands.join("\n");
  const objects = [
    "<< /Type /Catalog /Pages 2 0 R >>",
    "<< /Type /Pages /Kids [3 0 R] /Count 1 >>",
    "<< /Type /Page /Parent 2 0 R /MediaBox [0 0 612 792] /Resources << /Font << /F1 4 0 R >> >> /Contents 5 0 R >>",
    "<< /Type /Font /Subtype /Type1 /BaseFont /Helvetica >>",
    `<< /Length ${new TextEncoder().encode(stream).length} >>\nstream\n${stream}\nendstream`,
  ];
  let pdf = "%PDF-1.4\n";
  const offsets = [0];
  objects.forEach((object, index) => {
    offsets.push(new TextEncoder().encode(pdf).length);
    pdf += `${index + 1} 0 obj\n${object}\nendobj\n`;
  });
  const xrefOffset = new TextEncoder().encode(pdf).length;
  pdf += `xref\n0 ${objects.length + 1}\n0000000000 65535 f \n`;
  pdf += offsets
    .slice(1)
    .map((offset) => `${String(offset).padStart(10, "0")} 00000 n \n`)
    .join("");
  pdf += `trailer\n<< /Size ${objects.length + 1} /Root 1 0 R >>\nstartxref\n${xrefOffset}\n%%EOF`;
  return new TextEncoder().encode(pdf);
}

Deno.serve(async (req) => {
  if (req.method === "OPTIONS")
    return new Response(null, { status: 204, headers: corsHeaders });
  try {
    const path = apiPath(req);
    if (req.method === "GET" && path === "/health")
      return json({ status: "ok", runtime: "supabase-edge" });
    const db = createDatabaseClient();
    const result =
      (await authRoutes(req, path, db)) ??
      (await clientRoutes(req, path, db)) ??
      (await websiteRoutes(req, path, db)) ??
      (await keywordRoutes(req, path, db)) ??
      (await dashboardRoutes(req, path, db)) ??
      (await auditRoutes(req, path, db)) ??
      (await taskRoutes(req, path, db)) ??
      (await reportRoutes(req, path, db)) ??
      (await aiRoutes(req, path, db));
    if (!result) return json({ error: "Not found", path }, 404);
    if (result.contentType) {
      const isReportDownload = /^\/reports\/[^/]+\/download$/.test(path);
      const responseHeaders = {
        ...corsHeaders,
        "Content-Type": result.contentType,
        ...(result.headers ?? {}),
      };
      if (isReportDownload) {
        responseHeaders["Content-Type"] = "application/pdf";
        responseHeaders["Content-Disposition"] = String(
          responseHeaders["Content-Disposition"] ??
            "attachment; filename=seo-report.pdf",
        ).replace(/\.txt"?$/, '.pdf"');
        return new Response(createTextPdf(String(result.payload)), {
          status: result.status,
          headers: responseHeaders,
        });
      }
      return new Response(String(result.payload), {
        status: result.status,
        headers: responseHeaders,
      });
    }
    return json(result.payload, result.status);
  } catch (error) {
    return fail(error);
  }
});
