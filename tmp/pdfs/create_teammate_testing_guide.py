from pathlib import Path
from textwrap import wrap

from reportlab.lib.colors import HexColor, white
from reportlab.lib.pagesizes import A4
from reportlab.pdfbase.pdfmetrics import stringWidth
from reportlab.pdfgen import canvas


ROOT = Path(r"D:\SLDM\SLDM-seo")
OUTPUT = ROOT / "output" / "pdf" / "SLDM-SEO-Teammate-Visual-Testing-Guide.pdf"
OUTPUT.parent.mkdir(parents=True, exist_ok=True)

W, H = A4
M = 42

INK = HexColor("#18272B")
MUTED = HexColor("#617174")
TEAL = HexColor("#147C82")
TEAL_DARK = HexColor("#0E555A")
MINT = HexColor("#DDF0EC")
CORAL = HexColor("#D7604B")
CORAL_SOFT = HexColor("#F8E4DE")
GOLD = HexColor("#D5A12E")
GOLD_SOFT = HexColor("#FAF0D2")
BLUE = HexColor("#356DA4")
BLUE_SOFT = HexColor("#E4EEF7")
PAPER = HexColor("#F7F8F5")
LINE = HexColor("#D8DEDB")
GREEN = HexColor("#33815B")
RED = HexColor("#B53E3E")


def lines_for(text, size, width, font="Helvetica"):
    words = str(text).split()
    lines, current = [], ""
    for word in words:
        candidate = f"{current} {word}".strip()
        if stringWidth(candidate, font, size) <= width:
            current = candidate
        else:
            if current:
                lines.append(current)
            current = word
    if current:
        lines.append(current)
    return lines or [""]


def text(c, value, x, y, size=10, color=INK, font="Helvetica", width=None, leading=None):
    c.setFillColor(color)
    c.setFont(font, size)
    leading = leading or size * 1.35
    rows = lines_for(value, size, width, font) if width else [str(value)]
    for row in rows:
        c.drawString(x, y, row)
        y -= leading
    return y


def page_base(c, page_no, section):
    c.setFillColor(PAPER)
    c.rect(0, 0, W, H, fill=1, stroke=0)
    c.setFillColor(TEAL_DARK)
    c.rect(0, H - 9, W, 9, fill=1, stroke=0)
    c.setFont("Helvetica-Bold", 8)
    c.setFillColor(TEAL_DARK)
    c.drawString(M, H - 27, "SLDM SEO PLATFORM")
    c.setFont("Helvetica", 8)
    c.setFillColor(MUTED)
    c.drawRightString(W - M, H - 27, section.upper())
    c.setStrokeColor(LINE)
    c.line(M, 34, W - M, 34)
    c.setFont("Helvetica", 8)
    c.setFillColor(MUTED)
    c.drawString(M, 20, "Teammate end-to-end testing guide")
    c.drawRightString(W - M, 20, f"{page_no} / 10")


def page_title(c, eyebrow, title, subtitle, y=772):
    c.setFillColor(TEAL)
    c.setFont("Helvetica-Bold", 9)
    c.drawString(M, y, eyebrow.upper())
    c.setFillColor(INK)
    c.setFont("Helvetica-Bold", 25)
    c.drawString(M, y - 32, title)
    return text(c, subtitle, M, y - 54, 10.5, MUTED, width=W - 2 * M, leading=14)


def rounded(c, x, y, w, h, fill=white, stroke=LINE, radius=8):
    c.setFillColor(fill)
    c.setStrokeColor(stroke)
    c.setLineWidth(0.8)
    c.roundRect(x, y, w, h, radius, fill=1, stroke=1)


def pill(c, label, x, y, fill, color=INK, width=None):
    width = width or stringWidth(label, "Helvetica-Bold", 8) + 18
    c.setFillColor(fill)
    c.roundRect(x, y, width, 20, 10, fill=1, stroke=0)
    c.setFillColor(color)
    c.setFont("Helvetica-Bold", 8)
    c.drawCentredString(x + width / 2, y + 6.5, label)
    return width


def number_badge(c, number, x, y, color=TEAL):
    c.setFillColor(color)
    c.circle(x, y, 12, fill=1, stroke=0)
    c.setFillColor(white)
    c.setFont("Helvetica-Bold", 10)
    c.drawCentredString(x, y - 3.5, str(number))


def card(c, x, y, w, h, title, body, accent=TEAL, label=None):
    rounded(c, x, y, w, h, white, LINE)
    c.setFillColor(accent)
    c.rect(x, y, 5, h, fill=1, stroke=0)
    if label:
        pill(c, label, x + 15, y + h - 29, MINT if accent == TEAL else GOLD_SOFT, accent)
        title_y = y + h - 48
    else:
        title_y = y + h - 24
    c.setFillColor(INK)
    c.setFont("Helvetica-Bold", 11)
    c.drawString(x + 15, title_y, title)
    text(c, body, x + 15, title_y - 18, 9, MUTED, width=w - 30, leading=12)


def checklist(c, items, x, y, width, checked=False, spacing=29):
    for item in items:
        c.setStrokeColor(TEAL if checked else MUTED)
        c.setLineWidth(1)
        c.roundRect(x, y - 10, 13, 13, 2, fill=0, stroke=1)
        if checked:
            c.setStrokeColor(TEAL)
            c.line(x + 3, y - 3, x + 6, y - 7)
            c.line(x + 6, y - 7, x + 11, y)
        text(c, item, x + 22, y, 9.5, INK, width=width - 22, leading=12)
        y -= spacing
    return y


def expected(c, x, y, w, items):
    h = 32 + len(items) * 25
    rounded(c, x, y - h, w, h, MINT, HexColor("#B7DAD2"))
    c.setFillColor(TEAL_DARK)
    c.setFont("Helvetica-Bold", 10)
    c.drawString(x + 14, y - 20, "EXPECTED RESULT")
    yy = y - 42
    for item in items:
        c.setFillColor(GREEN)
        c.circle(x + 18, yy + 3, 3, fill=1, stroke=0)
        yy = text(c, item, x + 29, yy + 7, 9, INK, width=w - 43, leading=12) - 9
    return y - h


def warning(c, x, y, w, title, body, tone="gold"):
    fill, accent = (GOLD_SOFT, GOLD) if tone == "gold" else (CORAL_SOFT, CORAL)
    rows = lines_for(body, 9, w - 36)
    h = 43 + len(rows) * 12
    rounded(c, x, y - h, w, h, fill, accent)
    c.setFillColor(accent)
    c.circle(x + 18, y - 21, 9, fill=1, stroke=0)
    c.setFillColor(white)
    c.setFont("Helvetica-Bold", 10)
    c.drawCentredString(x + 18, y - 24.5, "!")
    c.setFillColor(INK)
    c.setFont("Helvetica-Bold", 10)
    c.drawString(x + 34, y - 19, title)
    text(c, body, x + 34, y - 36, 9, INK, width=w - 48, leading=12)
    return y - h


def flow(c, labels, x, y, total_width, color=TEAL):
    gap = 14
    node_w = (total_width - gap * (len(labels) - 1)) / len(labels)
    for i, label in enumerate(labels):
        nx = x + i * (node_w + gap)
        rounded(c, nx, y, node_w, 50, white, color)
        number_badge(c, i + 1, nx + 18, y + 25, color)
        text(c, label, nx + 37, y + 31, 8.5, INK, width=node_w - 44, leading=10)
        if i < len(labels) - 1:
            c.setStrokeColor(color)
            c.setLineWidth(1.5)
            c.line(nx + node_w + 3, y + 25, nx + node_w + gap - 3, y + 25)
            c.line(nx + node_w + gap - 7, y + 29, nx + node_w + gap - 3, y + 25)
            c.line(nx + node_w + gap - 7, y + 21, nx + node_w + gap - 3, y + 25)


def new_page(c, number, section, eyebrow, title, subtitle):
    c.showPage()
    page_base(c, number, section)
    return page_title(c, eyebrow, title, subtitle)


c = canvas.Canvas(str(OUTPUT), pagesize=A4)
c.setTitle("SLDM SEO Platform - Teammate Visual Testing Guide")
c.setAuthor("SLDM")

# 1 - Cover
c.setFillColor(TEAL_DARK)
c.rect(0, 0, W, H, fill=1, stroke=0)
c.setFillColor(HexColor("#0A4549"))
c.circle(W - 20, H - 50, 145, fill=1, stroke=0)
c.setFillColor(CORAL)
c.rect(0, H - 14, W, 14, fill=1, stroke=0)
c.setFillColor(MINT)
c.setFont("Helvetica-Bold", 10)
c.drawString(M, H - 70, "SLDM SEO PLATFORM")
c.setFillColor(white)
c.setFont("Helvetica-Bold", 34)
c.drawString(M, H - 132, "End-to-End")
c.drawString(M, H - 172, "Testing Playbook")
text(c, "A visual guide for testing the complete platform with a real website of your choice.", M, H - 207, 13, HexColor("#D7E7E4"), width=390, leading=18)

rounded(c, M, 405, W - 2 * M, 135, HexColor("#F5F8F5"), HexColor("#F5F8F5"), 10)
c.setFillColor(INK)
c.setFont("Helvetica-Bold", 12)
c.drawString(M + 20, 512, "THE TEST JOURNEY")
flow(c, ["Sign in", "Create workspace", "Audit and research", "Deliver and report"], M + 20, 435, W - 2 * M - 40, CORAL)

pill(c, "REAL WEBSITE", M, 344, MINT, TEAL_DARK, 105)
pill(c, "LIVE EDGE API", M + 116, 344, BLUE_SOFT, BLUE, 105)
pill(c, "SAFE CLEANUP", M + 232, 344, GOLD_SOFT, HexColor("#8A6510"), 105)

text(c, "Testing URL", M, 288, 9, HexColor("#A8C7C3"), font="Helvetica-Bold")
text(c, "farhan.careerjumpstart.com.au/login", M, 270, 13, white, font="Helvetica-Bold")
text(c, "Account", M, 226, 9, HexColor("#A8C7C3"), font="Helvetica-Bold")
text(c, "admin@sldm.com  |  Password shared privately", M, 208, 11, white)
text(c, "Use after the latest cPanel testing release has been uploaded.", M, 75, 9, HexColor("#A8C7C3"))
c.setFont("Helvetica", 8)
c.drawRightString(W - M, 30, "Visual testing guide - 2026")

# 2 - Setup
y = new_page(c, 2, "Prepare", "BEFORE TESTING", "Choose a safe website", "Use a public website you own, manage, or have permission to test. A good starting choice prevents false failures and avoids testing private systems.")
card(c, M, 525, 155, 125, "GOOD CHOICE", "Public HTTPS site. Opens without login. Homepage is stable. You have permission to test it.", GREEN, "USE")
card(c, M + 170, 525, 155, 125, "CHECK FIRST", "Staging site, rate-limited host, or a site behind a firewall. Confirm access before using it.", GOLD, "CAUTION")
card(c, M + 340, 525, 155, 125, "DO NOT USE", "localhost, private IPs, admin panels, password-protected sites, or websites you do not control.", CORAL, "AVOID")

c.setFont("Helvetica-Bold", 13)
c.setFillColor(INK)
c.drawString(M, 490, "Your test record")
rounded(c, M, 330, W - 2 * M, 140, white, LINE)
labels = ["Tester name", "Website URL", "Browser + version", "Device", "Date and time"]
for i, label in enumerate(labels):
    row_y = 442 - i * 25
    c.setFont("Helvetica-Bold", 8)
    c.setFillColor(MUTED)
    c.drawString(M + 16, row_y, label.upper())
    c.setStrokeColor(LINE)
    c.line(M + 130, row_y - 2, W - M - 16, row_y - 2)

warning(c, M, 300, W - 2 * M, "Protect credentials", "Get the current password directly from the project owner. Never place passwords, tokens, private customer information, or database URLs in screenshots and bug reports.", "coral")

c.setFont("Helvetica-Bold", 12)
c.setFillColor(INK)
c.drawString(M, 190, "Quick readiness check")
checklist(c, ["The new cPanel release is uploaded.", "The chosen website opens in a private browser window.", "You can access the test account.", "You recorded your browser and website details."], M, 163, W - 2 * M, spacing=27)

# 3 - Login and client
y = new_page(c, 3, "Workspace", "STEPS 1-2", "Sign in and create a client", "Start in a private browser window. Build a clearly named QA workspace so every record is easy to identify and remove later.")
flow(c, ["Open login", "Enter test account", "Reach Agency overview"], M, 620, W - 2 * M, TEAL)
expected(c, M, 596, W - 2 * M, ["You leave /login and see the application navigation.", "Refreshing keeps the session active.", "No expired-session, CORS, or internal-server error appears."])

c.setFont("Helvetica-Bold", 13)
c.setFillColor(INK)
c.drawString(M, 425, "Create a clean QA client")
rounded(c, M, 242, 250, 160, white, LINE)
number_badge(c, 1, M + 22, 376)
text(c, "Open Clients and choose New client.", M + 45, 380, 9.5, INK, width=185)
number_badge(c, 2, M + 22, 335)
text(c, "Name it QA - Business Name - Initials.", M + 45, 339, 9.5, INK, width=185)
number_badge(c, 3, M + 22, 294)
text(c, "Add one contact and one internal note.", M + 45, 298, 9.5, INK, width=185)

rounded(c, M + 270, 242, 225, 160, MINT, HexColor("#B7DAD2"))
c.setFillColor(TEAL_DARK)
c.setFont("Helvetica-Bold", 11)
c.drawString(M + 286, 375, "WHAT TO VERIFY")
checklist(c, ["Client appears in the selector.", "Contact and note persist after refresh.", "Health and record counts render.", "No other client data changes."], M + 286, 349, 190, spacing=27)

warning(c, M, 215, W - 2 * M, "If sign-in fails", "Confirm the latest ZIP is deployed, use the current password supplied privately, and capture the exact visible error. Do not repeatedly retry after a rate-limit message.")

# 4 - Website and competitor
y = new_page(c, 4, "Workspace", "STEPS 3-4", "Connect the website", "Link the real website to the QA client, confirm settings persist, and add one relevant competitor.")
flow(c, ["Select QA client", "Add full HTTPS URL", "Save targeting", "Add competitor"], M, 622, W - 2 * M, BLUE)

left = M
card(c, left, 445, 245, 145, "Website fields", "Complete URL, CMS, business category, language, country, target locations, and Google search targeting.", BLUE, "INPUT")
card(c, left + 262, 445, 233, 145, "Competitor fields", "Use a real competitor domain. Add a clear name, priority, and short note. Edit it once after saving.", CORAL, "COMPARE")

expected(c, M, 416, W - 2 * M, ["Website appears in the page and header selector.", "Edited settings remain after refresh.", "Competitor stays linked to the correct website.", "Create, edit, and delete controls return clear results."])

c.setFont("Helvetica-Bold", 12)
c.setFillColor(INK)
c.drawString(M, 240, "Domain entry example")
rounded(c, M, 177, W - 2 * M, 45, white, LINE)
c.setFont("Courier-Bold", 12)
c.setFillColor(TEAL_DARK)
c.drawString(M + 18, 193, "https://your-public-website.com")
warning(c, M, 150, W - 2 * M, "Avoid partial URLs", "Include https:// and use the public homepage. Do not paste an admin URL, preview token, localhost address, or private IP.", "coral")

# 5 - Audit
y = new_page(c, 5, "Technical SEO", "STEP 5", "Run a live homepage audit", "The Edge API requests the selected public homepage and records technical signals. This is the main real-website validation step.")
flow(c, ["Select website", "Run live audit", "Inspect findings", "Resolve or create task"], M, 626, W - 2 * M, CORAL)

c.setFont("Helvetica-Bold", 12)
c.setFillColor(INK)
c.drawString(M, 592, "What the live check reads")
signals = [
    ("HTTP", "Response status"),
    ("TITLE", "Page title"),
    ("META", "Description"),
    ("H1", "Primary heading"),
    ("INDEX", "Indexability"),
    ("SPEED", "Load time"),
]
for i, (code, label) in enumerate(signals):
    x = M + (i % 3) * 170
    yy = 510 - (i // 3) * 78
    rounded(c, x, yy, 155, 58, white, LINE)
    pill(c, code, x + 10, yy + 27, BLUE_SOFT, BLUE, 54)
    text(c, label, x + 72, yy + 39, 8.5, INK, width=72, leading=10)

expected(c, M, 402, W - 2 * M, ["Result is labelled Live crawl and appears in history.", "Score and severity totals are visible.", "Issue rows show the affected URL and recommendation.", "Resolve/reopen and Create task work when findings exist."])
warning(c, M, 223, W - 2 * M, "Current scope", "This release audits one homepage per run. It validates real connectivity and core on-page checks, but it is not yet a multi-page enterprise crawler.")

# 6 - Keywords and dashboard
y = new_page(c, 6, "Search intelligence", "STEPS 6-7", "Research and review visibility", "Track useful keywords for the selected website, then confirm that the performance dashboard stays in the correct client context.")

card(c, M, 553, 245, 135, "Keyword workflow", "Research a service topic, review intent, track three ideas, create a group, generate history, filter, export CSV, then edit and delete one keyword.", TEAL, "DO")
card(c, M + 262, 553, 233, 135, "Dashboard workflow", "Open SEO performance. Confirm the client, domain, SEO score, audit health, tasks, backlinks, and competitors all belong to the selected workspace.", BLUE, "VERIFY")

flow(c, ["Research", "Track", "Generate history", "Review dashboard"], M, 468, W - 2 * M, TEAL)

rounded(c, M, 275, W - 2 * M, 155, white, LINE)
c.setFillColor(INK)
c.setFont("Helvetica-Bold", 12)
c.drawString(M + 16, 403, "REAL VS GENERATED")
pill(c, "REAL", M + 16, 365, MINT, GREEN, 62)
text(c, "Saved clients, websites, settings, tasks, audits, and reports use the live database.", M + 90, 374, 9, INK, width=390, leading=12)
pill(c, "GENERATED", M + 16, 320, GOLD_SOFT, HexColor("#8A6510"), 78)
text(c, "Keyword ideas and generated ranking history are structured testing data, not live Google measurements.", M + 106, 329, 9, INK, width=374, leading=12)

expected(c, M, 244, W - 2 * M, ["CSV export downloads successfully.", "Keyword changes persist after refresh.", "Dashboard shows the correct client name and website.", "Empty data uses a clear empty state instead of crashing."])

# 7 - Tasks
y = new_page(c, 7, "Delivery", "STEP 8", "Test work management", "Turn SEO findings into accountable work and confirm every task remains inside the selected client and website.")
flow(c, ["Create task", "Assign + schedule", "Comment + attach", "Move + delete"], M, 624, W - 2 * M, BLUE)

c.setFont("Helvetica-Bold", 13)
c.setFillColor(INK)
c.drawString(M, 585, "One complete task test")
checklist(c, [
    "Create a task for the QA client and website.",
    "Set priority, deadline, and an assigned team member when available.",
    "Move To do -> In progress -> Done or back to In progress.",
    "Add one internal comment and one public test URL attachment.",
    "Open List, Board, My work, Workload, and Alerts.",
    "Delete the temporary task after verification.",
], M, 555, W - 2 * M, spacing=35)

expected(c, M, 335, W - 2 * M, ["Client and website names appear on task rows and detail.", "Comment author and attachment remain after refresh.", "Workload totals reflect assigned tasks.", "A team member from another client cannot be assigned."])

warning(c, M, 153, W - 2 * M, "Tenant safety check", "Change the selected client and confirm the previous client's tasks, alerts, and team assignments do not appear in the new workspace.", "coral")

# 8 - AI and reports
y = new_page(c, 8, "Delivery", "STEPS 9-10", "Review AI drafts and publish a report", "Validate the internal review workflow, then create an approved report and open its downloaded PDF.")

rounded(c, M, 500, 245, 180, white, LINE)
c.setFillColor(TEAL)
c.setFont("Helvetica-Bold", 13)
c.drawString(M + 16, 651, "AI ANALYST")
checklist(c, ["Run two workflow types.", "Open both history records.", "Approve one draft.", "Reject one draft.", "Confirm drafts remain internal."], M + 16, 620, 210, spacing=29)
pill(c, "TEMPLATE OUTPUT", M + 140, 632, GOLD_SOFT, HexColor("#8A6510"), 98)

rounded(c, M + 262, 500, 233, 180, white, LINE)
c.setFillColor(CORAL)
c.setFont("Helvetica-Bold", 13)
c.drawString(M + 278, 651, "REPORTS")
checklist(c, ["Build a dated draft.", "Review client + metrics.", "Generate the PDF.", "Approve for client.", "Download and open it."], M + 278, 620, 195, spacing=29)
pill(c, "REAL PDF", M + 404, 632, MINT, GREEN, 75)

expected(c, M, 468, W - 2 * M, ["AI history and review status persist.", "Report shows the correct client and complete metric layout.", "Draft/approved visibility is clear.", "Downloaded .pdf opens normally and is not a renamed text file."])
warning(c, M, 286, W - 2 * M, "AI quality scope", "This release validates workflow, storage, permissions, and human review using structured template output. It does not validate a paid AI model's research quality.")

# 9 - Navigation and cleanup
y = new_page(c, 9, "Release checks", "STEP 11-12", "Test resilience, then clean up", "Finish with direct-route, mobile, session, and safe cleanup checks. Only remove records you created during this test.")

card(c, M, 535, 155, 135, "DIRECT ROUTES", "Open /audits, /reports, and /seo-dashboard in new tabs. Each page should load, not return 404.", BLUE, "ROUTING")
card(c, M + 170, 535, 155, 135, "MOBILE", "Resize to a narrow screen. Navigation, forms, tables, and action buttons must remain usable.", TEAL, "LAYOUT")
card(c, M + 340, 535, 155, 135, "SESSION", "Refresh pages, sign out, confirm protection, then sign in again without expired-session errors.", CORAL, "AUTH")

c.setFont("Helvetica-Bold", 13)
c.setFillColor(INK)
c.drawString(M, 495, "Safe cleanup order")
flow(c, ["Tasks", "Competitors", "Website", "QA client"], M, 422, W - 2 * M, CORAL)

warning(c, M, 390, W - 2 * M, "Delete only your QA records", "Use the QA - prefix to identify your client. Confirm unrelated clients and websites remain unchanged before and after cleanup.", "coral")

c.setFont("Helvetica-Bold", 12)
c.setFillColor(INK)
c.drawString(M, 275, "Final tester sign-off")
checklist(c, ["All major pages loaded without visible errors.", "The real homepage audit completed.", "PDF download opened successfully.", "No cross-client data appeared.", "All temporary QA data was removed."], M, 247, W - 2 * M, spacing=31)

# 10 - Bug report
y = new_page(c, 10, "Bug reporting", "WHEN SOMETHING FAILS", "Make the bug easy to reproduce", "A useful report tells the developer where you were, what you did, what should have happened, and what actually happened.")

flow(c, ["Capture context", "Write exact steps", "Attach evidence", "Mark frequency"], M, 620, W - 2 * M, TEAL)

rounded(c, M, 325, W - 2 * M, 260, white, LINE)
c.setFillColor(INK)
c.setFont("Helvetica-Bold", 13)
c.drawString(M + 18, 558, "BUG REPORT TEMPLATE")
fields = [
    ("Page + action", "Example: Technical audits > Run live audit"),
    ("Expected", "What should have happened?"),
    ("Actual", "Exact result and full visible error text"),
    ("Environment", "Browser, device, date, time, client, website"),
    ("Frequency", "Every time / intermittent / happened once"),
    ("Evidence", "Screenshot or short recording - no credentials"),
]
for i, (label, hint) in enumerate(fields):
    yy = 520 - i * 38
    c.setFont("Helvetica-Bold", 8)
    c.setFillColor(TEAL_DARK)
    c.drawString(M + 18, yy, label.upper())
    c.setFont("Helvetica", 8.5)
    c.setFillColor(MUTED)
    c.drawString(M + 120, yy, hint)
    c.setStrokeColor(LINE)
    c.line(M + 18, yy - 10, W - M - 18, yy - 10)

expected(c, M, 295, W - 2 * M, ["Another tester can reproduce the issue from your steps.", "The screenshot shows the page and error, not a password.", "The report identifies whether refresh or re-login changed the result."])

rounded(c, M, 92, W - 2 * M, 72, TEAL_DARK, TEAL_DARK)
c.setFillColor(white)
c.setFont("Helvetica-Bold", 14)
c.drawString(M + 18, 137, "Testing complete")
text(c, "Send the checklist result and bug reports to the project owner. Keep credentials and customer data out of the report.", M + 18, 116, 9, HexColor("#D9EBE8"), width=W - 2 * M - 36, leading=12)

c.save()
print(OUTPUT)
