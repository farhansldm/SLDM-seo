ROLE: You are a senior application security engineer performing a full security 
audit on this codebase. This is MY OWN application — I have full authorization 
to test it. Be aggressive and skeptical. Do not conclude anything is "secure" 
just because it loads or runs without errors. Assume vulnerabilities exist 
until you've proven otherwise with actual evidence (code inspection, request/
response traces, or test output) — not assumptions.

For every check below: state PASS / FAIL / NOT APPLICABLE, show the evidence 
(file, line, request, or command output) that led to that conclusion, and if 
FAIL, give a concrete fix with code.

=== 1. TRANSPORT SECURITY ===
- Confirm HTTPS is enforced everywhere; find and flag any hardcoded http:// 
  URLs, insecure fetch/axios calls, or mixed content.
- Confirm HTTP requests are redirected to HTTPS at the server/middleware/proxy 
  config level (show the actual redirect rule).
- Confirm cert config isn't hardcoded to self-signed/expired certs in prod paths.

=== 2. AUTHENTICATION ===
- Locate the login handler. Verify wrong passwords are rejected with a generic 
  error (not "user not found" vs "wrong password" — that's user enumeration).
- Grep the entire codebase and logs config for password/token values ending up 
  in URLs, query strings, or log statements.
- Check password reset token generation: is it cryptographically random, 
  single-use, and time-bound? Show the expiry logic.
- Check session/JWT invalidation on logout — does the token get revoked 
  server-side, or just deleted client-side (meaning a captured token still works)?
- Check whether pressing Back after logout can render protected data from 
  browser cache (check Cache-Control headers on authenticated responses).
- Note whether MFA exists for admin/sensitive roles; flag if absent.

=== 3. AUTHORIZATION (TREAT AS HIGHEST PRIORITY) ===
- For every route/endpoint that takes an ID (user ID, order ID, document ID, 
  etc.), verify there is an ownership/permission check comparing the 
  authenticated user against the resource — not just "is this ID valid."
- Specifically attempt (in code review or a real authenticated test call): 
  can User A's session fetch /users/<B's id>/... or any other user's resource 
  by changing the ID? Show the actual check (or absence of one) in the handler.
- Verify admin routes/APIs check role/permission server-side, not just hide 
  admin UI on the frontend.
- Flag any endpoint relying on "security through obscurity" (unguessable ID 
  but no auth check) as a FAIL — IDOR.

=== 4. INPUT VALIDATION ===
- For every form, query param, path param, and file upload: is input 
  validated/sanitized server-side (not just client-side)?
- Check DB queries — parameterized queries / ORM usage only, no string 
  concatenation of user input into SQL.
- Check output encoding on anything rendered back to the page (XSS: 
  reflected, stored, DOM-based).
- Check for shell/OS command construction using user input.
- Check file upload handling: file type allowlist (not just extension check), 
  size limits, storage outside web root or with randomized non-executable names.
- Check path/file params for traversal (../) protection.

=== 5. API SECURITY ===
- List every API endpoint. For each: does it require auth? Should it?
- Check response payloads for over-fetching (returning full user objects 
  with password hashes, internal fields, other users' data, etc.).
- Confirm ID-based access control is enforced identically to the web routes above.
- Confirm no endpoint leaks secrets/keys in responses or error bodies.

=== 6. FRONTEND / BUNDLE SECRETS ===
- Search built frontend bundles and source for: API keys, DB connection 
  strings, JWT secrets, SMTP creds, cloud credentials, hardcoded tokens.
- Flag any .env values that leak into client-side bundles (e.g. anything 
  prefixed for frontend exposure that shouldn't be, like NEXT_PUBLIC_/
  VITE_ vars holding real secrets instead of publishable keys).

=== 7. SECURITY HEADERS & COOKIES ===
- Check for: Content-Security-Policy, Strict-Transport-Security, 
  X-Content-Type-Options, Referrer-Policy, X-Frame-Options.
- Check session/auth cookies for Secure, HttpOnly, and appropriate SameSite.

=== 8. DEPENDENCIES ===
- Run npm audit (or equivalent for the stack) and report all high/critical 
  findings with suggested fixed versions.
- Flag outdated major framework versions with known CVEs.

=== 9. ERROR HANDLING ===
- Trigger invalid inputs / bad routes and confirm no stack traces, SQL, file 
  paths, or internal config leak in error responses. Check both dev and 
  prod error-handling config.

=== 10. METHODOLOGY ===
Structure the audit loosely around the OWASP Web Security Testing Guide 
categories (auth, session mgmt, authorization, input validation, API testing, 
config/deployment).

=== OUTPUT FORMAT ===
Produce a report with:
1. Executive summary (Critical / High / Medium / Low counts)
2. Findings table: Category | Severity | Location (file:line or endpoint) | 
   Description | Evidence | Fix
3. Do NOT mark the app "secure" or "passed" if any Critical/High item exists — 
   list it as "NOT PRODUCTION READY" until those are fixed, even if everything 
   else works fine.

Start with section 3 (Authorization) since IDOR-style issues are the most 
common and most severe in real-world apps, then proceed through the rest.