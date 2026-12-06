from pathlib import Path
from math import atan2, cos, sin

from docx import Document
from docx.enum.style import WD_STYLE_TYPE
from docx.enum.text import WD_ALIGN_PARAGRAPH
from docx.oxml import OxmlElement
from docx.oxml.ns import qn
from docx.shared import Inches, Pt, RGBColor
from PIL import Image, ImageDraw, ImageFont


ROOT = Path(__file__).resolve().parents[2]
STEM = 'SLDM-SEO-Architecture-and-User-Handbook'
OUT = ROOT / 'output' / 'docx'
FIG = ROOT / 'tmp' / 'pdfs' / 'seo-handbook-figures'
COMMIT = '97fc3c79bc9e5699ee167a6f9c01be1fb5b3b3d1'
REPO = 'https://github.com/Sydney-Leads-Digital-Marketing/Seo-Agent-SLDM'
NAVY, TEAL, MUTED, LINE = '142936', '076A66', '425764', 'CCD9DC'
COLORS = ['DDF4ED', 'E8F0FA', 'FFF1DC', 'F2E9F6']


def rgb(value):
    return RGBColor.from_string(value)


def font(size, bold=False):
    return ImageFont.truetype(f'C:/Windows/Fonts/{"arialbd" if bold else "arial"}.ttf', size)


def diagram(name, height, boxes, arrows, boundary=None):
    im = Image.new('RGB', (2200, height * 2), '#F5F8F8')
    d = ImageDraw.Draw(im)
    if boundary:
        x, y, w, h, label = boundary
        d.rounded_rectangle((2*x, 2*y, 2*(x+w), 2*(y+h)), 20, outline='#'+LINE, width=3)
        d.text((2*(x+14), 2*(y+10)), label, font=font(32, True), fill='#'+TEAL)
    for x, y, w, h, title, sub, tone, ellipse in boxes:
        coords = (2*x, 2*y, 2*(x+w), 2*(y+h))
        if ellipse:
            d.ellipse(coords, fill='#'+COLORS[tone], outline='#'+LINE, width=3)
        else:
            d.rounded_rectangle(coords, 16, fill='#'+COLORS[tone], outline='#'+LINE, width=3)
        lines = [(t, font(40, True)) for t in title.split('\n')]
        lines.extend((t, font(32)) for t in sub.split('\n') if t)
        yy = 2*y + (2*h - (len(lines)*43))/2
        for line, f in lines:
            assert d.textlength(line, font=f) < 2*w-18, (name, line)
            d.text((2*x+w, yy+20), line, anchor='mm', font=f, fill='#'+NAVY)
            yy += 43
    for points in arrows:
        p = [(2*x, 2*y) for x,y in points]
        d.line(p, fill='#'+TEAL, width=5, joint='curve')
        x,y = p[-1]
        px,py = p[-2]
        a = atan2(y-py, x-px)
        d.polygon([(x,y), (x-16*cos(a-.48),y-16*sin(a-.48)), (x-16*cos(a+.48),y-16*sin(a+.48))], fill='#'+TEAL)
    target = FIG / f'{name}.png'
    im.save(target)
    return target


def b(x,y,w,h,title,sub='',tone=0,ellipse=False):
    return x,y,w,h,title,sub,tone,ellipse


def row_figure(name, nodes):
    width = (1060 - 32*(len(nodes)-1))//len(nodes)
    boxes, arrows = [], []
    for i, (title, label) in enumerate(nodes):
        x = 20+i*(width+32)
        boxes.append(b(x, 20, width, 112, title, label, i%4))
        if i:
            arrows.append([(x-32,76),(x,76)])
    return diagram(name, 152, boxes, arrows)


def shade(cell, fill):
    tag = OxmlElement('w:shd')
    tag.set(qn('w:fill'), fill)
    cell._tc.get_or_add_tcPr().append(tag)


def page_field(p):
    node = OxmlElement('w:fldSimple')
    node.set(qn('w:instr'), 'PAGE')
    p._p.append(node)


def link(p, url, label):
    part = p.part.relate_to(url, 'http://schemas.openxmlformats.org/officeDocument/2006/relationships/hyperlink', is_external=True)
    h = OxmlElement('w:hyperlink')
    h.set(qn('r:id'), part)
    run = OxmlElement('w:r')
    props = OxmlElement('w:rPr')
    color = OxmlElement('w:color')
    color.set(qn('w:val'), TEAL)
    props.append(color)
    run.append(props)
    t = OxmlElement('w:t')
    t.text = label
    run.append(t)
    h.append(run)
    p._p.append(h)


def configure():
    doc = Document()
    doc.core_properties.title = 'SLDM SEO Platform: Architecture and User Handbook'
    doc.core_properties.subject = 'Codebase reference, operations and end-to-end testing'
    doc.core_properties.author = 'SLDM SEO Platform'
    sec = doc.sections[0]
    sec.page_width, sec.page_height = Inches(8.27), Inches(11.69)
    sec.left_margin = sec.right_margin = Inches(.72)
    sec.top_margin, sec.bottom_margin = Inches(.78), Inches(.68)
    sec.header_distance, sec.footer_distance = Inches(.35), Inches(.34)
    for name,size,color,bold,after in [
        ('Normal',11,NAVY,False,8), ('Title',37,NAVY,True,14),
        ('Heading 1',27,NAVY,True,9), ('Heading 2',14,TEAL,True,5),
        ('Kicker',10,TEAL,True,8), ('Deck',13,MUTED,False,13),
        ('Small',9,MUTED,False,9), ('Row',10,NAVY,False,2),
        ('Notice',10.5,TEAL,True,10), ('Folio',9,MUTED,False,0),
    ]:
        st = doc.styles[name] if name in doc.styles else doc.styles.add_style(name, WD_STYLE_TYPE.PARAGRAPH)
        st.font.name, st.font.size, st.font.color.rgb, st.font.bold = 'Arial', Pt(size), rgb(color), bold
        pf = st.paragraph_format
        pf.space_before, pf.space_after, pf.line_spacing = Pt(0), Pt(after), 1.12
        if name in ('Heading 1','Heading 2','Kicker'):
            pf.keep_with_next = True
    header = sec.header.paragraphs[0]
    header.style = 'Folio'
    header.add_run('SLDM SEO PLATFORM                                             ARCHITECTURE AND USER HANDBOOK')
    footer = sec.footer.paragraphs[0]
    footer.style = 'Folio'
    footer.alignment = WD_ALIGN_PARAGRAPH.RIGHT
    footer.add_run('CODEBASE REVIEW   /   DECEMBER 2026     |     ')
    page_field(footer)
    return doc


def p(text, style=None):
    return doc.add_paragraph(text, style=style)


def section(n, area, title, lead):
    top = p(f'{n:02d}  /  {area.upper()}', 'Kicker')
    top.paragraph_format.page_break_before = True
    p(title, 'Heading 1')
    p(lead, 'Deck')


def sub(title, text):
    p(title, 'Heading 2')
    p(text)


def steps(items):
    for i, (label, text) in enumerate(items, 1):
        para = p('')
        para.add_run(f'{i:02d}  {label}. ').bold = True
        para.add_run(text)


def table(head, rows, fractions):
    t = doc.add_table(rows=0, cols=len(head))
    t.autofit = False
    for col, f in zip(t.columns, fractions):
        col.width = Inches(6.83*f)
    for i, values in enumerate([head]+rows):
        row = t.add_row()
        trpr = row._tr.get_or_add_trPr()
        trpr.append(OxmlElement('w:cantSplit'))
        if not i:
            trpr.append(OxmlElement('w:tblHeader'))
        for j, (cell, value) in enumerate(zip(row.cells, values)):
            cell.width = Inches(6.83*fractions[j])
            shade(cell, NAVY if not i else ('F3F7F8' if i%2 else 'E7EFF1'))
            para = cell.paragraphs[0]
            para.style = 'Row'
            para.paragraph_format.space_before = Pt(4)
            para.paragraph_format.space_after = Pt(5)
            r = para.add_run(value)
            r.bold = not i or j == 0
            if not i:
                r.font.color.rgb = rgb('FFFFFF')
    p('', 'Small').paragraph_format.space_after = Pt(0)


def figure(path, caption):
    para = p('')
    para.paragraph_format.keep_with_next = True
    shape = para.add_run().add_picture(str(path), width=Inches(6.83))
    shape._inline.docPr.set('descr', caption)
    p(caption, 'Small')


def source(label, path=None):
    para = p('Source: ', 'Small')
    link(para, f'{REPO}/blob/{COMMIT}/{path}' if path else f'{REPO}/commit/{COMMIT}', label)


OUT.mkdir(parents=True, exist_ok=True)
FIG.mkdir(parents=True, exist_ok=True)
doc = configure()

p('ENGINEERING HANDOVER  /  TEAM USER GUIDE', 'Kicker').paragraph_format.space_before = Pt(46)
p('SLDM SEO Platform', 'Title')
p('Architecture and User Handbook', 'Heading 1')
p('How the platform is wired, who can do what, and how to take a real website from setup to an approved report.', 'Deck')
figure(row_figure('cover',[('Set up','Client + website'),('Investigate','Audit + keywords'),('Deliver','Tasks + report')]),
       'The core agency workflow. One client owns the website and its delivery records.')
sub('Start here', 'Testing a website? Start on page 8. Deploying or maintaining the app? Start with the architecture on page 3 and the release runbook on page 12.')
sub('What this edition covers', 'The GitHub main branch at the revision below, including the React application, the Supabase Edge API used by the cPanel release, the parallel Express backend, and the Prisma schema. This is a source-based handover, not an attestation about the currently deployed environment.')
p('Reviewed 4 December 2026   /   main   /   97fc3c7', 'Notice')
source('GitHub revision 97fc3c7')

section(2, 'Orientation','What ships today','An agency workspace for managing clients, collecting SEO observations, assigning work, and publishing approved reports.')
table(['Area','Available on the Edge path','What not to infer'],[
    ('Client operations','Clients, contacts, notes, team records, assignments and website settings.','A team record is not automatically a Supabase Auth invitation.'),
    ('Technical SEO','Live HTTP audit of one homepage, check history and issue-to-task workflow.','Not a multi-page site crawl or a browser performance test.'),
    ('Keyword workspace','Tracked keywords, groups, bulk CSV tools, sample ideas and generated rank history.','Sample volume, difficulty, CPC and rank are not measured market data.'),
    ('Competitors and links','Manual competitor records and placeholder link entries; dashboard reads stored links.','No live backlink index, prospect validation or automated outreach.'),
    ('Performance and AI','Performance reads stored metrics; AI history captures structured drafts for review.','No guaranteed analytics ingestion, live LLM research, or measurement of visibility in AI answers.'),
    ('Client delivery','Tasks, alerts, report snapshots, a PDF download and approved reports in the portal.','No assurance that scheduled delivery or every metric in the layout is wired.'),
], [.22,.40,.38])
sub('Reading map','Architecture, roles, data and API: pages 3-7. User guide: pages 8-11. Release, troubleshooting, validation and next steps: pages 12-15.')
p('Rule of thumb: persisted means saved in the workspace. It does not mean independently verified or sourced from a live provider.', 'Notice')

section(3, 'Architecture','Two backend paths','The cPanel release serves the browser bundle. Supabase handles authentication and the hosted data API. Express is an alternate runtime, not a second hop.')
figure(diagram('architecture',338,[
    b(20,104,205,112,'Browser','React / Vite'),b(316,38,260,88,'cPanel / Apache','Static dist + SPA rewrite',1),
    b(316,144,260,88,'Supabase Auth','Sign-in and session',1),b(316,250,260,68,'Express / Node','Local or alternate host',3),
    b(667,103,209,112,'Edge API','Deno / TypeScript'),b(910,192,172,96,'PostgreSQL','Supabase DB',2),
    b(898,20,184,76,'Public site','Homepage HTTP',2),
], [[(225,122),(265,122),(265,82),(316,82)],[(225,165),(278,165),(278,188),(316,188)],
    [(225,143),(293,143),(293,137),(667,137)],[(120,216),(120,284),(316,284)],
    [(576,188),(667,188)],[(876,168),(971,168),(971,192)],[(576,284),(772,284),(772,257),(910,257)],
    [(876,118),(888,118),(888,58),(898,58)]]),
    'Figure 1. Browser-to-Edge is the cPanel release path; browser-to-Express is an alternative. Both rely on Supabase Auth and data storage when configured for live data.')
sub('Hosted path','Vite embeds the API base at build time. Apache serves assets and rewrites deep React links to index.html. The browser sends an access token to the Edge function, whose route handlers call Supabase using a server-side service-role client.')
sub('Alternate path','Vite proxies /api to port 4000 by default. Express mounts /api/v1 and routes through middleware, services and repositories. Prisma provides database access; the Node path also contains optional Redis/BullMQ audit jobs, a bounded crawler and configurable AI providers.')
source('Hosted request dispatcher', 'supabase/functions/api/index.ts')
source('Express application', 'server/app.js')

section(4, 'Use cases','Who uses the workspace','Roles determine which actions are offered; agency and client assignment determine which records those actions apply to.')
figure(diagram('use-cases',365,[
    b(20,54,220,58,'Admin','',0),b(20,129,220,58,'Manager','',0),b(20,204,220,58,'Employee','',0),b(20,279,220,58,'Client user','',0),
    b(480,48,578,61,'Manage accounts and scope','Agency clients, websites, team and assignments',1,True),
    b(480,127,578,61,'Investigate and deliver','Keywords, audits, task assignment, reports',2,True),
    b(480,202,578,61,'Work on assigned accounts','Read data, update own tasks, internal AI drafts',1,True),
    b(480,277,578,61,'Read the client portal','Own approved reports only',3,True),
], [[(240,83),(480,83)],[(240,93),(300,93),(300,145),(482,145)],
    [(240,158),(480,158)],[(240,233),(480,233)],[(240,308),(480,308)]], (422,8,661,349,'SLDM SEO Platform')),
    'Figure 2. Primary use cases by actor. Admins and managers also use internal AI; assignment and action checks apply to individual routes.')
table(['Role','Typical scope and actions'],[
    ('Admin','Manages clients within the agency, team records and assignments, website configuration, audits, tracked keywords, tasks and report approval.'),
    ('Manager','Manages assigned client work, with access to Edge team-record operations; assigns work and approves reports for accessible clients.'),
    ('Employee','Reads assigned accounts, updates own assigned tasks and can use the internal AI workspace. Navigation is not proof of write access.'),
    ('Client','Uses the portal for its own approved reports. Internal tools and draft reports are not part of the portal workflow.'),
], [.24,.76])
source('Edge permission map and assignment scope', 'supabase/functions/api/_shared/auth.ts')

section(5,'Identity and access','From sign-in to data access','Supabase owns the session. The application profile controls whether that identity can use this workspace.')
figure(row_figure('auth',[('Sign in','Supabase Auth'),('Send token','Bearer request'),('Resolve role','User + Role'),('Check scope','Agency + client')]),
       'Figure 3. Sign-in alone does not grant access to client data. Protected routes must resolve an active profile and check authorization.')
steps([
    ('Establish the session','The browser signs in to the configured Supabase project. The app calls GET /auth/me to resolve the corresponding application user.'),
    ('Resolve the profile','The Edge API uses auth.getUser(token), then finds User by supabaseAuthId, reads role and ClientAssignment rows and checks isActive.'),
    ('Apply access rules','Protected handlers combine role checks with agency ownership and client assignment where applicable. Website access resolves back to its owning client.'),
    ('Recover an expired session','The shared API client tries one Supabase session refresh and retries the request on HTTP 401. A 403 can indicate an inactive/unlinked profile or insufficient permission, not just a bad password.'),
])
sub('Provisioning boundaries','Bootstrap can link a pre-existing unlinked app user by matching email, or create a new agency/admin for an authenticated identity. The team-member endpoint creates an app record and an optional assignment, not an Auth account. Decide who may sign up and bootstrap before exposing the app broadly.')
sub('Trust boundaries','Gateway JWT checking is disabled in repo config; protected routes validate tokens in the function. The service-role credential stays server-side. A browser-visible publishable key is not a substitute for route authorization or database access policies.')
source('Auth and bootstrap routes', 'supabase/functions/api/auth.ts')

section(6,'Data model','The client owns the work','Logical relationships shown below are a subset of the Prisma schema. Solid lines indicate the owning or parent record; intermediary tables are noted in the reference.')
figure(diagram('data-model',344,[
    b(21,29,209,73,'Agency','Tenant'),b(299,29,218,73,'Client','Business record'),b(590,29,221,73,'Website','Domain + settings'),
    b(21,143,209,72,'User + Role','App identity',1),b(299,143,218,72,'ClientAssignment','Joins user + client',1),
    b(590,143,221,72,'Keyword','Ranking history',2),b(864,143,217,72,'Competitor','Link records',2),
    b(21,258,209,69,'Report','Client snapshot',3),b(299,258,218,69,'Task / AiRequest','Delivery / review',3),
    b(590,258,221,69,'CrawlRun','URLs + checks',2),b(864,258,217,69,'PageMetric','Stored analytics',2),
], [[(230,65),(299,65)],[(517,65),(590,65)],[(125,102),(125,143)],[(230,179),(299,179)],[(408,102),(408,143)],
    [(299,83),(267,83),(267,292),(230,292)],[(517,83),(551,83),(551,292),(517,292)],[(700,102),(700,143)],
    [(811,65),(971,65),(971,143)],[(811,89),(838,89),(838,292),(864,292)],[(590,89),(568,89),(568,292),(590,292)]]),
    'Figure 4. Simplified entity relationship diagram. Client is the main access boundary; specific website modules have their own child records.')
table(['Domain','Primary records'],[
    ('Accounts','Agency, User, Role, Client, ClientAssignment, ClientContact and ClientNote.'),
    ('Search','Website, Competitor, KeywordGroup, Keyword, KeywordRanking, Backlink and PageMetric.'),
    ('Technical audits','CrawlRun, CrawledUrl and TechnicalCheck store Edge audit details; the schema also defines SeoAudit and SeoIssue.'),
    ('Delivery','Task, TaskComment, Activity, Notification, Alert, Report and AiRequest. Integration and scheduling models do not prove that corresponding workers are deployed.'),
], [.26,.74])
source('Prisma models and relations', 'prisma/schema.prisma')

section(7,'Integration reference','API map and code ownership','These representative paths are relative to /functions/v1/api for the hosted backend. They are grouped by the code responsible for the behavior.')
table(['Area','Representative routes','Edge handler'],[
    ('Health and identity','GET /health; GET /auth/me; POST /auth/bootstrap-agency','index.ts, auth.ts'),
    ('Clients and team','GET or POST /clients; GET or POST /team-members; POST /clients/:id/assignments','clients.ts'),
    ('Websites and rivals','GET or POST /clients/:id/websites; POST /websites/:id/competitors','websites.ts'),
    ('Keyword tracking','GET /websites/:id/keywords; POST /keywords/research; POST /websites/:id/keywords/generate-rankings','keywords.ts'),
    ('Technical health','POST /websites/:id/audits/run; GET /audits/:id; POST /technical-checks/:id/create-task','audits.ts'),
    ('Performance','GET /websites/:id/seo-dashboard; summary and traffic-trend subroutes','dashboard.ts'),
    ('Operations','GET or POST /tasks; GET /notifications; GET /alerts','operations.ts'),
    ('Delivery and AI','POST /reports; POST /reports/:id/pdf; GET /portal/dashboard; POST /ai/generate','reports-ai.ts'),
], [.23,.54,.23])
sub('Where to make changes','React route wiring lives in src/app; screens and their API wrappers live in src/features. src/lib/apiClient.js handles the API base and session retry. Supabase handlers under supabase/functions/api and Express routes under server/routes are separate implementations; check both before assuming parity.')
source('Frontend route registration', 'src/app/App.jsx')

section(8,'User guide','Set up a real website','Use a public HTTPS site that you own or have permission to audit. Use a dedicated test client and a test account shared privately by the deployment owner.')
figure(row_figure('setup',[('Sign in','Test account'),('Create client','Isolated records'),('Add website','Verified domain'),('Select both','Header context')]),
       'Figure 5. The header selectors provide client and website context. No manual UUID entry is needed in the current screens.')
steps([
    ('Sign in','Open the team-provided test URL at /login. Use a private window for a clean session. An admin or assigned manager is best for a full operational test.'),
    ('Create or select the client','In Clients, choose New client and label it clearly, for example QA - your initials - date. If the app opens first-client onboarding instead, complete Business then Website setup.'),
    ('Add the website','In Websites, choose Add website and enter the site domain, website platform, content language, primary country, target locations and search engines as appropriate.'),
    ('Confirm context','In the header, select the test client and website. Reload and check that the site appears under the correct client. After switching clients, confirm the website list changes as well.'),
    ('Add a competitor if useful','On Websites > Competitors, add a relevant domain and choose its priority. Expect a saved record, not an independently researched link profile.'),
])
p('Pass condition: the site persists after reload, its settings match what you entered, and a different client never shows its records.', 'Notice')
source('Website page controls', 'src/features/websites/WebsitesPage.jsx')

section(9,'User guide','Audit and turn findings into work','The hosted audit observes the homepage at request time. It is a useful first check, not a substitute for a full-site crawl.')
figure(row_figure('audit',[('Run audit','Live homepage'),('Review','Checks + history'),('Create task','Pick a real issue'),('Verify','Recheck on site')]),
       'Figure 6. From a direct site observation to an owned action. Marking work done does not change the external website.')
steps([
    ('Run the audit','On Technical audits, confirm the domain, then start an audit. Expect a completed record with one crawled URL and HTTP, title, meta description, H1, load time and noindex checks.'),
    ('Read the evidence','Open the run and inspect the individual checks. Compare the title or description to the site response. A JavaScript-rendered heading may be absent from the raw HTML the Edge fetch sees.'),
    ('Create and assign work','If there is an actionable finding, use its create-task action. Open Tasks and alerts, find the created work item, assign it to an eligible team member and set a deadline. If all checks pass, create a normal QA task instead.'),
    ('Close and verify','Move the task through the relevant status and add a comment if helpful. After an authorized fix to the site, rerun the audit before claiming the finding is resolved.'),
])
sub('Interpret the numbers','The Edge score starts at 100 and subtracts weighted penalties for open findings (critical 20, high 10, medium 4, low 1), floored at 0. Load time is an observation, not a Core Web Vitals result. History is persisted, but explicit audit comparison is returned as null.')
source('Edge audit fetch and scoring', 'supabase/functions/api/audits.ts')

section(10,'User guide','Research keywords, links and AI','Use the working tools to build a backlog. Validate evidence outside the app before treating a suggestion as a measured opportunity.')
table(['Screen','What to do','What you can assert'],[
    ('Keywords','Search a seed term, generate sample ideas, track one, then use intent, location and device filters. Try a small CSV import and export.','Tracked terms and exports persist and reflect the selected website. Suggested volume, CPC and difficulty are generated.'),
    ('Ranking history','Generate sample rank history, pick a term, inspect the chart, then compare the filtered keyword table.','The sample chart and movement workflow can be tested. It does not measure Google or Bing positions.'),
    ('Websites and backlinks','Add a manually chosen competitor, inspect the known-link area and open SEO performance.','Competitor management works as a record workflow. Link placeholders and stored rows are not proof of current links.'),
    ('AI analyst','Choose a workflow and research direction, generate a draft, then approve it for internal use or reject it. Reopen History.','The request and review status persist per user. The Edge response is a structured template, not live model output.'),
    ('SEO performance','Check the selected site, metric dates, trends and task summary. Cross-check figures against the original source before sharing.','No stored metrics may show zeros or empty charts. The Live label is not proof an analytics provider has synced.'),
], [.24,.39,.37])
sub('AI visibility is a separate capability','The current Edge workflows cover keyword expansion, backlink prospects, ranking explanation, content briefs, audit summaries and executive summaries. They do not run branded prompts across AI answer engines, measure citations or rankings there, or optimize external platforms automatically.')
source('Keyword generation and tracking', 'supabase/functions/api/keywords.ts')
source('AI workflow and review logic', 'supabase/functions/api/reports-ai.ts')

section(11,'User guide','Publish an approved report','Keep drafts internal until someone has confirmed the client, date range and the evidence behind each claim.')
figure(row_figure('reports',[('Build draft','Select dates'),('Check data','Review snapshot'),('Approve','Client visibility'),('Download','Open the PDF')]),
       'Figure 7. Publication is a deliberate approval action. PDF availability is a separate control.')
steps([
    ('Create the draft','In Reports, select the test client and choose Build report. Enter a recognizable title and period start/end, then generate a draft.'),
    ('Review the snapshot','Check the client and dates, tracked keywords, audit score, completed work and recommendations. Remove or flag unsupported claims before approval.'),
    ('Generate and inspect the file','Choose Generate PDF, then Download PDF once enabled. Open it and confirm the title, client and dates. Edge generates a simple text PDF at download time, not a screenshot of the preview.'),
    ('Approve and test the portal','Choose Approve for client. In a separate private session using a provisioned test client login, verify the approved report appears and the separate unapproved test draft does not.'),
])
sub('Reporting caveat','The Edge snapshot stores keyword counts, ranking movement, website scores and task summaries. Traffic, new links and issue totals have placeholders. Some totals are not strictly bounded by both dates: tasks are filtered by creation time through the end date, and ranking movement uses the latest two stored entries.')
p('Pass condition: approval persists, the downloaded PDF opens, and the client sees only approved reports for its own account.', 'Notice')
source('Report preview and actions', 'src/features/reports/ReportsPage.jsx')

section(12,'Runbook','Build, deploy and roll back','Deploy the React bundle and Edge API as separate parts. Keep configuration and deployment records for both.')
steps([
    ('Prepare the environment','Install repository dependencies with npm ci. For the hosted bundle, provide VITE_SUPABASE_URL, VITE_SUPABASE_ANON_KEY and VITE_API_BASE_URL for the same project. Client values are embedded at build time; rebuild after any change.'),
    ('Prepare data and Auth','Use a staging database first. Review the Prisma migration baseline, migration history and backup; validate the schema and apply only pending approved migrations. Verify the Supabase Auth settings and app-user links.'),
    ('Deploy the Edge function','Deploy api to the intended Supabase project using the release account. The repo disables gateway JWT verification because the function checks bearer tokens itself. Confirm /health, then test a protected route with a real test session.'),
    ('Build and upload the frontend','Run npm run build with the intended configuration. Back up the document root. Upload the contents of dist, including hidden .htaccess, so index.html and assets are at the root. Do not upload source, .env or database dumps.'),
    ('Smoke-test and record rollback','Test /login and a hard refresh on a nested route, then create and read test data. Record commit, frontend artifact, Edge version and migration status. Roll back the affected tier; do not blindly undo database changes.'),
])
table(['Configuration','Where it belongs'],[
    ('VITE_* project URL, publishable key and API URL','Browser build only. Never put the service-role key in VITE_*.'),
    ('SUPABASE_SERVICE_ROLE_KEY and database credentials','Server-side environment or secret store only. Do not include in docs or release archives.'),
    ('DATABASE_URL, JOB_MODE, REDIS_URL, AI_PROVIDER','Relevant to the optional Node path or Prisma tooling. Redis is not required for the cPanel + Edge path.'),
], [.46,.54])
source('cPanel upload procedure', 'release/UPLOAD-INSTRUCTIONS.txt')

section(13,'Support','Troubleshoot by symptom','Capture the route, message, timestamp and request reference before retrying. Redact credentials and client data from test evidence.')
table(['Symptom','First checks'],[
    ('Invalid or expired session / 401','Sign out and back in once in a private window. Check that the browser Auth project and Edge project match. Stop repeated attempts and report timestamps if refresh keeps failing.'),
    ('Email not confirmed / rate limit','Ask the workspace owner to inspect the test user and confirmation settings. Avoid repeatedly requesting emails or turning confirmations off in a shared environment.'),
    ('Profile inactive / 403','Verify the Supabase identity is linked to an active User record. Check the role and client assignment before changing permissions.'),
    ('Client, website or record not found / 404','Verify the header selection and account assignment. On direct page reload, check that Apache is serving the SPA rewrite rather than returning a hosting 404.'),
    ('CORS or API is unreachable','Identify the exact build API URL and whether the request reached Edge or Express. Edge uses wildcard CORS in source; Express uses configured origins and can reject the deployed host. Check preflight and actual response separately.'),
    ('Audit fails / 422','Check the test site loads publicly over HTTPS and responds without interactive login. A slow, blocked or oversized homepage can fail without indicating a wider outage.'),
    ('Internal server error / 500','Record the request ID from the UI or response and timestamp; correlate it with Edge or Express logs. Check migration state, environment and recent deployments before retrying a write.'),
    ('Metrics show zero or empty','Check for stored PageMetric data and whether the screen or report uses placeholders. A zero can mean no source data, not zero search traffic.'),
], [.34,.66])
sub('Bug report template','Title and severity; test URL and timestamp; account role and test client/domain; numbered reproduction steps; expected result; actual result; request ID; redacted screenshot and whether it repeats.')
source('Edge error envelope and request IDs', 'supabase/functions/api/_shared/http.ts')

section(14,'Acceptance','An end-to-end release check','Run on staging with an authorized website and separate accounts. Use evidence from persisted data and role-specific behavior, not just a success message.')
table(['Check','Evidence to collect'],[
    ('1. Session and isolation','Admin login, inactive or invalid account response, manager/employee assigned-client visibility, separate client portal session.'),
    ('2. Workspace persistence','Test client and website reopen after reload; switching clients clears or replaces website context; duplicate inputs fail cleanly.'),
    ('3. Technical audit','One live homepage observation in history; completed/failed state is clear; a task points back to a useful finding when available.'),
    ('4. Keywords and CSV','A tracked term, meaningful filter results, sample rank history and exported CSV with the expected website records.'),
    ('5. Task ownership','Task assignment persists; employee sees and updates own work; an unrelated test account cannot see it.'),
    ('6. AI and report delivery','Internal draft review persists; report opens as a PDF; client sees its approved report but not the draft or another client report.'),
    ('7. Cleanup and records','Keep screenshots and defect references, then archive or remove only isolated test data under the staging policy.'),
], [.30,.70])
sub('What was validated for this handbook','The checkout fast-forward pull reported up to date. npm test passed 72 tests across 17 files. These local tests cover application contracts and representative scenarios; they do not replace hosted staging verification or confirm external provider connectivity.')
source('Release QA tests', 'tests/release-qa.test.js')

section(15,'Engineering review','Priorities before wider rollout','These are source-review findings and recommended follow-up checks. They are not claims about the configuration or security of the running service.')
table(['Priority','Source-based gap','Recommended acceptance gate'],[
    ('P0','The checked-in initial migration does not show row-level-security policies; Edge uses a service-role DB client. Hosted policies were not inspected.','Verify deployed table grants and policies, bootstrap eligibility, and route-specific access with separate scoped accounts. Make these checks repeatable in CI or a staging gate.'),
    ('P0','The Edge crawler accepts user-managed domains and uses a lightweight target guard.','Require an approved outbound-fetch policy, explicit redirect and network destination validation, strict read limits and defensive tests before expanding crawl access.'),
    ('P1','The alternate Node path and Edge implement similar features independently, with different controls and response shapes.','Choose the supported production backend; maintain a route/permission contract and integration tests against the deployed runtime.'),
    ('P1','Rankings, links, AI and parts of the dashboard/report present generated or missing figures alongside stored measurements.','Add provenance to records and UI; wire authorized provider integrations, then test dates, freshness, empty states and report filters.'),
    ('P2','A homepage-only audit and template AI workflow limit the product scope.','Introduce bounded multi-page crawling and evaluated AI workflows only after security, observability, source attribution and review steps are in place.'),
], [.13,.43,.44])
sub('Repository reference','Use the pinned commit when comparing behavior. Start with src/app and src/features for UI, supabase/functions/api for the hosted runtime, server for the alternate backend, prisma for data structure, and tests for automated contracts.')
source('Initial schema migration', 'prisma/migrations/20261001033000_initial_supabase_schema/migration.sql')
source('Pinned repository revision')

doc.save(OUT / f'{STEM}.docx')
print(OUT / f'{STEM}.docx')
