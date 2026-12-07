import "dotenv/config";

const email = process.env.SMOKE_EMAIL;
const password = process.env.SMOKE_PASSWORD;
const supabaseUrl = process.env.VITE_SUPABASE_URL;
const anonKey = process.env.VITE_SUPABASE_ANON_KEY;
const apiBase = process.env.VITE_API_BASE_URL;

if (!email || !password) throw new Error("SMOKE_EMAIL and SMOKE_PASSWORD are required");

const loginResponse = await fetch(`${supabaseUrl}/auth/v1/token?grant_type=password`, {
  method: "POST",
  headers: { apikey: anonKey, "Content-Type": "application/json" },
  body: JSON.stringify({ email, password }),
});
if (!loginResponse.ok) throw new Error(`Supabase login failed (${loginResponse.status})`);
const session = await loginResponse.json();
const headers = { Authorization: `Bearer ${session.access_token}`, apikey: anonKey };

async function request(path, options = {}) {
  let response;
  for (let attempt = 0; attempt < 2; attempt += 1) {
    try {
      response = await fetch(`${apiBase}${path}`, {
        ...options,
        headers: { ...headers, ...(options.body ? { "Content-Type": "application/json" } : {}), ...options.headers },
      });
      break;
    } catch (error) {
      if ((options.method ?? "GET") !== "GET" || attempt === 1) throw new Error(`${options.method ?? "GET"} ${path} failed: ${error.message}`);
      await new Promise((resolve) => setTimeout(resolve, 750));
    }
  }
  const type = response.headers.get("content-type") ?? "";
  const payload = type.includes("application/json") ? await response.json() : await response.arrayBuffer();
  if (!response.ok) throw new Error(`${options.method ?? "GET"} ${path} failed (${response.status}): ${JSON.stringify(payload)}`);
  return { payload, type, status: response.status };
}

const created = {};
try {
  const me = (await request("/auth/me")).payload.user;
  if (me.role !== "admin") throw new Error(`Expected admin, received ${me.role}`);

  const suffix = Date.now().toString(36);
  created.client = (await request("/clients", {
    method: "POST",
    body: JSON.stringify({ companyName: `Release QA ${suffix}`, status: "active" }),
  })).payload.client;
  await request(`/clients/${created.client.id}/contacts`, { method: "POST", body: JSON.stringify({ name: "QA Contact", email: `qa-${suffix}@example.com`, isPrimary: true }) });
  await request(`/clients/${created.client.id}/notes`, { method: "POST", body: JSON.stringify({ note: "Automated release validation" }) });
  await request(`/clients/${created.client.id}`);
  await request("/team-members");

  created.website = (await request(`/clients/${created.client.id}/websites`, {
    method: "POST",
    body: JSON.stringify({ domain: "https://example.com", status: "active", targetLocations: ["Australia"], targetSearchEngines: ["google"], isMock: false }),
  })).payload.website;
  await request(`/websites/${created.website.id}`, { method: "PATCH", body: JSON.stringify({ cms: "Test CMS", businessCategory: "Quality assurance" }) });
  const competitor = (await request(`/websites/${created.website.id}/competitors`, { method: "POST", body: JSON.stringify({ domain: `competitor-${suffix}.example.com`, name: "QA Competitor" }) })).payload.competitor;
  await request(`/competitors/${competitor.id}`, { method: "PATCH", body: JSON.stringify({ priority: "high" }) });
  await request(`/competitors/${competitor.id}`, { method: "DELETE" });

  await request("/keywords/research", { method: "POST", body: JSON.stringify({ seed: "seo testing", location: "Australia" }) });
  const keywordResponse = (await request(`/websites/${created.website.id}/keywords`, { method: "POST", body: JSON.stringify({ keyword: "seo release testing", source: "release_smoke" }) })).payload;
  const keyword = keywordResponse?.keyword ?? keywordResponse;
  await request(`/keywords/${keyword.id}`, { method: "PATCH", body: JSON.stringify({ intent: "commercial" }) });
  await request(`/websites/${created.website.id}/keywords/generate-rankings`, { method: "POST", body: JSON.stringify({ days: 30 }) });
  await request(`/websites/${created.website.id}/keywords`);
  await request(`/keywords/${keyword.id}`, { method: "DELETE" });

  await request(`/websites/${created.website.id}/seo-dashboard`);
  const audit = (await request(`/websites/${created.website.id}/audits/run`, { method: "POST" })).payload.run;
  const auditDetail = (await request(`/audits/${audit.id}`)).payload;
  if (!auditDetail.summary?.checks || !Array.isArray(auditDetail.run?.crawledUrls?.[0]?.checks)) throw new Error("Audit detail contract is incomplete");

  const task = (await request("/tasks", { method: "POST", body: JSON.stringify({ clientId: created.client.id, websiteId: created.website.id, title: "Release QA task", priority: "medium" }) })).payload.task;
  await request(`/tasks/${task.id}`, { method: "PATCH", body: JSON.stringify({ status: "in_progress" }) });
  await request(`/tasks/${task.id}/comments`, { method: "POST", body: JSON.stringify({ comment: "Validated" }) });
  await request(`/tasks/${task.id}/attachments`, { method: "POST", body: JSON.stringify({ fileUrl: "https://example.com/qa.txt" }) });
  await request(`/tasks/${task.id}`, { method: "DELETE" });

  const report = (await request("/reports", { method: "POST", body: JSON.stringify({ clientId: created.client.id, title: "Release QA report", summary: "Automated report validation", periodStart: "2026-10-01", periodEnd: "2026-10-31" }) })).payload.report;
  if (report.client?.companyName !== created.client.companyName || !Array.isArray(report.reportData?.performance?.trend)) throw new Error("Report response contract is incomplete");
  await request(`/reports/${report.id}/pdf`, { method: "POST" });
  await request(`/reports/${report.id}/approve`, { method: "PATCH" });
  const download = await request(`/reports/${report.id}/download`);
  if (!download.type.includes("application/pdf")) throw new Error(`Report download is not a PDF: ${download.type}`);
  const pdfText = new TextDecoder().decode(download.payload);
  if (!pdfText.startsWith("%PDF-") || !pdfText.includes("%%EOF")) throw new Error("Report download does not contain a valid PDF envelope");

  await request("/ai/workflows");
  await request("/ai/generate", { method: "POST", body: JSON.stringify({ type: "audit_summary", clientId: created.client.id, websiteId: created.website.id, instructions: "Release validation" }) });

  console.log("Authenticated API workflow smoke test passed.");
} finally {
  if (created.client) {
    await request(`/clients/${created.client.id}`, { method: "DELETE" }).catch((error) => console.error(`Cleanup failed: ${error.message}`));
  }
}
