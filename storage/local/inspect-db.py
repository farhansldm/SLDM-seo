import sqlite3

db = sqlite3.connect(r"d:\SLDM\SLDM-seo\storage\local\sldm-dev.sqlite")
db.row_factory = sqlite3.Row
print("audit_runs cols", [r[1] for r in db.execute("PRAGMA table_info(audit_runs)")])
print("crawled_pages cols", [r[1] for r in db.execute("PRAGMA table_info(crawled_pages)")])
print("projects cols", [r[1] for r in db.execute("PRAGMA table_info(projects)")])
runs = db.execute("SELECT * FROM audit_runs ORDER BY created_at DESC LIMIT 5").fetchall()
for run in runs:
    print("RUN", {k: run[k] for k in run.keys() if k != "summary_json"})
print("pages", db.execute("SELECT COUNT(*) FROM crawled_pages").fetchone()[0])
print("metrics", db.execute("SELECT COUNT(*) FROM page_metrics").fetchone()[0])
print("gsc", db.execute("SELECT COUNT(*) FROM gsc_page_query_snapshots").fetchone()[0])
print("rank sources", [dict(r) for r in db.execute("SELECT source, COUNT(*) AS n FROM keyword_rankings GROUP BY source")])
print("keywords", [dict(r) for r in db.execute("SELECT keyword, device, location, source FROM tracked_keywords")])
print("competitors", [dict(r) for r in db.execute("SELECT id, name, domain, priority FROM competitors")])
row = db.execute("SELECT gsc_property_uri, gsc_oauth_tokens_enc FROM projects").fetchone()
print("gsc project", None if row is None else {"uri": row[0], "token": bool(row[1])})
