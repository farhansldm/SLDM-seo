# SLDM SEO Platform: Teammate End-to-End Testing Guide

## Purpose

Use this guide to test the SLDM SEO platform from login through client reporting with a real, publicly accessible website of your choice.

Testing URL: <https://farhan.careerjumpstart.com.au/login>

Test email: `admin@sldm.com`

Get the current test password directly from the project owner. Do not share it in screenshots, bug reports, or public messages.

## Before You Start

Choose a website that:

- You own, manage, or have permission to test.
- Opens publicly without a login.
- Uses HTTPS, for example `https://example-business.com`.
- Is not a local address, IP address, staging login, or private network website.
- Can safely receive a small automated request to its homepage.

Use a private/incognito browser window so an older login session does not affect the test.

Record:

- Browser name and version.
- Desktop or mobile device.
- Testing date and time.
- Website URL used for testing.

## 1. Sign In

1. Open the testing URL.
2. Enter the test email and current password.
3. Select **Sign in**.
4. Wait for the **Agency overview** page.

Expected result:

- You leave the login page.
- The application header and navigation appear.
- No “Invalid or expired Supabase session,” CORS, or internal-server error appears.
- Refreshing the browser keeps you signed in.

## 2. Create a Test Client

1. Open **Clients**.
2. Select **New client**.
3. Use a recognizable name such as `QA - Business Name - Your Initials`.
4. Keep the status as **Active**.
5. Enter optional retainer information only if you want to test those fields.
6. Create the client.
7. Open the new client and test the available tabs.
8. Add one contact with a test email address.
9. Add an internal note such as `Created during end-to-end testing`.

Expected result:

- The client appears in the client list and workspace selector.
- The client detail shows the new contact and note.
- Client health and counts display without errors.

## 3. Add Your Website

1. Select the new client in the header.
2. Open **Websites**.
3. Select **Add website**.
4. Enter the complete public URL, including `https://`.
5. Select the closest CMS or choose **Custom or other**.
6. Enter the business category, language, country, and target locations.
7. Keep Google selected as a target search engine.
8. Create the website.
9. Edit the website once and save a small change.

Expected result:

- The website appears in both the page and header website selector.
- The saved website settings remain after refreshing.
- The domain is displayed consistently across the workspace.

## 4. Add and Manage a Competitor

1. In **Websites**, select the website you created.
2. Add a real competitor domain relevant to the chosen business.
3. Give it a recognizable name and priority.
4. Edit its priority or notes.
5. Confirm the updated information remains after refreshing.

Expected result:

- The competitor is linked to the correct website.
- Create, edit, and delete controls work without server errors.

## 5. Run a Live Technical Audit

1. Open **Technical audits**.
2. Confirm the correct website is shown as the active website.
3. Select **Run live audit**.
4. Wait for the request to finish.
5. Open the newest crawl in the history.
6. Review the health score and issue counts.
7. If an issue exists, mark it resolved and reopen it.
8. Create a task from one audit issue when available.

Expected result:

- The platform requests the real website homepage.
- The result is marked as a **Live crawl**.
- HTTP status, title, meta description, H1, indexability, word count, and load time are evaluated.
- Missing title, description, H1, unsuccessful HTTP status, or `noindex` can produce findings.
- The crawl appears in history after refreshing.

Important limitation:

This testing release audits the selected homepage in the Supabase Edge runtime. It is not yet a multi-page enterprise crawler.

## 6. Test Keyword Research and Tracking

1. Open **Keywords**.
2. Enter a service or topic relevant to the selected website.
3. Run keyword research using the correct target location.
4. Review the generated ideas and intent labels.
5. Add at least three useful keywords to tracking.
6. Create a keyword group if the control is available.
7. Generate ranking history.
8. Test keyword filtering and CSV export.
9. Edit and delete one test keyword.

Expected result:

- Tracked keywords appear under the selected website.
- Keyword totals, movement, and position groups update.
- CSV export downloads successfully.
- Changes remain after refreshing.

Important limitation:

Keyword ideas and generated ranking history currently use structured testing data. They are not live Google ranking measurements.

## 7. Review SEO Performance

1. Open **SEO performance**.
2. Confirm the correct client and website appear.
3. Review SEO score, audit health, backlinks, tasks, competitors, and keyword widgets.
4. Change the selected website and confirm the dashboard updates.

Expected result:

- The dashboard never shows another client’s information.
- Empty sections explain that data is unavailable instead of crashing.
- The correct client name and website domain appear.

## 8. Test Tasks and Alerts

1. Open **Tasks and alerts**.
2. Create a task for the selected client and website.
3. Set its priority and deadline.
4. Open the task and change its status from **To do** to **In progress**.
5. Add a comment.
6. Add a public test URL as an attachment.
7. Test the list and board views.
8. Review workload, notifications, and alerts.
9. Delete the temporary task when finished.

Expected result:

- The task remains linked to the correct client and website.
- Status, comments, and attachment persist after refreshing.
- Workload and alert views load without errors.

## 9. Test AI Analyst Workflows

1. Open **AI analyst**.
2. Select the test client and website.
3. Run at least two workflows, such as:
   - Keyword research expansion
   - Technical audit summary
   - Content brief
4. Open the generated history item.
5. Approve one result and reject another.

Expected result:

- Each request is saved in history.
- Review status changes correctly.
- Generated output is clearly treated as an internal draft.

Important limitation:

The current testing release uses structured template output for AI workflows. It validates the workflow, storage, permissions, and review process, not paid model quality.

## 10. Build and Download a Report

1. Open **Reports**.
2. Confirm the correct active client is selected.
3. Select **Build report**.
4. Enter a title and reporting period.
5. Generate the draft.
6. Open the report and review its summary and metrics.
7. Generate the PDF.
8. Approve the report for the client.
9. Download the PDF and open it locally.

Expected result:

- The report displays the correct client name.
- Draft and approved statuses are clear.
- The downloaded file is a real `.pdf` that opens normally.
- No undefined values or blank client names appear.

## 11. Session and Navigation Checks

1. Refresh each major page once.
2. Open `/audits`, `/reports`, and `/seo-dashboard` directly in new tabs.
3. Resize the browser to a narrow mobile width.
4. Sign out.
5. Confirm protected pages return to the login screen.
6. Sign in again and confirm the workspace restores correctly.

Expected result:

- Direct URLs load instead of returning a 404.
- Navigation remains usable on mobile.
- Signing out removes access to protected pages.
- Signing back in does not show an expired-session error.

## 12. Clean Up Test Data

Delete only records you personally created during this test:

1. Delete temporary tasks and competitors.
2. Delete the test website if it is no longer needed.
3. Delete the client named with your `QA -` prefix.
4. Confirm unrelated clients and websites remain unchanged.

## How to Report a Bug

For every issue, provide:

- Page and action, for example `Technical audits > Run live audit`.
- Expected result.
- Actual result and exact error text.
- Screenshot or short screen recording.
- Browser, device, date, and time.
- Test client and website used.
- Whether refreshing or signing in again changed the result.
- Whether the problem happens every time or intermittently.

Never include passwords, access tokens, database URLs, or private customer information in a bug report.

## Final Pass Checklist

- [ ] Login and refresh work.
- [ ] Client, contact, and note creation work.
- [ ] Website settings persist.
- [ ] Competitor create, edit, and delete work.
- [ ] Live homepage audit completes.
- [ ] Audit issue resolution and task creation work.
- [ ] Keyword research, tracking, ranking generation, and export work.
- [ ] SEO dashboard shows the correct client and website.
- [ ] Task workflow, comments, attachments, workload, and alerts work.
- [ ] AI workflow history and review work.
- [ ] Report generation, approval, and PDF download work.
- [ ] Direct URLs, mobile layout, sign-out, and sign-in work.
- [ ] Test data is cleaned up safely.
