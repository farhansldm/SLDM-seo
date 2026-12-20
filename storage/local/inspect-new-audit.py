import json
import sqlite3

db = sqlite3.connect(r"d:\SLDM\SLDM-seo\storage\local\sldm-dev.sqlite")
db.row_factory = sqlite3.Row
run = "a5060a92-f4ad-4d9b-beb0-d7541a8dec7c"
audit = db.execute("SELECT status, health_score, pages_crawled, issues_medium, issues_low, diagnostics_json FROM audit_runs WHERE id = ?", (run,)).fetchone()
print("AUDIT", dict(audit))
for page in db.execute("SELECT url, title, h1, word_count, canonical_url, canonical_status, is_client_rendered, issues_json FROM crawled_pages WHERE audit_run_id = ? ORDER BY url", (run,)):
    issues = json.loads(page["issues_json"] or "[]")
    print("PAGE", page["url"])
    print("  title=", page["title"])
    print("  h1=", page["h1"], "words=", page["word_count"], "canon=", page["canonical_status"], page["canonical_url"], "spa=", page["is_client_rendered"])
    for issue in issues:
        print("  ISSUE", issue.get("checkType"), issue.get("severity"), issue.get("description"))
