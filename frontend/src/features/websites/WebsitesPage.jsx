import { useEffect, useState } from "react";
import { BarChart3, ExternalLink, Globe2, Pencil, Plus, Radar, Settings2, Trash2 } from "lucide-react";
import { Link } from "react-router-dom";

import { Alert, Badge, Button, Checkbox, ConfirmationActions, Dialog, EmptyState, ErrorState, IconButton, Input, PageHeader, Panel, Select, Skeleton, Tabs, Toolbar, useToast } from "../../components/ui/index.js";
import { useWorkspace } from "../workspace/WorkspaceProvider.jsx";
import { countLabel, formatDate } from "../../lib/formatDate.js";
import { countryDefaultLocale, performanceDataLabel, searchEngineLabels } from "../../lib/workspaceLabels.js";
import { fetchSeoSummary } from "../seo-dashboard/seoDashboardApi.js";
import { queueProjectGscSync } from "../keywords/telemetryApi.ts";
import { connectGsc, createCompetitor, createWebsite, deleteCompetitor, deleteWebsite, disconnectGsc, updateCompetitor, updateWebsite } from "./websiteApi.js";

const emptyWebsite = { domain: "", cms: "WordPress", businessCategory: "", preferredLocale: "en-AU", primaryCountry: "Australia", targetLocations: "Australia", targetSearchEngines: ["google"], status: "active", isMock: false };
const emptyCompetitor = { domain: "", name: "", priority: "medium", source: "manual" };
const websiteTabs = [{ value: "overview", label: "Overview", icon: BarChart3 }, { value: "settings", label: "Settings", icon: Settings2 }, { value: "competitors", label: "Competitors", icon: Radar }];

/** @param {string} value */
function domainName(value) {
  const candidate = value.trim();
  if (!candidate) return "";
  try { return new URL(candidate.includes("://") ? candidate : `https://${candidate}`).hostname; } catch { return candidate; }
}

/** @param {any} website */
function toForm(website) {
  if (!website) return emptyWebsite;
  return { domain: website.domain, cms: website.cms ?? "WordPress", businessCategory: website.businessCategory ?? "", preferredLocale: website.preferredLocale ?? "en-US", primaryCountry: website.primaryCountry ?? "United States", targetLocations: Array.isArray(website.targetLocations) ? website.targetLocations.join(", ") : "", targetSearchEngines: Array.isArray(website.targetSearchEngines) ? website.targetSearchEngines : ["google"], status: website.status, isMock: Boolean(website.isMock) };
}

export function WebsitesPage() {
  const workspace = useWorkspace();
  const { notify } = useToast();
  const selected = workspace.websites.find((/** @type {any} */ website) => website.id === workspace.websiteId) ?? null;
  const [activeTab, setActiveTab] = useState("overview");
  const [websiteDialog, setWebsiteDialog] = useState(false);
  const [competitorDialog, setCompetitorDialog] = useState(false);
  const [editing, setEditing] = useState(false);
  const [form, setForm] = useState(emptyWebsite);
  const [competitor, setCompetitor] = useState(emptyCompetitor);
  const [competitorToRemove, setCompetitorToRemove] = useState(/** @type {any} */ (null));
  const [websiteToRemove, setWebsiteToRemove] = useState(false);
  const [error, setError] = useState("");
  const [isSaving, setIsSaving] = useState(false);
  const [performance, setPerformance] = useState(/** @type {any} */ (null));
  const [gscPropertyUri, setGscPropertyUri] = useState("");
  const [gscServiceJson, setGscServiceJson] = useState("");
  const [gscRefreshToken, setGscRefreshToken] = useState("");
  const [gscSaving, setGscSaving] = useState(false);
  const [gscMessage, setGscMessage] = useState("");
  const selectedId = selected?.id;

  useEffect(() => {
    setGscPropertyUri(selected?.gscPropertyUri ?? (selected?.domain ? `sc-domain:${selected.domain}` : ""));
    setGscServiceJson("");
    setGscRefreshToken("");
    setGscMessage("");
  }, [selected?.id, selected?.gscPropertyUri, selected?.domain]);

  useEffect(() => {
    if (!selectedId || activeTab !== "overview") return undefined;
    let active = true;
    fetchSeoSummary(selectedId).then(({ freshness }) => {
      if (active) setPerformance({ websiteId: selectedId, freshness });
    }).catch(() => {
      if (active) setPerformance({ websiteId: selectedId, error: true });
    });
    return () => { active = false; };
  }, [selectedId, activeTab]);

  const dataState = performance?.websiteId === selectedId
    ? performance?.error ? "Data status unavailable" : performanceDataLabel(performance?.freshness)
    : "Checking data status";

  function openCreate() {
    setEditing(false);
    const country = workspace.selectedClient?.primaryCountry ?? "Australia";
    setForm({ ...emptyWebsite, primaryCountry: country, preferredLocale: countryDefaultLocale(country) });
    setWebsiteDialog(true);
  }
  function openEdit() { if (!selected) return; setEditing(true); setForm(toForm(selected)); setWebsiteDialog(true); }
  /** @param {string} engine */
  function toggleEngine(engine) { setForm((current) => ({ ...current, targetSearchEngines: current.targetSearchEngines.includes(engine) ? current.targetSearchEngines.filter((item) => item !== engine) : [...current.targetSearchEngines, engine] })); }

  /** @param {import("react").FormEvent<HTMLFormElement>} event */
  async function submitWebsite(event) {
    event.preventDefault(); setError(""); setIsSaving(true);
    try {
      if (!workspace.clientId) throw new Error("Select a client from the workspace header first");
      const input = { ...form, domain: domainName(form.domain), targetLocations: form.targetLocations.split(",").map((value) => value.trim()).filter(Boolean) };
      if (!input.targetSearchEngines.length) throw new Error("Choose at least one search engine");
      const response = editing && selected ? await updateWebsite(selected.id, input) : await createWebsite(workspace.clientId, input);
      await Promise.all([workspace.refreshWebsites(), workspace.refreshClients()]);
      workspace.setWebsiteId(response.website.id);
      setWebsiteDialog(false); notify(editing ? "Website settings updated" : "Website workspace created", "success");
    } catch (requestError) { setError(requestError instanceof Error ? requestError.message : "Website request failed"); } finally { setIsSaving(false); }
  }

  /**
   * @param {string} competitorId
   * @param {string} priority
   */
  async function changeCompetitorPriority(competitorId, priority) {
    setError("");
    try {
      await updateCompetitor(competitorId, { priority });
      await workspace.refreshWebsites();
      notify("Competitor priority updated", "success");
    } catch (requestError) { setError(requestError instanceof Error ? requestError.message : "Competitor update failed"); }
  }

  async function removeWebsite() {
    if (!selected) return;
    setError(""); setIsSaving(true);
    try {
      await deleteWebsite(selected.id);
      await Promise.all([workspace.refreshWebsites(), workspace.refreshClients()]);
      setWebsiteToRemove(false);
      notify("Website deleted", "success");
    } catch (requestError) { setError(requestError instanceof Error ? requestError.message : "Failed to delete website"); } finally { setIsSaving(false); }
  }

  async function removeCompetitor() {
    if (!competitorToRemove) return;
    setError(""); setIsSaving(true);
    try {
      await deleteCompetitor(competitorToRemove.id);
      await workspace.refreshWebsites();
      setCompetitorToRemove(null);
      notify("Competitor removed", "success");
    } catch (requestError) { setError(requestError instanceof Error ? requestError.message : "Failed to remove competitor"); } finally { setIsSaving(false); }
  }

  /** @param {import("react").FormEvent<HTMLFormElement>} event */
  async function addCompetitor(event) {
    event.preventDefault(); setError(""); setIsSaving(true);
    try {
      if (!selected) throw new Error("Select a website first");
      await createCompetitor(selected.id, { ...competitor, domain: domainName(competitor.domain) });
      setCompetitor(emptyCompetitor); await workspace.refreshWebsites(); setCompetitorDialog(false); notify("Competitor added", "success");
    } catch (requestError) { setError(requestError instanceof Error ? requestError.message : "Failed to add competitor"); } finally { setIsSaving(false); }
  }

  /** @param {import("react").FormEvent<HTMLFormElement>} event */
  async function saveGscConnection(event) {
    event.preventDefault();
    if (!selected) return;
    setError(""); setGscMessage(""); setGscSaving(true);
    try {
      const payload = /** @type {{ propertyUri: string, serviceAccountJson?: string, refreshToken?: string }} */ ({ propertyUri: gscPropertyUri.trim() });
      if (gscServiceJson.trim()) payload.serviceAccountJson = gscServiceJson.trim();
      if (gscRefreshToken.trim()) payload.refreshToken = gscRefreshToken.trim();
      await connectGsc(selected.id, payload);
      setGscServiceJson(""); setGscRefreshToken("");
      await workspace.refreshWebsites();
      setGscMessage("Google Search Console connected securely. Click Sync 28 days to pull traffic & queries.");
      notify("Google Search Console connected", "success");
    } catch (requestError) {
      setError(requestError instanceof Error ? requestError.message : "Failed to connect Google Search Console");
    } finally {
      setGscSaving(false);
    }
  }

  async function removeGscConnection() {
    if (!selected) return;
    setError(""); setGscMessage(""); setGscSaving(true);
    try {
      await disconnectGsc(selected.id);
      await workspace.refreshWebsites();
      notify("Google Search Console credentials removed", "info");
    } catch (requestError) {
      setError(requestError instanceof Error ? requestError.message : "Failed to disconnect Google Search Console");
    } finally {
      setGscSaving(false);
    }
  }

  async function triggerGscSyncFromSettings() {
    if (!selected) return;
    setError(""); setGscMessage(""); setGscSaving(true);
    try {
      const queued = await queueProjectGscSync(selected.id);
      setGscMessage(`Queued 28-day GSC sync (${queued.startDate} to ${queued.endDate}). Check SEO Performance in ~1 minute.`);
      notify("GSC sync queued", "success");
    } catch (requestError) {
      setError(requestError instanceof Error ? requestError.message : "Failed to queue GSC sync");
    } finally {
      setGscSaving(false);
    }
  }

  return <main className="page-shell websites-page">
    <PageHeader actions={<Button disabled={!workspace.clientId} icon={Plus} onClick={openCreate}>Add website</Button>} description="Configure website targets, search markets, and competitors inside the active client workspace." eyebrow="Website portfolio" title="Websites" />
    {error ? <Alert tone="error" title="Website request failed">{error}</Alert> : null}
    <Toolbar label="Website context"><div className="website-client-context"><span>Active client</span><strong>{workspace.selectedClient?.companyName ?? "Select a client from the header"}</strong><small>{workspace.websitesStatus === "loading" ? "Loading websites" : `${workspace.websites.length} website${workspace.websites.length === 1 ? "" : "s"}`}</small></div><Select label="Website" onChange={(/** @type {any} */ event) => workspace.setWebsiteId(event.target.value)} value={workspace.websiteId}><option value="">Select website</option>{workspace.websites.map((/** @type {any} */ website) => <option key={website.id} value={website.id}>{website.domain}</option>)}</Select>{selected ? <Button icon={Pencil} onClick={openEdit} variant="secondary">Edit settings</Button> : null}{selected ? <Button icon={Trash2} onClick={() => setWebsiteToRemove(true)} variant="danger">Delete website</Button> : null}</Toolbar>

    {workspace.status === "error" ? <Panel className="website-empty-panel"><ErrorState action={<Button onClick={workspace.refreshClients}>Try again</Button>} description="The active client could not be loaded." title="Workspace unavailable" /></Panel> : workspace.websitesStatus === "error" ? <Panel className="website-empty-panel"><ErrorState action={<Button onClick={() => workspace.refreshWebsites().catch(() => { })}>Try again</Button>} description="Websites for this client could not be loaded." title="Websites unavailable" /></Panel> : workspace.status === "loading" || workspace.websitesStatus === "loading" ? <Panel className="website-empty-panel"><Skeleton lines={6} /></Panel> : !workspace.clientId ? <Panel className="website-empty-panel"><EmptyState description="Choose a client in the workspace header before adding or managing websites." icon={Globe2} title="Select a client" /></Panel> : !selected ? <Panel className="website-empty-panel"><EmptyState action={<Button icon={Plus} onClick={openCreate}>Add first website</Button>} description="Create a website workspace for SEO research, audits, tasks, and reporting." icon={Globe2} title="No websites for this client" /></Panel> : <>
      <section className="website-identity"><div><span className="website-favicon"><Globe2 size={22} /></span><div><h2>{selected.domain}</h2><p>{selected.businessCategory ?? "Business category not set"} · {selected.cms ?? "Platform not set"}</p></div></div><div><Badge tone={selected.status === "active" ? "success" : "neutral"}>{selected.status}</Badge><a aria-label={`Open ${selected.domain}`} href={`https://${selected.domain}`} rel="noreferrer" target="_blank"><ExternalLink size={17} /></a></div></section>
      <Tabs active={activeTab} ariaLabel="Website sections" items={websiteTabs} onChange={setActiveTab} />
      <section className="website-tab-content">
        {activeTab === "overview" ? <div className="website-overview-grid"><Panel title="Workspace readiness"><dl className="detail-list"><div><dt>CMS</dt><dd>{selected.cms ?? "Not set"}</dd></div><div><dt>Locale</dt><dd>{selected.preferredLocale ?? "Not set"}</dd></div><div><dt>Primary market</dt><dd>{selected.primaryCountry ?? "Not set"}</dd></div><div><dt>SEO score</dt><dd>{selected.seoScore ?? "No audit"}</dd></div></dl></Panel><Panel title="Targeting"><div className="website-targets"><div><span>Locations</span><p>{Array.isArray(selected.targetLocations) && selected.targetLocations.length ? selected.targetLocations.join(", ") : "No locations configured"}</p></div><div><span>Search engines</span><p>{searchEngineLabels(selected.targetSearchEngines)}</p></div><div><span>Data state</span><Badge tone={selected.isMock ? "warning" : "info"}>{dataState}</Badge></div></div></Panel><Panel actions={<Link className="panel-link" to="/audits">Open audits</Link>} title="Technical health"><EmptyState description={selected.lastAuditAt ? `Last audited ${formatDate(selected.lastAuditAt)}` : "Run the first crawl to establish technical health."} icon={BarChart3} title={selected.seoScore != null ? `SEO score ${selected.seoScore}` : "No audit baseline"} /></Panel></div> : null}
        {activeTab === "settings" ? <div className="website-overview-grid"><Panel actions={<Button icon={Pencil} onClick={openEdit} size="sm" variant="secondary">Edit</Button>} title="Search configuration"><dl className="settings-list"><div><dt>Domain</dt><dd>{selected.domain}</dd></div><div><dt>Website platform</dt><dd>{selected.cms ?? "Not set"}</dd></div><div><dt>Business category</dt><dd>{selected.businessCategory ?? "Not set"}</dd></div><div><dt>Content language</dt><dd>{selected.preferredLocale ?? "Not set"}</dd></div><div><dt>Primary country</dt><dd>{selected.primaryCountry ?? "Not set"}</dd></div><div><dt>Target locations</dt><dd>{selected.targetLocations?.join?.(", ") || "Not set"}</dd></div><div><dt>Search engines</dt><dd>{searchEngineLabels(selected.targetSearchEngines)}</dd></div></dl></Panel><Panel actions={<Badge tone={selected.gscConnected ? "success" : "warning"}>{selected.gscConnected ? "Connected" : "Not connected"}</Badge>} description="Connect this website to Google Search Console for automatic clicks, impressions, CTR, and query position syncs. Credentials are encrypted with AES-256-GCM." title="Google Search Console"><form className="ui-form-stack" onSubmit={saveGscConnection}>{gscMessage ? <Alert tone="success">{gscMessage}</Alert> : null}<Input hint="Example: sc-domain:example.com.au or https://example.com.au/" label="Property URI" onChange={(/** @type {any} */ event) => setGscPropertyUri(event.target.value)} placeholder={`sc-domain:${selected.domain}`} required value={gscPropertyUri} /><div className="ui-form-stack"><label className="ui-field-label" htmlFor="gsc-sa-file">Service Account JSON (recommended)</label><input accept=".json,application/json" id="gsc-sa-file" onChange={async (event) => { const file = event.target.files?.[0]; if (file) setGscServiceJson(await file.text()); }} type="file" /><textarea className="ui-textarea" onChange={(event) => setGscServiceJson(event.target.value)} placeholder='Paste Google Service Account JSON (must include "client_email" and "private_key") — leave blank to keep existing credentials' rows={4} value={gscServiceJson} /></div><Input hint="Optional alternative to Service Account JSON (requires gsc_client_id & gsc_client_secret in env.php)" label="OAuth2 refresh token (optional)" onChange={(/** @type {any} */ event) => setGscRefreshToken(event.target.value)} placeholder="Leave blank if using Service Account JSON" value={gscRefreshToken} /><div className="ui-confirm-actions">{selected.gscConnected ? <><Button disabled={gscSaving} onClick={triggerGscSyncFromSettings} type="button" variant="secondary">Sync 28 days</Button><Button disabled={gscSaving} onClick={removeGscConnection} type="button" variant="danger">Disconnect</Button></> : null}<Button disabled={gscSaving || !gscPropertyUri.trim()} type="submit">{gscSaving ? "Saving..." : selected.gscConnected ? "Update GSC" : "Connect GSC"}</Button></div></form></Panel></div> : null}
        {activeTab === "competitors" ? <Panel actions={<Button icon={Plus} onClick={() => setCompetitorDialog(true)} size="sm">Add competitor</Button>} description="Domains compared against this website" title="Competitors"><div className="competitor-grid">{selected.competitors?.length ? selected.competitors.map((/** @type {any} */ item) => { const verifiedLinks = (item.backlinks ?? []).filter((/** @type {any} */ b) => b.source !== "mock").length; return <article key={item.id}><div><span className="record-icon"><Radar size={17} /></span><span><strong>{item.name || item.domain}</strong><small>{item.domain} · {verifiedLinks ? countLabel(verifiedLinks, "verified link") : "Manual watchlist (unverified)"}</small></span></div><div className="competitor-actions"><Select aria-label={`Priority for ${item.domain}`} onChange={(/** @type {any} */ event) => changeCompetitorPriority(item.id, event.target.value)} value={item.priority}><option value="high">High</option><option value="medium">Medium</option><option value="low">Low</option></Select><IconButton icon={Trash2} label={`Remove ${item.domain}`} onClick={() => setCompetitorToRemove(item)} size="sm" /></div></article>; }) : <EmptyState action={<Button icon={Plus} onClick={() => setCompetitorDialog(true)}>Add competitor</Button>} description="Add the domains this website competes with in organic search." icon={Radar} title="No competitors" />}</div></Panel> : null}
      </section>
    </>}

    <Dialog description={editing ? "Update targeting and website metadata." : `Add a website to ${workspace.selectedClient?.companyName ?? "this client"}.`} onClose={() => setWebsiteDialog(false)} open={websiteDialog} title={editing ? "Edit website" : "Add website"}><form className="website-form" onSubmit={submitWebsite}><Input label="Domain" onChange={(/** @type {any} */ event) => setForm({ ...form, domain: event.target.value })} placeholder="example.com" required value={form.domain} /><div className="ui-form-grid"><Select label="Website platform" onChange={(/** @type {any} */ event) => setForm({ ...form, cms: event.target.value })} value={form.cms}><option>WordPress</option><option>Shopify</option><option>Webflow</option><option>Wix</option><option>Squarespace</option><option value="Custom">Custom or other</option></Select><Select label="Status" onChange={(/** @type {any} */ event) => setForm({ ...form, status: event.target.value })} value={form.status}><option value="active">Active</option><option value="paused">Paused</option></Select></div><Input label="Business category" onChange={(/** @type {any} */ event) => setForm({ ...form, businessCategory: event.target.value })} placeholder="e.g. Dental clinic" value={form.businessCategory} /><div className="ui-form-grid"><Select label="Content language" onChange={(/** @type {any} */ event) => setForm({ ...form, preferredLocale: event.target.value })} value={form.preferredLocale}><option value="en-US">English (US)</option><option value="en-AU">English (Australia)</option><option value="en-GB">English (UK)</option><option value="en-CA">English (Canada)</option><option value="en-NZ">English (New Zealand)</option><option value="en-SG">English (Singapore)</option><option value="en-IN">English (India)</option><option value="hi-IN">Hindi (India)</option></Select><Input label="Primary country" onChange={(/** @type {any} */ event) => { const nextCountry = event.target.value; setForm((current) => ({ ...current, primaryCountry: nextCountry, preferredLocale: !editing || current.preferredLocale === countryDefaultLocale(current.primaryCountry) ? countryDefaultLocale(nextCountry) : current.preferredLocale })); }} value={form.primaryCountry} /></div><Input hint="Separate multiple locations with commas" label="Target locations" onChange={(/** @type {any} */ event) => setForm({ ...form, targetLocations: event.target.value })} value={form.targetLocations} /><fieldset className="website-engine-options"><legend>Search engines</legend><Checkbox checked={form.targetSearchEngines.includes("google")} label="Google" onChange={() => toggleEngine("google")} /><Checkbox checked={form.targetSearchEngines.includes("bing")} label="Bing" onChange={() => toggleEngine("bing")} /></fieldset>{error ? <Alert tone="error">{error}</Alert> : null}<div className="ui-confirm-actions"><Button onClick={() => setWebsiteDialog(false)} variant="secondary">Cancel</Button><Button disabled={isSaving} type="submit">{isSaving ? "Saving..." : editing ? "Save changes" : "Create website"}</Button></div></form></Dialog>
    <Dialog description={`Track another domain against ${selected?.domain ?? "this website"}.`} onClose={() => setCompetitorDialog(false)} open={competitorDialog} title="Add competitor"><form className="ui-form-stack" onSubmit={addCompetitor}><Input label="Competitor domain" onChange={(/** @type {any} */ event) => setCompetitor({ ...competitor, domain: event.target.value })} placeholder="competitor.com" required value={competitor.domain} /><Input label="Display name" onChange={(/** @type {any} */ event) => setCompetitor({ ...competitor, name: event.target.value })} placeholder="Optional" value={competitor.name} /><Select label="Priority" onChange={(/** @type {any} */ event) => setCompetitor({ ...competitor, priority: event.target.value })} value={competitor.priority}><option value="high">High</option><option value="medium">Medium</option><option value="low">Low</option></Select>{error ? <Alert tone="error">{error}</Alert> : null}<div className="ui-confirm-actions"><Button onClick={() => setCompetitorDialog(false)} variant="secondary">Cancel</Button><Button disabled={isSaving} type="submit">{isSaving ? "Adding..." : "Add competitor"}</Button></div></form></Dialog>
    <Dialog description={competitorToRemove ? `${competitorToRemove.domain} will be removed from comparison for this website.` : ""} onClose={() => setCompetitorToRemove(null)} open={Boolean(competitorToRemove)} title="Remove competitor"><ConfirmationActions confirmLabel={isSaving ? "Removing..." : "Remove competitor"} destructive onCancel={() => setCompetitorToRemove(null)} onConfirm={removeCompetitor} /></Dialog>
    <Dialog description={selected ? `${selected.domain} and its keywords, audits, and tasks will be removed from ${workspace.selectedClient?.companyName ?? "this client"}.` : ""} onClose={() => setWebsiteToRemove(false)} open={websiteToRemove} title="Delete website"><ConfirmationActions confirmLabel={isSaving ? "Deleting..." : "Delete website"} destructive onCancel={() => setWebsiteToRemove(false)} onConfirm={removeWebsite} /></Dialog>
  </main>;
}
