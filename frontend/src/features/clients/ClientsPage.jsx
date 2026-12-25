import { useEffect, useMemo, useState } from "react";
import { ArrowRight, Building2, FileText, Globe2, Mail, NotebookPen, Pencil, Plus, Search, Trash2, Users } from "lucide-react";
import { Link, useNavigate } from "react-router-dom";

import { Alert, Badge, Button, Checkbox, ConfirmationActions, DataTable, Dialog, EmptyState, ErrorState, Input, KpiCard, PageHeader, Panel, Select, Skeleton, Tabs, Textarea, Toolbar, useToast } from "../../components/ui/index.js";
import { countLabel, formatDate, formatDateTime } from "../../lib/formatDate.js";
import { taskStatusLabel } from "../../lib/workspaceLabels.js";
import { useAuth } from "../auth/AuthProvider.jsx";
import { fetchReports } from "../reports/reportApi.js";
import { fetchTasks } from "../tasks/taskApi.js";
import { useWorkspace } from "../workspace/WorkspaceProvider.jsx";
import {
  addClientContact,
  addClientNote,
  assignClientUser,
  createClient,
  deleteClient,
  deleteClientContact,
  deleteClientNote,
  fetchTeamMembers,
  inviteTeamMember,
  removeClientAssignment,
  setTeamMemberStatus,
  updateClient,
} from "./clientApi.js";

const emptyClient = { companyName: "", status: "active", retainerAmount: "", retainerCycle: "monthly" };
const emptyContact = { name: "", email: "", roleTitle: "", isPrimary: false };
const emptyInvite = { fullName: "", email: "", role: "analyst", password: "" };
const tabs = [{ value: "overview", label: "Overview" }, { value: "contacts", label: "Contacts" }, { value: "websites", label: "Websites" }, { value: "team", label: "Team" }, { value: "notes", label: "Notes" }, { value: "tasks", label: "Tasks" }, { value: "reports", label: "Reports" }];

/** @param {number | null | undefined} score */
function healthLabel(score) {
  return score == null ? "No audit yet" : score;
}

/**
 * @param {number | string | null | undefined} value
 * @param {string | undefined} cycle
 */
function money(value, cycle) {
  if (value == null) return "Not set";
  return `${new Intl.NumberFormat(undefined, { style: "currency", currency: "USD", maximumFractionDigits: 0 }).format(Number(value))}/${cycle ?? "month"}`;
}

export function ClientsPage() {
  const { user } = useAuth();
  const navigate = useNavigate();
  const workspace = useWorkspace();
  const { notify } = useToast();
  const canManage = ["admin", "seo_lead"].includes(user?.role ?? "");
  const [query, setQuery] = useState("");
  const [status, setStatus] = useState("all");
  const [sort, setSort] = useState("name");
  const [activeTab, setActiveTab] = useState("overview");
  const [createOpen, setCreateOpen] = useState(false);
  const [editOpen, setEditOpen] = useState(false);
  const [deleteOpen, setDeleteOpen] = useState(false);
  const [form, setForm] = useState(emptyClient);
  const [contact, setContact] = useState(emptyContact);
  const [note, setNote] = useState("");
  const [team, setTeam] = useState(/** @type {any[]} */ ([]));
  const [invite, setInvite] = useState(emptyInvite);
  const [assigneeId, setAssigneeId] = useState("");
  const [tasks, setTasks] = useState(/** @type {any[]} */ ([]));
  const [reports, setReports] = useState(/** @type {any[]} */ ([]));
  const [reportsStatus, setReportsStatus] = useState("idle");
  const [recordsStatus, setRecordsStatus] = useState("loading");
  const [error, setError] = useState("");
  const [isSaving, setIsSaving] = useState(false);
  const selected = workspace.clients.find((/** @type {any} */ client) => client.id === workspace.clientId) ?? null;

  useEffect(() => {
    if (!selected?.id) return undefined;
    const clientId = selected.id;
    let active = true;
    const timeout = window.setTimeout(() => {
      setRecordsStatus("loading");
      setTasks([]);
      fetchTasks(`?clientId=${encodeURIComponent(clientId)}`)
        .then((data) => { if (active) { setTasks(data.tasks ?? []); setRecordsStatus("ready"); } })
        .catch((requestError) => { if (active) { setError(requestError instanceof Error ? requestError.message : "Failed to load tasks"); setRecordsStatus("error"); } });
    }, 0);
    return () => { active = false; window.clearTimeout(timeout); };
  }, [selected?.id]);

  useEffect(() => {
    if (activeTab !== "reports" || !canManage || !selected?.id) return undefined;
    const clientId = selected.id;
    let active = true;
    const timeout = window.setTimeout(() => {
      setReportsStatus("loading");
      fetchReports(clientId)
        .then((data) => { if (active) { setReports(data.reports ?? []); setReportsStatus("ready"); } })
        .catch((requestError) => { if (active) { setError(requestError instanceof Error ? requestError.message : "Failed to load reports"); setReportsStatus("error"); } });
    }, 0);
    return () => { active = false; window.clearTimeout(timeout); };
  }, [activeTab, canManage, selected?.id]);

  useEffect(() => {
    if (activeTab !== "team" || !canManage) return undefined;
    let active = true;
    fetchTeamMembers()
      .then((data) => { if (active) setTeam(data.users ?? []); })
      .catch((requestError) => { if (active) setError(requestError instanceof Error ? requestError.message : "Failed to load team"); });
    return () => { active = false; };
  }, [activeTab, canManage]);

  const visibleClients = useMemo(() => workspace.clients.filter((/** @type {any} */ client) => {
    const haystack = [client.companyName, ...(client.contacts ?? []).flatMap((/** @type {any} */ item) => [item.name, item.email])].filter(Boolean).join(" ").toLowerCase();
    return (status === "all" || client.status === status) && haystack.includes(query.toLowerCase());
  }).sort((/** @type {any} */ a, /** @type {any} */ b) => sort === "health" ? (a.healthScore ?? 101) - (b.healthScore ?? 101) : sort === "newest" ? new Date(b.createdAt).getTime() - new Date(a.createdAt).getTime() : a.companyName.localeCompare(b.companyName)), [query, sort, status, workspace.clients]);
  const selectedTasks = tasks.filter((task) => task.clientId === selected?.id);
  const selectedReports = reports.filter((report) => report.clientId === selected?.id);
  const unassignedTeam = team.filter((member) => !member.assignedClientIds?.includes(selected?.id));

  /** @param {() => Promise<void>} callback */
  async function execute(callback) {
    setError(""); setIsSaving(true);
    try { await callback(); } catch (requestError) { setError(requestError instanceof Error ? requestError.message : "Request failed"); } finally { setIsSaving(false); }
  }

  /** @param {import("react").FormEvent<HTMLFormElement>} event */
  async function submitClient(event) {
    event.preventDefault();
    await execute(async () => {
      const response = await createClient({ ...form, retainerAmount: form.retainerAmount || null });
      await workspace.refreshClients(); workspace.setClientId(response.client.id); setForm(emptyClient); setCreateOpen(false); notify("Client workspace created", "success");
    });
  }

  /** @param {import("react").FormEvent<HTMLFormElement>} event */
  async function saveContact(event) {
    event.preventDefault();
    if (!selected) return;
    await execute(async () => { await addClientContact(selected.id, contact); setContact(emptyContact); await workspace.refreshClients(); notify("Contact added", "success"); });
  }

  /** @param {import("react").FormEvent<HTMLFormElement>} event */
  async function saveNote(event) {
    event.preventDefault();
    if (!selected) return;
    await execute(async () => { await addClientNote(selected.id, note); setNote(""); await workspace.refreshClients(); notify("Internal note added", "success"); });
  }

  /** @param {import("react").FormEvent<HTMLFormElement>} event */
  async function inviteMember(event) {
    event.preventDefault();
    if (!selected) return;
    await execute(async () => {
      await inviteTeamMember({ ...invite, clientId: selected.id });
      setInvite(emptyInvite);
      setTeam([]);
      await workspace.refreshClients();
      const data = await fetchTeamMembers();
      setTeam(data.users ?? []);
      notify("Teammate invited. They can sign up with this email, then be assigned tasks.", "success");
    });
  }

  async function assignMember() {
    if (!selected) return;
    const targetUserId = assigneeId;
    await execute(async () => {
      await assignClientUser(selected.id, targetUserId);
      setAssigneeId("");
      await workspace.refreshClients();
      setTeam((current) => current.map((member) => (member.id === targetUserId ? { ...member, assignedClientIds: [...member.assignedClientIds, selected.id] } : member)));
      notify("Team member assigned", "success");
    });
  }

  /** @param {string} contactId */
  async function removeContact(contactId) {
    if (!selected) return;
    await execute(async () => {
      await deleteClientContact(selected.id, contactId);
      await workspace.refreshClients();
      notify("Contact removed", "success");
    });
  }

  /** @param {string} noteId */
  async function removeNote(noteId) {
    if (!selected) return;
    await execute(async () => {
      await deleteClientNote(selected.id, noteId);
      await workspace.refreshClients();
      notify("Note removed", "success");
    });
  }

  /** @param {string} userId */
  async function unassignMember(userId) {
    if (!selected) return;
    await execute(async () => {
      await removeClientAssignment(selected.id, userId);
      await workspace.refreshClients();
      setTeam((current) => current.map((member) => (member.id === userId ? { ...member, assignedClientIds: (member.assignedClientIds ?? []).filter((/** @type {string} */ id) => id !== selected.id) } : member)));
      notify("Team member unassigned", "success");
    });
  }

  /** @param {any} member */
  async function toggleMemberStatus(member) {
    await execute(async () => {
      const next = member.isActive === false;
      await setTeamMemberStatus(member.id, next);
      setTeam((current) => current.map((item) => (item.id === member.id ? { ...item, isActive: next } : item)));
      notify(next ? "Team member reactivated" : "Team member deactivated", "success");
    });
  }

  const columns = [
    { key: "companyName", label: "Client", render: (/** @type {any} */ client) => <button className="client-name-button" onClick={() => { workspace.setClientId(client.id); setActiveTab("overview"); }} type="button"><strong>{client.companyName}</strong><small>{client.contacts?.find((/** @type {any} */ item) => item.isPrimary)?.email ?? client.contacts?.[0]?.email ?? "No primary contact"}</small></button> },
    { key: "status", label: "Status", render: (/** @type {any} */ client) => <Badge tone={client.status === "active" ? "success" : client.status === "paused" ? "warning" : "danger"}>{client.status}</Badge> },
    { key: "health", label: "Health", render: (/** @type {any} */ client) => client.healthScore == null ? <span>No audit yet</span> : <span className={`client-health client-health--${client.healthScore >= 80 ? "good" : client.healthScore >= 60 ? "watch" : "risk"}`}><i style={/** @type {import("react").CSSProperties} */ ({ "--health": `${client.healthScore}%` })} />{client.healthScore}</span> },
    { key: "websites", label: "Websites", render: (/** @type {any} */ client) => client.websites?.length ?? 0 },
    { key: "team", label: "Team", render: (/** @type {any} */ client) => client.assignments?.length ?? 0 },
    { key: "retainer", label: "Retainer", render: (/** @type {any} */ client) => money(client.retainerAmount, client.retainerCycle) },
  ];

  return <main className="page-shell clients-page">
    <PageHeader actions={canManage ? <Button icon={Plus} onClick={() => { setForm(emptyClient); setCreateOpen(true); }}>New client</Button> : null} description="Monitor account health, contacts, delivery ownership, and work across every client." eyebrow="Agency CRM" title="Clients" />
    {workspace.status === "error" ? <ErrorState action={<Button onClick={workspace.refreshClients}>Try again</Button>} description="The client portfolio could not be loaded." title="Clients unavailable" /> : null}
    {error ? <Alert tone="error" title="Client request failed">{error}</Alert> : null}
    <section className="client-kpis">{workspace.status === "loading" ? Array.from({ length: 4 }, (_, index) => <Skeleton key={index} lines={2} />) : <><KpiCard label="Total clients" value={workspace.clients.length} /><KpiCard label="Active" value={workspace.clients.filter((/** @type {any} */ client) => client.status === "active").length} /><KpiCard label="Needs attention" value={workspace.clients.filter((/** @type {any} */ client) => client.healthScore != null && client.healthScore < 80).length} /><KpiCard label="Managed websites" value={workspace.clients.reduce((/** @type {number} */ total, /** @type {any} */ client) => total + (client.websites?.length ?? 0), 0)} /></>}</section>
    <Toolbar label="Client filters"><Input label="Search clients" onChange={(/** @type {any} */ event) => setQuery(event.target.value)} placeholder="Name or company" value={query} /><Select label="Status" onChange={(/** @type {any} */ event) => setStatus(event.target.value)} value={status}><option value="all">All statuses</option><option value="active">Active</option><option value="paused">Paused</option><option value="churned">Churned</option></Select><Select label="Sort by" onChange={(/** @type {any} */ event) => setSort(event.target.value)} value={sort}><option value="name">Name</option><option value="health">Lowest health</option><option value="newest">Newest</option></Select></Toolbar>

    <Panel className="client-table-panel" description={workspace.status === "loading" ? "Loading clients" : `${visibleClients.length} client${visibleClients.length === 1 ? "" : "s"}`} title="Client portfolio">{workspace.status === "loading" ? <Skeleton lines={6} /> : <DataTable caption="Agency clients" columns={columns} empty={<EmptyState action={canManage ? <Button icon={Plus} onClick={() => { setForm(emptyClient); setCreateOpen(true); }}>Create client</Button> : null} description="Client accounts will appear here when they are available to you." icon={Building2} title="No clients found" />} rowClassName={(/** @type {any} */ client) => client.id === selected?.id ? "is-selected" : undefined} rows={visibleClients} />}</Panel>

    {selected ? <section className="client-detail"><div className="client-detail-heading"><div><span className="client-avatar">{selected.companyName.slice(0, 2).toUpperCase()}</span><div><h2>{selected.companyName}</h2><p>{countLabel(selected.websites?.length ?? 0, "website")} · {selected.assignments?.length ?? 0} team members</p></div></div><div className="audit-row-actions"><Badge tone={selected.status === "active" ? "success" : "warning"}>{selected.status}</Badge>{canManage ? <Button icon={Pencil} onClick={() => { setForm({ companyName: selected.companyName, status: selected.status, retainerAmount: selected.retainerAmount ?? "", retainerCycle: selected.retainerCycle ?? "monthly" }); setEditOpen(true); }} size="sm" variant="secondary">Edit</Button> : null}{canManage ? <Button icon={Trash2} onClick={() => setDeleteOpen(true)} size="sm" variant="danger">Delete</Button> : null}</div></div><Tabs active={activeTab} ariaLabel="Client detail sections" items={tabs.filter((item) => canManage || item.value !== "reports")} onChange={setActiveTab} /><div className="client-tab-content">
      {activeTab === "overview" ? <div className="client-overview-grid"><Panel title="Account summary"><dl className="detail-list"><div><dt>Health score</dt><dd>{healthLabel(selected.healthScore)}</dd></div><div><dt>Retainer</dt><dd>{money(selected.retainerAmount, selected.retainerCycle)}</dd></div><div><dt>Primary contact</dt><dd>{selected.contacts?.find((/** @type {any} */ item) => item.isPrimary)?.name ?? selected.contacts?.[0]?.name ?? "Not set"}</dd></div><div><dt>Open tasks</dt><dd>{selectedTasks.filter((task) => !["done", "cancelled"].includes(task.status)).length}</dd></div></dl></Panel><Panel title="Delivery risk"><div className="risk-summary"><span className={selected.healthScore == null ? "watch" : selected.healthScore >= 80 ? "good" : "watch"}>{selected.healthScore == null ? "No audit yet" : selected.healthScore >= 80 ? "Healthy" : "Needs attention"}</span><p>{selected.websites?.length ? "Website delivery is active." : "Add a website to begin SEO delivery."}</p><p>{selectedTasks.some((task) => task.deadline && new Date(task.deadline) < new Date() && task.status !== "done") ? "There are overdue tasks requiring attention." : "No overdue work is recorded."}</p></div></Panel></div> : null}
      {activeTab === "contacts" ? <Panel actions={canManage ? <form className="inline-record-form" onSubmit={saveContact}><Input aria-label="Contact name" onChange={(/** @type {any} */ event) => setContact({ ...contact, name: event.target.value })} placeholder="Name" required value={contact.name} /><Input aria-label="Contact email" onChange={(/** @type {any} */ event) => setContact({ ...contact, email: event.target.value })} placeholder="Email" required type="email" value={contact.email} /><Input aria-label="Contact role" onChange={(/** @type {any} */ event) => setContact({ ...contact, roleTitle: event.target.value })} placeholder="Role" value={contact.roleTitle} /><Checkbox checked={contact.isPrimary} label="Primary" onChange={(/** @type {any} */ event) => setContact({ ...contact, isPrimary: event.target.checked })} /><Button disabled={isSaving} size="sm" type="submit">Add</Button></form> : null} title="Contacts"><div className="record-list">{selected.contacts?.length ? selected.contacts.map((/** @type {any} */ item) => <div key={item.id}><span className="record-icon"><Mail size={16} /></span><span><strong>{item.name ?? "Unnamed contact"}</strong><small>{item.email ?? "No email"}{item.roleTitle ? ` · ${item.roleTitle}` : ""}</small></span>{item.isPrimary ? <Badge tone="info">Primary</Badge> : null}{canManage ? <Button disabled={isSaving} onClick={() => removeContact(item.id)} size="sm" variant="secondary">Remove</Button> : null}</div>) : <EmptyState description="Add the people who receive updates and reports." icon={Mail} title="No contacts" />}</div></Panel> : null}
      {activeTab === "websites" ? <Panel actions={<Link className="panel-link" to="/projects">Manage projects <ArrowRight size={14} /></Link>} title="Websites"><div className="record-list">{selected.websites?.length ? selected.websites.map((/** @type {any} */ site) => <div key={site.id}><span className="record-icon"><Globe2 size={16} /></span><button className="client-name-button" onClick={() => { workspace.setWebsiteId(site.id); navigate("/projects"); }} type="button"><strong>{site.domain}</strong><small>{site.cms ?? "Platform not set"} · {site.businessCategory ?? "Category not set"}</small></button><Badge tone={site.status === "active" ? "success" : "neutral"}>{site.status}</Badge></div>) : <EmptyState description="Connect the first website for this client." icon={Globe2} title="No websites" />}</div></Panel> : null}
      {activeTab === "team" ? <Panel actions={canManage ? <div className="team-assignment"><Select aria-label="Team member" onChange={(/** @type {any} */ event) => setAssigneeId(event.target.value)} value={assigneeId}><option value="">Select team member</option>{unassignedTeam.filter((m) => m.isActive !== false).map((member) => <option key={member.id} value={member.id}>{member.fullName ?? member.email} · {member.role}</option>)}</Select><Button disabled={!assigneeId || isSaving} onClick={assignMember} size="sm">Assign</Button></div> : null} title="Assigned team">{user?.role === "admin" ? <form autoComplete="off" className="inline-record-form" onSubmit={inviteMember}><Input aria-label="Teammate name" autoComplete="off" onChange={(/** @type {any} */ event) => setInvite({ ...invite, fullName: event.target.value })} placeholder="Name" required value={invite.fullName} /><Input aria-label="Teammate email" autoComplete="off" onChange={(/** @type {any} */ event) => setInvite({ ...invite, email: event.target.value })} placeholder="Email" required type="email" value={invite.email} /><Input aria-label="Initial password" autoComplete="new-password" onChange={(/** @type {any} */ event) => setInvite({ ...invite, password: event.target.value })} placeholder="Password" required type="password" value={invite.password} /><Select aria-label="Teammate role" onChange={(/** @type {any} */ event) => setInvite({ ...invite, role: event.target.value })} value={invite.role}><option value="analyst">Analyst</option><option value="content_writer">Content Writer</option><option value="seo_lead">SEO Lead</option></Select><Button disabled={isSaving} size="sm" type="submit">Invite</Button></form> : null}<div className="record-list">{selected.assignments?.length ? selected.assignments.map((/** @type {any} */ assignment) => { const dirMember = team.find((m) => m.id === assignment.user.id); return <div key={assignment.id}><span className="record-icon"><Users size={16} /></span><span><strong>{assignment.user.fullName ?? assignment.user.email}</strong><small>{assignment.user.role.name} · {assignment.user.email}</small></span>{canManage ? <div className="audit-row-actions">{user?.role === "admin" && dirMember && dirMember.id !== user.id ? <Button disabled={isSaving} onClick={() => toggleMemberStatus(dirMember)} size="sm" variant="secondary">{dirMember.isActive === false ? "Activate" : "Deactivate"}</Button> : null}<Button disabled={isSaving} onClick={() => unassignMember(assignment.user.id)} size="sm" variant="danger">Unassign</Button></div> : null}</div>; }) : <EmptyState description="Invite an SEO lead, analyst, or content writer, then assign them to this workspace." icon={Users} title="No team assigned" />}</div></Panel> : null}
      {activeTab === "notes" ? <Panel description="Visible to agency staff only. These notes never appear in the client portal." title="Internal notes">{canManage ? <form className="note-form" onSubmit={saveNote}><Textarea label="Add an internal note" onChange={(/** @type {any} */ event) => setNote(event.target.value)} placeholder="Context, decisions, or delivery risks..." required value={note} /><Button disabled={!note.trim() || isSaving} icon={NotebookPen} type="submit">Save note</Button></form> : null}<div className="note-timeline">{selected.notes?.length ? [...selected.notes].sort((/** @type {any} */ a, /** @type {any} */ b) => new Date(b.createdAt).getTime() - new Date(a.createdAt).getTime()).map((item) => <article key={item.id}><span /><div><p>{item.note}</p><small>{formatDateTime(item.createdAt)}</small>{canManage ? <Button disabled={isSaving} onClick={() => removeNote(item.id)} size="sm" variant="secondary">Delete</Button> : null}</div></article>) : <EmptyState description="Internal notes stay with the agency and are hidden from client users." icon={NotebookPen} title="No notes" />}</div></Panel> : null}
      {activeTab === "tasks" ? <Panel actions={<Link className="panel-link" to="/tasks">Open task workspace</Link>} title="Client tasks">{recordsStatus === "loading" ? <Skeleton lines={4} /> : recordsStatus === "error" ? <ErrorState description="Tasks for this client could not be loaded." title="Tasks unavailable" /> : <div className="record-list">{selectedTasks.length ? selectedTasks.slice(0, 10).map((task) => <div key={task.id}><span className="record-icon"><Search size={16} /></span><span><strong>{task.title}</strong><small>{task.priority} priority · {task.deadline ? formatDate(task.deadline) : "No deadline"}</small></span><Badge tone={task.status === "blocked" ? "danger" : task.status === "done" ? "success" : "neutral"}>{taskStatusLabel(task.status)}</Badge></div>) : <EmptyState description="Tasks linked to this client will appear here." title="No tasks" />}</div>}</Panel> : null}
      {activeTab === "reports" ? <Panel actions={<Link className="panel-link" to="/reports">Open report library</Link>} description="Drafts stay internal until a report is approved for the client." title="Reports">{reportsStatus === "loading" ? <Skeleton lines={4} /> : <div className="record-list">{selectedReports.length ? selectedReports.map((report) => <div key={report.id}><span className="record-icon"><FileText size={16} /></span><span><strong>{report.title}</strong><small>{formatDate(report.createdAt)}</small></span><Badge tone={report.status === "approved" ? "success" : "neutral"}>{report.status}</Badge></div>) : <EmptyState description="Generated reports for this client will appear here." icon={FileText} title="No reports" />}</div>}</Panel> : null}
    </div></section> : null}

    <Dialog description={`Update ${selected?.companyName ?? "this client"}.`} onClose={() => setEditOpen(false)} open={editOpen} title="Edit client"><form className="ui-form-stack" onSubmit={(event) => { event.preventDefault(); if (!selected) return; execute(async () => { await updateClient(selected.id, { ...form, retainerAmount: form.retainerAmount === "" ? null : Number(form.retainerAmount) }); setEditOpen(false); await workspace.refreshClients(); notify("Client updated", "success"); }); }}><Input label="Company name" onChange={(/** @type {any} */ event) => setForm({ ...form, companyName: event.target.value })} required value={form.companyName} /><Select label="Status" onChange={(/** @type {any} */ event) => setForm({ ...form, status: event.target.value })} value={form.status}><option value="active">Active</option><option value="paused">Paused</option><option value="churned">Churned</option></Select><div className="ui-form-grid"><Input label="Retainer amount" min="0" onChange={(/** @type {any} */ event) => setForm({ ...form, retainerAmount: event.target.value })} type="number" value={form.retainerAmount} /><Select label="Billing cycle" onChange={(/** @type {any} */ event) => setForm({ ...form, retainerCycle: event.target.value })} value={form.retainerCycle}><option value="monthly">Monthly</option><option value="quarterly">Quarterly</option><option value="annual">Annual</option></Select></div><div className="ui-confirm-actions"><Button onClick={() => setEditOpen(false)} variant="secondary">Cancel</Button><Button disabled={isSaving} type="submit">{isSaving ? "Saving..." : "Save client"}</Button></div></form></Dialog>
    <Dialog description={selected ? `${selected.companyName} and its websites, keywords, tasks, and reports will be removed.` : ""} onClose={() => setDeleteOpen(false)} open={deleteOpen} title="Delete client"><ConfirmationActions confirmLabel={isSaving ? "Deleting..." : "Delete client"} destructive onCancel={() => setDeleteOpen(false)} onConfirm={() => { if (!selected) return; execute(async () => { await deleteClient(selected.id); setDeleteOpen(false); await workspace.refreshClients(); notify("Client deleted", "success"); }); }} /></Dialog>
    <Dialog description="Create an account for a new agency client." onClose={() => setCreateOpen(false)} open={createOpen} title="New client"><form className="ui-form-stack" onSubmit={submitClient}><Input label="Company name" onChange={(/** @type {any} */ event) => setForm({ ...form, companyName: event.target.value })} required value={form.companyName} /><Select label="Status" onChange={(/** @type {any} */ event) => setForm({ ...form, status: event.target.value })} value={form.status}><option value="active">Active</option><option value="paused">Paused</option></Select><div className="ui-form-grid"><Input label="Retainer amount" min="0" onChange={(/** @type {any} */ event) => setForm({ ...form, retainerAmount: event.target.value })} type="number" value={form.retainerAmount} /><Select label="Billing cycle" onChange={(/** @type {any} */ event) => setForm({ ...form, retainerCycle: event.target.value })} value={form.retainerCycle}><option value="monthly">Monthly</option><option value="quarterly">Quarterly</option><option value="annual">Annual</option></Select></div>{error ? <Alert tone="error">{error}</Alert> : null}<div className="ui-confirm-actions"><Button onClick={() => setCreateOpen(false)} variant="secondary">Cancel</Button><Button disabled={isSaving} type="submit">{isSaving ? "Creating..." : "Create client"}</Button></div></form></Dialog>
  </main>;
}
