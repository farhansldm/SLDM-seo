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
  const lines = text.split(/\r?\n/).flatMap((line) => {
    if (!line) return [""];
    const wrapped = line.match(/.{1,90}(?:\s|$)/g);
    return wrapped?.map((part) => part.trim()) ?? [line];
  });
  const pageSize = 46;
  const chunks: string[][] = [];
  for (let index = 0; index < Math.max(lines.length, 1); index += pageSize) {
    chunks.push(lines.slice(index, index + pageSize));
  }
  const fontId = 3;
  const objects = new Map<number, string>();
  const pageIds = chunks.map((_, index) => 4 + index * 2);
  const contentIds = chunks.map((_, index) => 5 + index * 2);
  objects.set(1, "<< /Type /Catalog /Pages 2 0 R >>");
  objects.set(2, `<< /Type /Pages /Kids [${pageIds.map((id) => `${id} 0 R`).join(" ")}] /Count ${chunks.length} >>`);
  objects.set(fontId, "<< /Type /Font /Subtype /Type1 /BaseFont /Helvetica >>");
  chunks.forEach((chunk, index) => {
    const commands = ["BT", "/F1 11 Tf", "48 760 Td", "14 TL"];
    chunk.forEach((line, lineIndex) => commands.push(`${lineIndex ? "T* " : ""}(${escapePdf(line)}) Tj`));
    commands.push("ET");
    const stream = commands.join("\n");
    objects.set(pageIds[index], `<< /Type /Page /Parent 2 0 R /MediaBox [0 0 612 792] /Resources << /Font << /F1 ${fontId} 0 R >> >> /Contents ${contentIds[index]} 0 R >>`);
    objects.set(contentIds[index], `<< /Length ${new TextEncoder().encode(stream).length} >>\nstream\n${stream}\nendstream`);
  });
  const size = Math.max(...objects.keys()) + 1;
  let pdf = "%PDF-1.4\n";
  const offsets = [0];
  for (let id = 1; id < size; id += 1) {
    offsets.push(new TextEncoder().encode(pdf).length);
    pdf += `${id} 0 obj\n${objects.get(id)}\nendobj\n`;
  }
  const xrefOffset = new TextEncoder().encode(pdf).length;
  pdf += `xref\n0 ${size}\n0000000000 65535 f \n`;
  pdf += offsets.slice(1).map((offset) => `${String(offset).padStart(10, "0")} 00000 n \n`).join("");
  pdf += `trailer\n<< /Size ${size} /Root 1 0 R >>\nstartxref\n${xrefOffset}\n%%EOF`;
  return new TextEncoder().encode(pdf);
}

Deno.serve(async (req) => {
  const requestId = req.headers.get("x-request-id") ?? crypto.randomUUID();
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
    return fail(error, requestId);
  }
});
