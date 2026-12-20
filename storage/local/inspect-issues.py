import json
import sqlite3

db = sqlite3.connect(r"d:\SLDM\SLDM-seo\storage\local\sldm-dev.sqlite")
db.row_factory = sqlite3.Row
run = "108962e5-5195-42f2-af9d-a187e76c3239"
for page in db.execute("SELECT url, title, h1, word_count, canonical_url, canonical_status, is_client_rendered, issues_json FROM crawled_pages WHERE audit_run_id = ?", (run,)):
    issues = json.loads(page["issues_json"] or "[]")
    print("PAGE", page["url"], "words", page["word_count"], "h1", page["h1"], "canon", page["canonical_status"], page["canonical_url"], "spa", page["is_client_rendered"])
    for issue in issues:
        print(" ", issue.get("checkType"), issue.get("severity"), issue.get("description"))
