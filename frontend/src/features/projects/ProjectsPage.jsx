import { useCallback, useEffect, useState } from "react";
import { Globe2, Pencil, Plus, Shield, Trash2, Users } from "lucide-react";

import {
  Alert,
  Badge,
  Button,
  Checkbox,
  ConfirmationActions,
  DataTable,
  Dialog,
  EmptyState,
  Input,
  KpiCard,
  PageHeader,
  Panel,
  Select,
  Skeleton,
  Tabs,
  Toolbar,
  useToast,
} from "../../components/ui/index.js";
import { countryDefaultLocale } from "../../shared/seoDisplay.js";
import { fetchWorkspaceTeam, inviteWorkspaceMember, updateWorkspaceMemberRole } from "../auth/authApi.js";
import { useAuth } from "../auth/AuthProvider.jsx";
import { useWorkspace } from "../workspace/WorkspaceProvider.jsx";
import { connectProjectGsc, createProject, deleteProject, revokeProjectShareToken, rotateProjectShareToken, updateProject } from "./projectApi.ts";

const emptyProject = {
  domain: "",
  name: "",
  industryTag: "general",
  cms: "Custom",
  businessCategory: "",
  primaryCountry: "Australia",
  preferredLocale: "en-AU",
  targetLocations: "Australia",
  targetSearchEngines: ["google"],
  status: "active",
};

const emptyInvite = {
  email: "",
  fullName: "",
  password: "",
  role: "analyst",
};

export function ProjectsPage() {
  const { user } = useAuth();
  const workspace = useWorkspace();
  const { notify } = useToast();
  const canEditProjects = ["admin", "seo_lead"].includes(user?.role);
  const canViewTeam = ["admin", "seo_lead"].includes(user?.role);
  const isAdmin = user?.role === "admin";

  const [tab, setTab] = useState("projects");
  const [form, setForm] = useState(emptyProject);
  const [editingId, setEditingId] = useState("");
  const [dialogOpen, setDialogOpen] = useState(false);
  const [deleteTarget, setDeleteTarget] = useState(/** @type {any} */ (null));
  const [shareLink, setShareLink] = useState(/** @type {any} */ (null));
  const [gscForm, setGscForm] = useState({ propertyUri: "", refreshToken: "" });
  const [team, setTeam] = useState(/** @type {any[]} */ ([]));
  const [teamStatus, setTeamStatus] = useState("idle");
  const [invite, setInvite] = useState(emptyInvite);
  const [isSaving, setIsSaving] = useState(false);
  const [error, setError] = useState("");

  const loadTeam = useCallback(async () => {
    if (!canViewTeam) return;
    setTeamStatus("loading");
    try {
      const response = await fetchWorkspaceTeam();
      setTeam(response.members ?? []);
      setTeamStatus("ready");
    } catch (reqErr) {
      setTeamStatus("error");
      setError(reqErr instanceof Error ? reqErr.message : "Unable to load workspace team.");
    }
  }, [canViewTeam]);

  useEffect(() => {
    if (tab === "team" && canViewTeam) {
      loadTeam();
    }
  }, [canViewTeam, loadTeam, tab]);

  function openCreate() {
    setEditingId("");
    setForm(emptyProject);
    setError("");
    setDialogOpen(true);
  }

  /** @param {any} project */
  function openEdit(project) {
    setEditingId(project.id);
    setForm({
      domain: project.domain ?? "",
      name: project.name ?? "",
      industryTag: project.industryTag ?? "general",
      cms: project.cms ?? "Custom",
      businessCategory: project.businessCategory ?? "",
      primaryCountry: project.primaryCountry ?? "Australia",
      preferredLocale: project.preferredLocale ?? "en-AU",
      targetLocations: Array.isArray(project.targetLocations) ? project.targetLocations.join(", ") : "",
      targetSearchEngines: Array.isArray(project.targetSearchEngines) ? project.targetSearchEngines : ["google"],
      status: project.status ?? "active",
    });
    setError("");
    setDialogOpen(true);
  }

  /** @param {string} engine */
  function toggleEngine(engine) {
    setForm((current) => ({
      ...current,
      targetSearchEngines: current.targetSearchEngines.includes(engine)
        ? current.targetSearchEngines.filter((item) => item !== engine)
        : [...current.targetSearchEngines, engine],
    }));
  }

  /** @param {import("react").FormEvent<HTMLFormElement>} event */
  async function submitProject(event) {
    event.preventDefault();
    setError("");
    setIsSaving(true);
    const payload = {
      domain: form.domain,
      name: form.name.trim() || undefined,
      industryTag: form.industryTag.trim() || "general",
      cms: form.cms || null,
      businessCategory: form.businessCategory.trim() || null,
      primaryCountry: form.primaryCountry.trim() || "Australia",
      preferredLocale: form.preferredLocale,
      targetLocations: form.targetLocations.split(",").map((s) => s.trim()).filter(Boolean),
      targetSearchEngines: form.targetSearchEngines.length ? form.targetSearchEngines : ["google"],
      status: /** @type {"active" | "paused"} */ (form.status === "paused" ? "paused" : "active"),
    };
    try {
      const response = editingId
        ? await updateProject(editingId, payload)
        : await createProject({ ...payload, clientId: workspace.clientId || undefined });
      await workspace.refreshProjects();
      if (response.project?.id) workspace.setProjectId(response.project.id);
      setDialogOpen(false);
      notify(editingId ? "Project updated" : "Project created", "success");
    } catch (reqErr) {
      setError(reqErr instanceof Error ? reqErr.message : "Could not save project.");
    } finally {
      setIsSaving(false);
    }
  }

  async function confirmDelete() {
    if (!deleteTarget) return;
    setError("");
    setIsSaving(true);
    try {
      await deleteProject(deleteTarget.id);
      await workspace.refreshProjects();
      setDeleteTarget(null);
      notify("Project deleted", "success");
    } catch (reqErr) {
      setError(reqErr instanceof Error ? reqErr.message : "Could not delete project.");
    } finally {
      setIsSaving(false);
    }
  }

  async function rotateShare() {
    if (!workspace.projectId) return;
    setError("");
    setIsSaving(true);
    try {
      const data = await rotateProjectShareToken(workspace.projectId);
      setShareLink(data);
      notify("Share link rotated", "success");
    } catch (reqErr) {
      setError(reqErr instanceof Error ? reqErr.message : "Could not rotate the share link.");
    } finally {
      setIsSaving(false);
    }
  }

  async function revokeShare() {
    if (!workspace.projectId) return;
    setError("");
    setIsSaving(true);
    try {
      await revokeProjectShareToken(workspace.projectId);
      setShareLink(null);
      notify("Share link revoked", "success");
    } catch (reqErr) {
      setError(reqErr instanceof Error ? reqErr.message : "Could not revoke the share link.");
    } finally {
      setIsSaving(false);
    }
  }

  /** @param {import("react").FormEvent<HTMLFormElement>} event */
  async function submitGsc(event) {
    event.preventDefault();
    if (!workspace.projectId) return;
    setError("");
    setIsSaving(true);
    try {
      await connectProjectGsc(workspace.projectId, {
        propertyUri: gscForm.propertyUri,
        refreshToken: gscForm.refreshToken || undefined,
      });
      setGscForm({ ...gscForm, refreshToken: "" });
      notify("Search Console property saved", "success");
    } catch (reqErr) {
      setError(reqErr instanceof Error ? reqErr.message : "Could not save Search Console credentials.");
    } finally {
      setIsSaving(false);
    }
  }

  /** @param {import("react").FormEvent<HTMLFormElement>} event */
  async function submitInvite(event) {
    event.preventDefault();
    setError("");
    setIsSaving(true);
    try {
      await inviteWorkspaceMember({
        email: invite.email,
        fullName: invite.fullName,
        password: invite.password,
        role: /** @type {"admin" | "seo_lead" | "analyst" | "content_writer"} */ (invite.role),
      });
      setInvite(emptyInvite);
      await loadTeam();
      notify("Team member invited", "success");
    } catch (reqErr) {
      setError(reqErr instanceof Error ? reqErr.message : "Could not invite team member.");
    } finally {
      setIsSaving(false);
    }
  }

  /**
   * @param {string} memberId
   * @param {any} patch
   */
  async function changeMember(memberId, patch) {
    setError("");
    setIsSaving(true);
    try {
      await updateWorkspaceMemberRole(memberId, patch);
      await loadTeam();
      notify("Member permissions updated", "success");
    } catch (reqErr) {
      setError(reqErr instanceof Error ? reqErr.message : "Could not update team member.");
    } finally {
      setIsSaving(false);
    }
  }

  const tabs = [
    { value: "projects", label: "Projects", icon: Globe2 },
    ...(canViewTeam ? [{ value: "team", label: "Team & RBAC", icon: Users }] : []),
  ];

  const projectColumns = [
    {
      key: "name",
      label: "Project",
      render: (/** @type {any} */ project) => (
        <button className="client-name-button" onClick={() => workspace.setProjectId(project.id)} type="button">
          <strong>{project.name}</strong>
          <small>{project.domain}</small>
        </button>
      ),
    },
    { key: "industryTag", label: "Industry", render: (/** @type {any} */ project) => project.industryTag },
    { key: "market", label: "Market", render: (/** @type {any} */ project) => `${project.primaryCountry ?? "Global"} · ${project.preferredLocale ?? "en"}` },
    { key: "status", label: "Status", render: (/** @type {any} */ project) => <Badge tone={project.status === "active" ? "success" : "warning"}>{project.status}</Badge> },
    { key: "seoScore", label: "Health", render: (/** @type {any} */ project) => (project.seoScore != null ? project.seoScore : "—") },
    ...(canEditProjects
      ? [{
        key: "actions",
        label: "Actions",
        render: (/** @type {any} */ project) => (
          <div className="audit-row-actions">
            <Button icon={Pencil} onClick={() => openEdit(project)} size="sm" variant="secondary">Edit</Button>
            <Button icon={Trash2} onClick={() => setDeleteTarget(project)} size="sm" variant="danger">Delete</Button>
          </div>
        ),
      }]
      : []),
  ];

  return (
    <main className="page-shell websites-page">
      <PageHeader
        actions={canEditProjects ? <Button icon={Plus} onClick={openCreate}>New project</Button> : null}
        description="Manage tenant-isolated SEO website workspaces and team role access controls."
        eyebrow={workspace.workspace?.name ?? "Workspace"}
        title="Projects & Team"
      />

      {error ? <Alert tone="error" title="Request failed">{error}</Alert> : null}

      <section className="client-kpis">
        <KpiCard label="Total projects" value={workspace.projects.length} />
        <KpiCard label="Active" value={workspace.projects.filter((/** @type {any} */ p) => p.status === "active").length} />
        <KpiCard label="Active project" value={workspace.selectedProject?.domain ?? "None"} />
        <KpiCard label="Your role" value={user?.role ?? "—"} />
      </section>

      <Toolbar label="Projects workspace sections">
        <Tabs active={tab} ariaLabel="Projects and team tabs" items={tabs} onChange={setTab} />
      </Toolbar>

      {tab === "projects" ? (
        <Panel description={`${workspace.projects.length} project(s) scoped strictly to this workspace.`} title="Workspace projects">
          {workspace.status === "loading" ? (
            <Skeleton lines={5} />
          ) : (
            <DataTable
              caption="Workspace projects"
              columns={projectColumns}
              empty={
                <EmptyState
                  action={canEditProjects ? <Button icon={Plus} onClick={openCreate}>Create first project</Button> : null}
                  description="Add a website domain to begin crawling, keyword telemetry, and AI agent workflows."
                  icon={Globe2}
                  title="No projects yet"
                />
              }
              rowClassName={(/** @type {any} */ project) => (project.id === workspace.projectId ? "is-selected" : undefined)}
              rows={workspace.projects}
            />
          )}
        </Panel>
      ) : null}

      {tab === "projects" && canEditProjects && workspace.selectedProject ? (
        <div className="client-overview-grid">
          <Panel description="A public read-only audit link. Rotating it invalidates the previous URL." title="Client share link">
            <p className="muted">{workspace.selectedProject.domain}</p>
            {shareLink?.sharePath ? <code>{shareLink.sharePath}</code> : null}
            <div className="ui-inline-actions">
              <Button disabled={isSaving} onClick={rotateShare}>Rotate share link</Button>
              <Button disabled={isSaving} onClick={revokeShare} variant="ghost">Revoke</Button>
            </div>
          </Panel>
          <Panel description="Paste a Search Console property and refresh token. Tokens are encrypted at rest." title="Search Console">
            <form className="ui-form-stack" onSubmit={submitGsc}>
              <Input label="Property URI" onChange={(/** @type {any} */ e) => setGscForm({ ...gscForm, propertyUri: e.target.value })} placeholder="sc-domain:example.com" required value={gscForm.propertyUri} />
              <Input label="Refresh token" onChange={(/** @type {any} */ e) => setGscForm({ ...gscForm, refreshToken: e.target.value })} type="password" value={gscForm.refreshToken} />
              <Button disabled={isSaving} type="submit">Save connection</Button>
            </form>
          </Panel>
        </div>
      ) : null}

      {tab === "team" && canViewTeam ? (
        <div className="client-overview-grid">
          {isAdmin ? (
            <Panel description="Assign workspace roles (`admin`, `seo_lead`, `analyst`, `content_writer`)." title="Invite team member">
              <form className="ui-form-stack" onSubmit={submitInvite}>
                <Input label="Full name" onChange={(/** @type {any} */ e) => setInvite({ ...invite, fullName: e.target.value })} required value={invite.fullName} />
                <Input label="Work email" onChange={(/** @type {any} */ e) => setInvite({ ...invite, email: e.target.value })} required type="email" value={invite.email} />
                <Input hint="Min 8 chars with letters & numbers" label="Initial password" onChange={(/** @type {any} */ e) => setInvite({ ...invite, password: e.target.value })} required type="password" value={invite.password} />
                <Select label="Role" onChange={(/** @type {any} */ e) => setInvite({ ...invite, role: e.target.value })} value={invite.role}>
                  <option value="seo_lead">SEO Lead</option>
                  <option value="analyst">Analyst</option>
                  <option value="content_writer">Content Writer</option>
                  <option value="admin">Admin</option>
                </Select>
                <Button disabled={isSaving} icon={Plus} type="submit">{isSaving ? "Saving..." : "Invite member"}</Button>
              </form>
            </Panel>
          ) : null}

          <Panel description={`${team.length} workspace member(s)`} title="Team directory">
            {teamStatus === "loading" ? (
              <Skeleton lines={5} />
            ) : (
              <div className="record-list">
                {team.map((member) => (
                  <div key={member.id}>
                    <span className="record-icon"><Shield size={16} /></span>
                    <span>
                      <strong>{member.fullName}</strong>
                      <small>{member.email} · {member.isActive ? "Active" : "Disabled"}</small>
                    </span>
                    {isAdmin && member.id !== user?.id ? (
                      <div className="audit-row-actions">
                        <Select
                          aria-label={`Role for ${member.email}`}
                          disabled={isSaving}
                          onChange={(/** @type {any} */ e) => changeMember(member.id, { role: e.target.value })}
                          value={member.role}
                        >
                          <option value="admin">Admin</option>
                          <option value="seo_lead">SEO Lead</option>
                          <option value="analyst">Analyst</option>
                          <option value="content_writer">Content Writer</option>
                        </Select>
                        <Button
                          disabled={isSaving}
                          onClick={() => changeMember(member.id, { isActive: !member.isActive })}
                          size="sm"
                          variant="secondary"
                        >
                          {member.isActive ? "Deactivate" : "Activate"}
                        </Button>
                      </div>
                    ) : (
                      <Badge tone={member.isActive ? "success" : "danger"}>{member.role}</Badge>
                    )}
                  </div>
                ))}
              </div>
            )}
          </Panel>
        </div>
      ) : null}

      <Dialog
        description="Configure target domain, industry classification, and regional locale."
        onClose={() => setDialogOpen(false)}
        open={dialogOpen}
        title={editingId ? "Edit project" : "New project"}
      >
        <form className="website-form" onSubmit={submitProject}>
          <Input label="Domain" onChange={(/** @type {any} */ e) => setForm({ ...form, domain: e.target.value })} placeholder="rrcw.com.au" required value={form.domain} />
          <div className="ui-form-grid">
            <Input label="Project name" onChange={(/** @type {any} */ e) => setForm({ ...form, name: e.target.value })} placeholder="RR Car Wash" value={form.name} />
            <Input label="Industry tag" onChange={(/** @type {any} */ e) => setForm({ ...form, industryTag: e.target.value })} placeholder="general" value={form.industryTag} />
          </div>
          <div className="ui-form-grid">
            <Select label="CMS platform" onChange={(/** @type {any} */ e) => setForm({ ...form, cms: e.target.value })} value={form.cms}>
              <option>Custom</option>
              <option>WordPress</option>
              <option>Shopify</option>
              <option>Webflow</option>
              <option>Wix</option>
            </Select>
            <Select label="Status" onChange={(/** @type {any} */ e) => setForm({ ...form, status: e.target.value })} value={form.status}>
              <option value="active">Active</option>
              <option value="paused">Paused</option>
            </Select>
          </div>
          <Input label="Business category" onChange={(/** @type {any} */ e) => setForm({ ...form, businessCategory: e.target.value })} placeholder="e.g. Car Wash & Detailing" value={form.businessCategory} />
          <div className="ui-form-grid">
            <Input
              label="Primary country"
              onChange={(/** @type {any} */ e) => {
                const next = e.target.value;
                setForm((cur) => ({ ...cur, primaryCountry: next, preferredLocale: countryDefaultLocale(next, cur.preferredLocale) }));
              }}
              value={form.primaryCountry}
            />
            <Select label="Preferred locale" onChange={(/** @type {any} */ e) => setForm({ ...form, preferredLocale: e.target.value })} value={form.preferredLocale}>
              <option value="en-AU">English (Australia)</option>
              <option value="en-US">English (US)</option>
              <option value="en-GB">English (UK)</option>
              <option value="en-IN">English (India)</option>
              <option value="en-CA">English (Canada)</option>
            </Select>
          </div>
          <Input hint="Comma-separated target cities/states" label="Target locations" onChange={(/** @type {any} */ e) => setForm({ ...form, targetLocations: e.target.value })} value={form.targetLocations} />
          <fieldset className="website-engine-options">
            <legend>Search engines</legend>
            <Checkbox checked={form.targetSearchEngines.includes("google")} label="Google" onChange={() => toggleEngine("google")} />
            <Checkbox checked={form.targetSearchEngines.includes("bing")} label="Bing" onChange={() => toggleEngine("bing")} />
          </fieldset>
          <div className="ui-confirm-actions">
            <Button onClick={() => setDialogOpen(false)} variant="secondary">Cancel</Button>
            <Button disabled={isSaving} type="submit">{isSaving ? "Saving..." : editingId ? "Save project" : "Create project"}</Button>
          </div>
        </form>
      </Dialog>

      <Dialog
        description={deleteTarget ? `Delete project "${deleteTarget.name}" (${deleteTarget.domain})?` : ""}
        onClose={() => setDeleteTarget(null)}
        open={Boolean(deleteTarget)}
        title="Delete project"
      >
        <ConfirmationActions
          confirmLabel={isSaving ? "Deleting..." : "Delete project"}
          destructive
          onCancel={() => setDeleteTarget(null)}
          onConfirm={confirmDelete}
        />
      </Dialog>
    </main>
  );
}
