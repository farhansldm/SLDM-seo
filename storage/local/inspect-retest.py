import json
import re
import sqlite3
import urllib.request

headers = {
    "User-Agent": "Mozilla/5.0 (Windows NT 10.0; Win64; x64) AppleWebKit/537.36 (KHTML, like Gecko) Chrome/131.0.0.0 Safari/537.36",
    "Accept": "text/html,application/xhtml+xml,application/xml;q=0.9,*/*;q=0.8",
}
paths = ["/", "/about", "/services", "/contact", "/terms-&-conditions"]
for path in paths:
    url = "https://rrcw.com.au" + path
    req = urllib.request.Request(url, headers=headers)
    with urllib.request.urlopen(req, timeout=30) as res:
        html = res.read().decode("utf-8", "replace")
        final = res.geturl()
        status = res.status
    title = re.search(r"<title[^>]*>(.*?)</title>", html, re.I | re.S)
    h1 = re.findall(r"<h1[^>]*>(.*?)</h1>", html, re.I | re.S)
    canon = re.search(r'rel=["\']canonical["\'][^>]*href=["\']([^"\']+)', html, re.I)
    if not canon:
        canon = re.search(r'href=["\']([^"\']+)["\'][^>]*rel=["\']canonical["\']', html, re.I)
    desc = re.search(r'name=["\']description["\'][^>]*content=["\']([^"\']*)', html, re.I)
    text = re.sub(r"<script[\s\S]*?</script>", " ", html, flags=re.I)
    text = re.sub(r"<style[\s\S]*?</style>", " ", text, flags=re.I)
    text = re.sub(r"<[^>]+>", " ", text)
    words = [w for w in text.split() if w.strip()]
    print("PAGE", path, "status", status, "final", final, "len", len(html), "words", len(words))
    print("  title", title.group(1).strip() if title else None)
    print("  h1", [re.sub("<[^>]+>", "", item).strip() for item in h1[:3]])
    print("  canonical", canon.group(1) if canon else None)
    print("  desc", (desc.group(1)[:120] if desc else None))
    print("  root", bool(re.search(r'id=["\'](?:root|app|__next)["\']', html)))
    print("  next_data", "__NEXT_DATA__" in html, "self.__next_f", "self.__next_f" in html)

db = sqlite3.connect(r"d:\SLDM\SLDM-seo\storage\local\sldm-dev.sqlite")
db.row_factory = sqlite3.Row
print("TABLES", [r[0] for r in db.execute("SELECT name FROM sqlite_master WHERE type='table' ORDER BY 1")])
runs = db.execute("SELECT id, status, pages_crawled, health_score, created_at FROM audit_runs ORDER BY created_at DESC LIMIT 3").fetchall()
print("RUNS", [dict(r) for r in runs])
if runs:
    run_id = runs[0]["id"]
    pages = db.execute("SELECT url, status_code, title, word_count, h1, canonical_url FROM crawled_pages WHERE audit_run_id = ?", (run_id,)).fetchall()
    print("CRAWLED")
    for page in pages:
        print(" ", dict(page))
    issues = db.execute(
        "SELECT p.url, i.check_type, i.severity, i.description FROM audit_issues i JOIN crawled_pages p ON p.id = i.page_id WHERE i.audit_run_id = ? ORDER BY p.url, i.severity",
        (run_id,),
    ).fetchall()
    print("ISSUES", len(issues))
    for issue in issues:
        print(" ", issue["url"], issue["check_type"], issue["severity"], issue["description"][:140])
print("KEYWORDS", [dict(r) for r in db.execute("SELECT keyword, device, location, source FROM tracked_keywords").fetchall()])
print("COMPETITORS", [dict(r) for r in db.execute("SELECT id, name, domain, priority FROM competitors").fetchall()])
print("PROJECTS", [dict(r) for r in db.execute("SELECT id, name, domain FROM projects").fetchall()])
