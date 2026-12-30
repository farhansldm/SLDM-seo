import { useEffect, useMemo, useRef, useState } from "react";
import { Bell, Columns3, List, MessageSquare, Paperclip, Plus, RefreshCw, Trash2, Users } from "lucide-react";
import { Link, useSearchParams } from "react-router-dom";

import { countLabel, dueDateLabel, formatDateTime } from "../../lib/formatDate.js";
import { taskStatusLabel } from "../../lib/workspaceLabels.js";

import { Alert, Badge, Button, ContextSummary, Dialog, Drawer, EmptyState, ErrorState, Input, PageHeader, Panel, Select, Skeleton, StatusIndicator, Tabs, Textarea, Toolbar, useToast } from "../../components/ui/index.js";
import { fetchTeamMembers } from "../clients/clientApi.js";
import { useAuth } from "../auth/AuthProvider.jsx";
import { useWorkspace } from "../workspace/WorkspaceProvider.jsx";
import {
  addTaskAttachment,
  addTaskComment,
  createTask,
  deleteTask,
  fetchAlerts,
  fetchMyTasks,
  fetchNotifications,
  fetchTask,
  fetchTasks,
  fetchWorkload,
  readNotification,
  resolveAlert,
  updateTask,
} from "./taskApi.js";

const emptyTask = { ownerId: "", assignedTo: "", title: "", category: "technical_seo", priority: "medium", status: "todo", deadline: "" };
const statuses = ["todo", "in_progress", "blocked", "done", "cancelled"];
const boardColumns = ["todo", "in_progress", "blocked", "done"];

/** @param {string | number | Date | null | undefined} value */
function formatDate(value) {
  return formatDateTime(value, "No deadline");
}

/** @param {string} value */
function toIsoDeadline(value) {
  if (!value) return null;
  const parsed = new Date(value);
  return Number.isNaN(parsed.getTime()) ? null : parsed.toISOString();
}

/** @param {unknown} priority */
function priorityLabel(priority) {
  const clean = String(priority ?? "medium").trim();
  return clean ? `${clean[0].toUpperCase()}${clean.slice(1)}` : "Medium";
}

/** @param {string} priority */
function priorityTone(priority) {
  return priority === "urgent" || priority === "high" ? "danger" : priority === "medium" ? "warning" : "neutral";
}

/** @param {string} status */
function statusTone(status) {
  return status === "done" ? "success" : status === "blocked" ? "danger" : status === "in_progress" ? "info" : "neutral";
}

export function TasksPage() {
  const { user } = useAuth();
  const { clientId, selectedClient, selectedWebsite, websiteId } = useWorkspace();
  const { notify } = useToast();
  const [searchParams, setSearchParams] = useSearchParams();
  const canManage = user?.role === "admin" || user?.role === "seo_lead";
  const isSpecialist = user?.role === "content_writer" || user?.role === "analyst";
  const [view, setView] = useState(isSpecialist ? "mine" : "list");
  const [tasks, setTasks] = useState(/** @type {any[]} */ ([]));
  const [selected, setSelected] = useState(/** @type {any} */ (null));
  const [form, setForm] = useState(emptyTask);
  const [createOpen, setCreateOpen] = useState(false);
  const [comment, setComment] = useState("");
  const [fileUrl, setFileUrl] = useState("");
  const [ownerId, setOwnerId] = useState("");
  const [assigneeId, setAssigneeId] = useState("");
  const [team, setTeam] = useState(/** @type {any[]} */ ([]));
  const [workload, setWorkload] = useState(/** @type {any} */ (null));
  const [notifications, setNotifications] = useState(/** @type {any[]} */ ([]));
  const [alerts, setAlerts] = useState(/** @type {any[]} */ ([]));
  const [scopeToClient, setScopeToClient] = useState(false);
  const [error, setError] = useState("");
  const [isLoading, setIsLoading] = useState(false);
  const submitLock = useRef(false);

  const viewTabs = [
    ...(canManage ? [{ value: "list", label: "List", icon: List }] : []),
    ...(canManage ? [{ value: "board", label: "Board", icon: Columns3 }] : []),
    { value: "mine", label: "My work", icon: Users },
    ...(canManage ? [{ value: "workload", label: "Workload", icon: Users }] : []),
    ...(canManage ? [{ value: "alerts", label: "Alerts", icon: Bell }] : []),
  ];

  /** @param {() => Promise<void>} callback */
  async function run(callback) {
    setError("");
    setIsLoading(true);
    try { await callback(); } catch (requestError) { setError(requestError instanceof Error ? requestError.message : "Task request failed"); } finally { setIsLoading(false); }
  }

  async function loadTasks(nextView = view) {
    const response = nextView === "mine" ? await fetchMyTasks() : await fetchTasks();
    setTasks(response.tasks);
    return response.tasks;
  }

  /** @param {string} id */
  async function openTask(id) {
    const response = await fetchTask(id);
    setSelected(response.task);
    setOwnerId(response.task.ownerId ?? "");
    setAssigneeId(response.task.assignedTo ?? "");
  }

  async function loadInbox() {
    const response = await fetchNotifications();
    setNotifications(response.notifications);
    if (canManage) setAlerts((await fetchAlerts()).alerts);
  }

  const deepLinkTaskId = searchParams.get("task");

  useEffect(() => {
    let active = true;
    const timeout = window.setTimeout(async () => {
      setIsLoading(true);
      setError("");
      try {
        const taskData = isSpecialist ? await fetchMyTasks() : await fetchTasks();
        if (!active) return;
        setTasks(taskData.tasks ?? []);
      } catch (requestError) {
        if (active) setError(requestError instanceof Error ? requestError.message : "Failed to load tasks");
      } finally {
        if (active) setIsLoading(false);
      }
    }, 0);
    return () => { active = false; window.clearTimeout(timeout); };
  }, [isSpecialist]);

  useEffect(() => {
    if (!deepLinkTaskId) return undefined;
    let active = true;
    fetchTask(deepLinkTaskId)
      .then((detail) => {
        if (active) {
          setSelected(detail.task);
          setOwnerId(detail.task.ownerId ?? "");
          setAssigneeId(detail.task.assignedTo ?? "");
        }
      })
      .catch((requestError) => {
        if (active) setError(requestError instanceof Error ? requestError.message : "Failed to load task");
      });
    return () => { active = false; };
  }, [deepLinkTaskId]);

  const openTaskId = selected?.id;
  useEffect(() => {
    if (!canManage || (!createOpen && !openTaskId)) return undefined;
    let active = true;
    fetchTeamMembers()
      .then((data) => { if (active) setTeam(data.users ?? []); })
      .catch((requestError) => { if (active) setError(requestError instanceof Error ? requestError.message : "Failed to load team members"); });
    return () => { active = false; };
  }, [canManage, createOpen, openTaskId]);

  const assignableTeam = useMemo(() => {
    const targetClientId = selected?.clientId || clientId;
    if (!targetClientId) return team;
    const assigned = team.filter((member) => member.assignedClientIds?.includes(targetClientId));
    return assigned.length ? assigned : team;
  }, [clientId, selected?.clientId, team]);

  /** @param {string} nextView */
  async function switchView(nextView) {
    setView(nextView);
    await run(async () => {
      if (nextView === "workload") setWorkload(await fetchWorkload());
      else if (nextView === "alerts") await loadInbox();
      else await loadTasks(nextView === "board" || nextView === "list" ? "list" : nextView);
    });
  }

  /** @param {import("react").FormEvent<HTMLFormElement>} event */
  async function submitTask(event) {
    event.preventDefault();
    if (isLoading || submitLock.current) return;
    submitLock.current = true;
    try {
      await run(async () => {
        if (!clientId) throw new Error("Select a client from the workspace header first");
        const response = await createTask({
          ...form,
          clientId,
          websiteId: websiteId || null,
          ownerId: form.ownerId || user?.id || null,
          assignedTo: form.assignedTo || null,
          deadline: toIsoDeadline(form.deadline),
        });
        setForm(emptyTask);
        setCreateOpen(false);
        notify("Task created", "success");
        await loadTasks(view === "mine" ? "mine" : "list");
        if (response.task?.id) await openTask(response.task.id);
      });
    } finally {
      submitLock.current = false;
    }
  }

  /** @param {string} status */
  async function changeStatus(status) {
    await run(async () => {
      const response = await updateTask(selected.id, { status });
      setSelected(response.task);
      notify("Task status updated", "success");
      await loadTasks(view === "mine" ? "mine" : "list");
    });
  }

  async function changeOwner() {
    await run(async () => {
      const response = await updateTask(selected.id, { ownerId: ownerId || null });
      setSelected(response.task);
      setOwnerId(response.task.ownerId ?? "");
      notify(ownerId ? "Task owner updated" : "Task owner cleared", "success");
      await loadTasks(view === "mine" ? "mine" : "list");
    });
  }

  async function changeAssignee() {
    await run(async () => {
      const response = await updateTask(selected.id, { assignedTo: assigneeId || null });
      setSelected(response.task);
      setAssigneeId(response.task.assignedTo ?? "");
      notify(assigneeId ? "Task reassigned" : "Task unassigned", "success");
      await loadTasks(view === "mine" ? "mine" : "list");
    });
  }

  async function addComment() {
    await run(async () => {
      const response = await addTaskComment(selected.id, comment);
      setComment("");
      if (response.task) {
        setSelected(response.task);
        setAssigneeId(response.task.assignedTo ?? "");
      } else {
        await openTask(selected.id);
      }
      notify("Comment added", "success");
    });
  }

  async function addAttachment() {
    await run(async () => {
      const raw = fileUrl.trim();
      const candidate = /^https?:\/\//i.test(raw) ? raw : `https://${raw}`;
      let url;
      try { url = new URL(candidate); } catch { throw new Error("Attachment must be an http or https URL"); }
      if (!["http:", "https:"].includes(url.protocol)) throw new Error("Attachment must be an http or https URL");
      const response = await addTaskAttachment(selected.id, candidate);
      setFileUrl("");
      if (response.task) {
        setSelected(response.task);
        setAssigneeId(response.task.assignedTo ?? "");
      } else {
        await openTask(selected.id);
      }
      notify("Attachment added", "success");
    });
  }

  function closeDrawer() {
    setSelected(null);
    if (searchParams.has("task")) {
      const next = new URLSearchParams(searchParams);
      next.delete("task");
      setSearchParams(next, { replace: true });
    }
  }

  const visibleTasks = useMemo(
    () => (scopeToClient && clientId ? tasks.filter((task) => task.clientId === clientId) : tasks),
    [clientId, scopeToClient, tasks],
  );

  const boardGroups = useMemo(() => boardColumns.map((status) => ({
    status,
    tasks: visibleTasks.filter((task) => task.status === status),
  })), [visibleTasks]);

  return (
    <main className="page-shell tasks-page">
      <PageHeader
        actions={canManage ? <Button icon={Plus} onClick={() => setCreateOpen(true)}>New task</Button> : null}
        description="Assign SEO work, track delivery, collaborate on tasks, and respond to deadlines."
        eyebrow="Agency operations"
        title="Tasks and alerts"
      />

      <Toolbar label="Task views">
        <ContextSummary label="Scope" value={scopeToClient && selectedClient ? `${selectedClient.companyName}${selectedWebsite ? ` · ${selectedWebsite.domain}` : ""}` : "All accessible clients"} />
        <Tabs active={view} ariaLabel="Task views" items={viewTabs} onChange={switchView} />
        {clientId ? (
          <Button onClick={() => setScopeToClient((current) => !current)} size="sm" variant="secondary">
            {scopeToClient ? "Show all clients" : `Only ${selectedClient?.companyName ?? "active client"}`}
          </Button>
        ) : null}
        <Button
          disabled={isLoading}
          icon={RefreshCw}
          onClick={() => run(async () => {
            if (view === "workload") setWorkload(await fetchWorkload());
            else if (view === "alerts") await loadInbox();
            else await loadTasks(view === "mine" ? "mine" : "list");
          })}
          variant="secondary"
        >
          Refresh
        </Button>
      </Toolbar>

      {error ? <Alert tone="error" title="Task request failed">{error}</Alert> : null}

      {view === "workload" ? (
        <section aria-label="Manager workload" className="workload-grid">
          {isLoading && !workload ? <Skeleton lines={5} /> : (
            <>
              {(workload?.workload ?? []).map((/** @type {any} */ item) => (
                <article key={item.user.id}>
                  <strong>{item.user.fullName ?? item.user.email}</strong>
                  <span>{item.user.role}</span>
                  <dl>
                    <dt>Total</dt><dd>{item.total}</dd>
                    <dt>In progress</dt><dd>{item.inProgress}</dd>
                    <dt>Blocked</dt><dd>{item.blocked}</dd>
                    <dt>Overdue</dt><dd>{item.overdue}</dd>
                  </dl>
                </article>
              ))}
              <Panel description="Tasks waiting for an owner" title="Unassigned"><strong>{workload?.unassigned ?? 0}</strong></Panel>
            </>
          )}
        </section>
      ) : null}

      {view === "alerts" ? (
        <section className="task-inbox">
          <Panel title="Notifications">
            {notifications.length ? notifications.map((item) => (
              <button className={item.isRead ? "read" : ""} key={item.id} onClick={() => run(async () => { await readNotification(item.id); await loadInbox(); })} type="button">
                {item.message}
              </button>
            )) : <EmptyState description="Assignment and deadline notices will appear here." icon={Bell} title="No notifications" />}
          </Panel>
          <Panel title="Open alerts">
            {alerts.length ? alerts.map((item) => (
              <button key={item.id} onClick={() => run(async () => { await resolveAlert(item.id); await loadInbox(); notify("Alert resolved", "success"); })} type="button">
                <strong>{item.title}</strong>
                <span>{item.severity} priority</span>
              </button>
            )) : <EmptyState description="Ranking, audit, and deadline alerts will appear here." icon={Bell} title="No open alerts" />}
          </Panel>
        </section>
      ) : null}

      {view === "board" ? (
        <section className="task-board" aria-label="Task board">
          {isLoading && !visibleTasks.length ? <Skeleton lines={6} /> : boardGroups.map((column) => (
            <Panel description={countLabel(column.tasks.length, "task")} key={column.status} title={taskStatusLabel(column.status)}>
              <div className="task-board-column">
                {column.tasks.length ? column.tasks.map((task) => (
                  <button key={task.id} onClick={() => run(() => openTask(task.id))} type="button">
                    <Badge tone={priorityTone(task.priority)}>{priorityLabel(task.priority)}</Badge>
                    <strong>{task.title}</strong>
                    <small>{task.client?.companyName ?? "Client"} · {dueDateLabel(task.deadline)}</small>
                  </button>
                )) : <EmptyState description="No tasks in this column." title="Empty" />}
              </div>
            </Panel>
          ))}
        </section>
      ) : null}

      {(view === "list" || view === "mine") ? (
        <Panel className="task-list-panel" description={`${visibleTasks.length} task${visibleTasks.length === 1 ? "" : "s"}`} title={view === "mine" ? "My work" : "All tasks"}>
          {isLoading && !visibleTasks.length ? <Skeleton lines={6} /> : error && !visibleTasks.length ? (
            <ErrorState action={<Button onClick={() => run(() => loadTasks(view === "mine" ? "mine" : "list"))}>Try again</Button>} description={error} title="Tasks unavailable" />
          ) : visibleTasks.length ? (
            <div className="task-list-modern">
              {visibleTasks.map((task) => (
                <button className="task-list-row" key={task.id} onClick={() => run(() => openTask(task.id))} type="button">
                  <Badge tone={priorityTone(task.priority)}>{priorityLabel(task.priority)}</Badge>
                  <span>
                    <strong>{task.title}</strong>
                    <small>
                      {task.client?.companyName ?? "Client"}{task.website?.domain ? ` · ${task.website.domain}` : ""} · Owner: {task.owner?.fullName ?? task.owner?.email ?? "Unset"} · Assignee: {task.assignee?.fullName ?? task.assignee?.email ?? "Unassigned"}
                    </small>
                  </span>
                  <Badge tone={statusTone(task.status)}>{taskStatusLabel(task.status)}</Badge>
                  <span>{dueDateLabel(task.deadline)}</span>
                </button>
              ))}
            </div>
          ) : <EmptyState action={canManage ? <Button icon={Plus} onClick={() => setCreateOpen(true)}>Create task</Button> : null} description="Tasks linked to your workspace will appear here." title="No tasks in this view" />}
        </Panel>
      ) : null}

      <Drawer description={selected ? `${selected.client?.companyName ?? "Client"}${selected.website?.domain ? ` · ${selected.website.domain}` : ""}` : ""} onClose={closeDrawer} open={Boolean(selected)} title={selected?.title ?? "Task detail"}>
        {selected ? (
          <div className="task-drawer">
            <div className="task-drawer-meta">
              <Badge tone={priorityTone(selected.priority)}>{priorityLabel(selected.priority)}</Badge>
              <StatusIndicator label={taskStatusLabel(selected.status)} status={statusTone(selected.status)} />
              <span>{formatDate(selected.deadline)}</span>
              <span>Owner: <strong>{selected.owner?.fullName ?? selected.owner?.email ?? "Unset"}</strong></span>
              <span>Assignee: <strong>{selected.assignee?.fullName ?? selected.assignee?.email ?? "Unassigned"}</strong></span>
            </div>

            <Select label="Status" onChange={(/** @type {any} */ event) => changeStatus(event.target.value)} value={selected.status}>
              {statuses.map((status) => <option key={status} value={status}>{taskStatusLabel(status)}</option>)}
            </Select>

            {canManage ? (
              <>
                <div className="task-assignee-row">
                  <Select label="Owner (accountable lead)" onChange={(/** @type {any} */ event) => setOwnerId(event.target.value)} value={ownerId}>
                    <option value="">No owner</option>
                    {assignableTeam.map((member) => <option key={member.id} value={member.id}>{member.fullName ?? member.email} · {member.role}</option>)}
                  </Select>
                  <Button disabled={isLoading || ownerId === (selected.ownerId ?? "")} onClick={changeOwner} size="sm" variant="secondary">Save owner</Button>
                </div>
                <div className="task-assignee-row">
                  <Select label="Assignee (person doing the work)" onChange={(/** @type {any} */ event) => setAssigneeId(event.target.value)} value={assigneeId}>
                    <option value="">Unassigned</option>
                    {assignableTeam.map((member) => <option key={member.id} value={member.id}>{member.fullName ?? member.email} · {member.role}</option>)}
                  </Select>
                  {!assignableTeam.length ? <p className="field-hint">Nobody is assigned to this project yet. <Link to="/projects">Manage team</Link> on the Projects &amp; Team page, then assign the task.</p> : null}
                  <Button disabled={isLoading || assigneeId === (selected.assignedTo ?? "")} onClick={changeAssignee} size="sm" variant="secondary">Save assignee</Button>
                </div>
              </>
            ) : null}

            <section>
              <h3><MessageSquare size={16} /> Comments</h3>
              <div className="task-comments">
                {selected.comments?.length ? selected.comments.map((/** @type {any} */ item) => (
                  <p key={item.id}><strong>{item.author?.fullName ?? item.author?.email ?? "User"}</strong>{item.comment}</p>
                )) : <EmptyState description="Internal discussion stays with the agency." title="No comments yet" />}
              </div>
              <Textarea label="Add a comment" onChange={(/** @type {any} */ event) => setComment(event.target.value)} value={comment} />
              <Button disabled={!comment.trim() || isLoading} icon={MessageSquare} onClick={addComment} size="sm">Add comment</Button>
            </section>

            <section>
              <h3><Paperclip size={16} /> Attachments</h3>
              {selected.attachments?.length ? selected.attachments.map((/** @type {any} */ item) => (
                <a href={item.fileUrl} key={item.id} rel="noreferrer" target="_blank">{item.fileUrl}</a>
              )) : <EmptyState description="Add reference URLs for briefs, sheets, or screenshots." title="No attachments" />}
              <Input label="Attachment URL" onChange={(/** @type {any} */ event) => setFileUrl(event.target.value)} placeholder="https://example.com/brief" type="text" value={fileUrl} />
              <Button disabled={!fileUrl || isLoading} icon={Paperclip} onClick={addAttachment} size="sm">Add attachment</Button>
            </section>

            {canManage ? (
              <Button
                className="danger-button"
                icon={Trash2}
                onClick={() => run(async () => { await deleteTask(selected.id); closeDrawer(); await loadTasks(view === "mine" ? "mine" : "list"); notify("Task deleted", "success"); })}
                variant="danger"
              >
                Delete task
              </Button>
            ) : null}
          </div>
        ) : null}
      </Drawer>

      <Dialog description={`Create delivery work for ${selectedClient?.companyName ?? "the active client"}.`} onClose={() => setCreateOpen(false)} open={createOpen} title="New task">
        <form className="ui-form-stack" onSubmit={submitTask}>
          <ContextSummary label="Workspace" value={`${selectedClient?.companyName ?? "Select a client"}${selectedWebsite ? ` · ${selectedWebsite.domain}` : ""}`} />
          <Input label="Title" onChange={(/** @type {any} */ event) => setForm({ ...form, title: event.target.value })} required value={form.title} />
          <div className="ui-form-grid">
            <Select label="Priority" onChange={(/** @type {any} */ event) => setForm({ ...form, priority: event.target.value })} value={form.priority}>
              <option value="low">Low</option>
              <option value="medium">Medium</option>
              <option value="high">High</option>
              <option value="urgent">Urgent</option>
            </Select>
            <Select label="Category" onChange={(/** @type {any} */ event) => setForm({ ...form, category: event.target.value })} value={form.category}>
              <option value="technical_seo">Technical SEO</option>
              <option value="content">Content</option>
              <option value="links">Links</option>
              <option value="reporting">Reporting</option>
              <option value="other">Other</option>
            </Select>
          </div>
          <div className="ui-form-grid">
            <Select label="Owner (accountable lead)" onChange={(/** @type {any} */ event) => setForm({ ...form, ownerId: event.target.value })} value={form.ownerId || user?.id || ""}>
              <option value="">No owner</option>
              {assignableTeam.map((member) => <option key={member.id} value={member.id}>{member.fullName ?? member.email} · {member.role}</option>)}
            </Select>
            <Select label="Assignee (doing the work)" onChange={(/** @type {any} */ event) => setForm({ ...form, assignedTo: event.target.value })} value={form.assignedTo}>
              <option value="">Unassigned</option>
              {assignableTeam.map((member) => <option key={member.id} value={member.id}>{member.fullName ?? member.email} · {member.role}</option>)}
            </Select>
          </div>
          {!assignableTeam.length ? <p className="field-hint">Nobody is assigned to this project yet. <Link to="/projects">Manage team</Link> on the Projects &amp; Team page first.</p> : null}
          <Input label="Deadline" onChange={(/** @type {any} */ event) => setForm({ ...form, deadline: event.target.value })} type="datetime-local" value={form.deadline} />
          <div className="ui-confirm-actions">
            <Button onClick={() => setCreateOpen(false)} variant="secondary">Cancel</Button>
            <Button disabled={!clientId || isLoading} type="submit">{isLoading ? "Creating..." : "Create task"}</Button>
          </div>
        </form>
      </Dialog>
    </main>
  );
}
