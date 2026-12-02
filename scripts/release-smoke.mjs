import puppeteer from "puppeteer";

const baseUrl = process.env.SMOKE_BASE_URL ?? "http://127.0.0.1:5173";
const email = process.env.SMOKE_EMAIL;
const password = process.env.SMOKE_PASSWORD;
const routes = ["/", "/clients", "/websites", "/keywords", "/seo-dashboard", "/audits", "/tasks", "/reports", "/ai"];

if (!email || !password) {
  throw new Error("SMOKE_EMAIL and SMOKE_PASSWORD are required");
}

const browser = await puppeteer.launch({ headless: true, args: ["--no-sandbox"] });
const page = await browser.newPage();
const failures = [];

page.on("console", (message) => {
  if (message.type() === "error") failures.push(`console: ${message.text()}`);
});
page.on("pageerror", (error) => failures.push(`page: ${error.message}`));
page.on("response", (response) => {
  const url = response.url();
  if (response.status() >= 400 && (url.includes("supabase.co") || url.includes("/api/"))) {
    failures.push(`http ${response.status()}: ${url}`);
  }
});

try {
  await page.goto(`${baseUrl}/login`, { waitUntil: "networkidle2" });
  await page.type('input[type="email"]', email);
  await page.type('input[type="password"]', password);
  await Promise.all([
    page.click('button[type="submit"]'),
    page.waitForFunction(() => window.location.pathname !== "/login", { timeout: 30_000 }),
  ]);

  for (const route of routes) {
    await page.goto(`${baseUrl}${route}`, { waitUntil: "networkidle2", timeout: 30_000 });
    const result = await page.evaluate(() => ({
      title: document.querySelector("h1")?.textContent?.trim() ?? document.title,
      text: document.body.innerText.slice(0, 500),
      path: window.location.pathname,
    }));
    if (result.path === "/login") failures.push(`${route}: redirected to login`);
    if (/internal server error|invalid or expired|unable to reach the server/i.test(result.text)) {
      failures.push(`${route}: visible application error`);
    }
    console.log(`${route} -> ${result.path} :: ${result.title}`);
  }
} finally {
  await browser.close();
}

const uniqueFailures = [...new Set(failures)];
if (uniqueFailures.length) {
  console.error(uniqueFailures.join("\n"));
  process.exitCode = 1;
} else {
  console.log("Authenticated UI smoke test passed.");
}
