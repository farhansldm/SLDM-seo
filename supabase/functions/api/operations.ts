import type { SupabaseClient } from "npm:@supabase/supabase-js@2";
import {
  authenticate,
  clientsFor,
  requirePermission,
  type AppUser,
} from "./_shared/auth.ts";
import { activity, assertClient, assertWebsite } from "./_shared/data.ts";
import { body, HttpError, requiredString } from "./_shared/http.ts";

function httpAttachmentUrl(value: unknown) {
  const text = requiredString(value, "fileUrl", 1, 2000);
  let url: URL;
  try {
    url = new URL(text);
  } catch {
    throw new HttpError(422, "Attachment must be an http or https URL");
  }
  if (!["http:", "https:"].includes(url.protocol)) {
    throw new HttpError(422, "Attachment must be an http or https URL");
  }
  return text;
}

async function visibleClientIds(user: AppUser, db: SupabaseClient) {
  const ids = clientsFor(user);
  if (ids !== null) return ids;
  const { data, error } = await db
    .from("Client")
    .select("id")
    .eq("agencyId", user.agencyId);
  if (error) throw error;
  return (data ?? []).map((x) => x.id);
}
async function task(db: SupabaseClient, id: string) {
  const { data, error } = await db
    .from("Task")
    .select("*")
    .eq("id", id)
    .maybeSingle();
  if (error) throw error;
  if (!data) throw new HttpError(404, "Task not found or access denied");
  const [c, a, f, w] = await Promise.all([
    db.from("TaskComment").select("*").eq("taskId", id),
    db.from("TaskAttachment").select("*").eq("taskId", id),
    db.from("Client").select("*").eq("id", data.clientId).single(),
    data.websiteId
      ? db.from("Website").select("id, domain, clientId").eq("id", data.websiteId).maybeSingle()
      : Promise.resolve({ data: null, error: null }),
  ]);
  if (c.error) throw c.error;
  if (a.error) throw a.error;
  if (f.error) throw f.error;
  if (w.error) throw w.error;
  const authorIds = [...new Set((c.data ?? []).map((comment) => comment.authorId).filter(Boolean))];
  const authors = authorIds.length
    ? await db.from("User").select("id, fullName, email").in("id", authorIds)
    : { data: [], error: null };
  if (authors.error) throw authors.error;
  const authorMap = new Map((authors.data ?? []).map((author) => [author.id, author]));
  return {
    ...data,
    client: f.data,
    website: w.data,
    comments: (c.data ?? []).map((comment) => ({ ...comment, author: authorMap.get(comment.authorId) ?? null })),
    attachments: a.data ?? [],
  };
}
async function assertTask(db: SupabaseClient, user: AppUser, id: string) {
  const t = await task(db, id),
    ids = clientsFor(user);
  if (
    t.client.agencyId !== user.agencyId ||
    (ids !== null && !ids.includes(t.clientId)) ||
    (user.role === "employee" && t.assignedTo !== user.id)
  )
    throw new HttpError(404, "Task not found or access denied");
  return t;
}

async function assertAssignee(db: SupabaseClient, user: AppUser, clientId: string, userId: unknown) {
  if (!userId) return;
  const { data: member, error } = await db
    .from("User")
    .select("id, agencyId, isActive")
    .eq("id", String(userId))
    .eq("agencyId", user.agencyId)
    .eq("isActive", true)
    .maybeSingle();
  if (error) throw error;
  const { data: assignment, error: assignmentError } = await db
    .from("ClientAssignment")
    .select("id")
    .eq("clientId", clientId)
    .eq("userId", String(userId))
    .maybeSingle();
  if (assignmentError) throw assignmentError;
  if (!member || !assignment) throw new HttpError(422, "Assignee must be an active team member assigned to this client");
}
export async function taskRoutes(
  req: Request,
  path: string,
  db: SupabaseClient,
) {
  if (
    !path.startsWith("/tasks") &&
    !path.startsWith("/notifications") &&
    !path.startsWith("/alerts")
  )
    return null;
  const user = await authenticate(req, db);
  if (user.role === "client")
    throw new HttpError(403, "Insufficient permissions");
  const url = new URL(req.url),
    ids = await visibleClientIds(user, db);
  if (req.method === "GET" && (path === "/tasks" || path === "/tasks/my")) {
    if (!ids.length) return { status: 200, payload: { tasks: [] } };
    let q = db
      .from("Task")
      .select("*")
      .in("clientId", ids)
      .order("createdAt", { ascending: false });
    if (user.role === "employee" || path.endsWith("/my"))
      q = q.eq("assignedTo", user.id);
    for (const key of ["clientId", "websiteId", "status", "assignedTo"]) {
      const v = url.searchParams.get(key);
      if (v) q = q.eq(key, v);
    }
    const { data, error } = await q;
    if (error) throw error;
    return {
      status: 200,
      payload: {
        tasks: await Promise.all((data ?? []).map((x) => task(db, x.id))),
      },
    };
  }
  if (req.method === "POST" && path === "/tasks") {
    if (!["admin", "manager"].includes(user.role))
      throw new HttpError(403, "Insufficient permissions");
    const input = await body(req),
      clientId = requiredString(input.clientId, "clientId");
    await assertClient(db, user, clientId);
    if (input.websiteId) {
      const website = await assertWebsite(db, user, String(input.websiteId));
      if (website.clientId !== clientId) throw new HttpError(422, "Website must belong to the selected client");
    }
    await assertAssignee(db, user, clientId, input.assignedTo);
    const record = {
      id: crypto.randomUUID(),
      clientId,
      websiteId: input.websiteId ?? null,
      assignedTo: input.assignedTo ?? null,
      createdBy: user.id,
      title: requiredString(input.title, "title", 2, 300),
      category: input.category ?? null,
      priority: input.priority ?? "medium",
      status: input.status ?? "todo",
      deadline: input.deadline ?? null,
    };
    const { data, error } = await db
      .from("Task")
      .insert(record)
      .select("*")
      .single();
    if (error) throw error;
    await activity(db, user.id, "task", data.id, "task.created", { clientId });
    return { status: 201, payload: { task: await task(db, data.id) } };
  }
  if (req.method === "GET" && path === "/tasks/workload") {
    const { data, error } = ids.length
      ? await db.from("Task").select("*").in("clientId", ids)
      : { data: [], error: null };
    if (error) throw error;
    const { data: roles, error: roleError } = await db
      .from("Role")
      .select("id, name")
      .in("name", ["manager", "employee"]);
    if (roleError) throw roleError;
    const roleMap = new Map((roles ?? []).map((role) => [role.id, role.name]));
    const { data: workers, error: workerError } = await db
      .from("User")
      .select("id, fullName, email, roleId")
      .eq("agencyId", user.agencyId)
      .eq("isActive", true)
      .in("roleId", [...roleMap.keys()]);
    if (workerError) throw workerError;
    const visibleWorkers = (workers ?? []).filter((worker) =>
      (data ?? []).some((item) => item.assignedTo === worker.id),
    );
    return {
      status: 200,
      payload: {
        workload: visibleWorkers.map((worker) => {
          const assigned = (data ?? []).filter((item) => item.assignedTo === worker.id);
          return {
            user: { id: worker.id, fullName: worker.fullName, email: worker.email, role: roleMap.get(worker.roleId) },
            total: assigned.length,
            todo: assigned.filter((item) => item.status === "todo").length,
            inProgress: assigned.filter((item) => item.status === "in_progress").length,
            blocked: assigned.filter((item) => item.status === "blocked").length,
            overdue: assigned.filter((item) => item.deadline && item.status !== "done" && new Date(item.deadline) < new Date()).length,
          };
        }),
        unassigned: (data ?? []).filter((x) => !x.assignedTo).length,
      },
    };
  }
  const tm = path.match(/^\/tasks\/([^/]+)(?:\/(comments|attachments))?$/);
  if (tm) {
    const current = await assertTask(db, user, tm[1]);
    if (req.method === "GET" && !tm[2])
      return { status: 200, payload: { task: current } };
    if (req.method === "PATCH" && !tm[2]) {
      const input = await body(req);
      if (
        user.role === "employee" &&
        Object.keys(input).some((k) => k !== "status")
      )
        throw new HttpError(403, "Employees can only update task status");
      const allowed = Object.fromEntries(
        Object.entries(input).filter(([k]) =>
          [
            "clientId",
            "websiteId",
            "assignedTo",
            "title",
            "category",
            "priority",
            "status",
            "deadline",
          ].includes(k),
        ),
      );
      const targetClientId = String(allowed.clientId ?? current.clientId);
      if (allowed.clientId) await assertClient(db, user, targetClientId);
      const targetWebsiteId = Object.hasOwn(allowed, "websiteId") ? allowed.websiteId : current.websiteId;
      if (targetWebsiteId) {
        const website = await assertWebsite(db, user, String(targetWebsiteId));
        if (website.clientId !== targetClientId) throw new HttpError(422, "Website must belong to the selected client");
      }
      const targetAssignee = Object.hasOwn(allowed, "assignedTo") ? allowed.assignedTo : current.assignedTo;
      await assertAssignee(db, user, targetClientId, targetAssignee);
      const { error } = await db.from("Task").update(allowed).eq("id", tm[1]);
      if (error) throw error;
      return { status: 200, payload: { task: await task(db, tm[1]) } };
    }
    if (req.method === "DELETE" && !tm[2]) {
      if (!["admin", "manager"].includes(user.role))
        throw new HttpError(403, "Only managers and admins can delete tasks");
      const { error } = await db.from("Task").delete().eq("id", tm[1]);
      if (error) throw error;
      return { status: 200, payload: { deleted: true } };
    }
    if (req.method === "POST" && tm[2]) {
      const input = await body(req),
        table = tm[2] === "comments" ? "TaskComment" : "TaskAttachment",
        record =
          tm[2] === "comments"
            ? {
                id: crypto.randomUUID(),
                taskId: tm[1],
                authorId: user.id,
                comment: requiredString(input.comment, "comment"),
                isInternal: true,
              }
            : {
                id: crypto.randomUUID(),
                taskId: tm[1],
                uploadedBy: user.id,
                fileUrl: httpAttachmentUrl(input.fileUrl),
              };
      const { data, error } = await db
        .from(table)
        .insert(record)
        .select("*")
        .single();
      if (error) throw error;
      return {
        status: 201,
        payload: { [tm[2] === "comments" ? "comment" : "attachment"]: data },
      };
    }
  }
  if (req.method === "GET" && path === "/notifications") {
    const { data, error } = await db
      .from("Notification")
      .select("*")
      .eq("userId", user.id)
      .order("createdAt", { ascending: false });
    if (error) throw error;
    return { status: 200, payload: { notifications: data ?? [] } };
  }
  const nm = path.match(/^\/notifications\/([^/]+)\/read$/);
  if (req.method === "PATCH" && nm) {
    const { data, error } = await db
      .from("Notification")
      .update({ isRead: true })
      .eq("id", nm[1])
      .eq("userId", user.id)
      .select("*")
      .maybeSingle();
    if (error) throw error;
    if (!data)
      throw new HttpError(404, "Notification not found or access denied");
    return { status: 200, payload: { notification: data } };
  }
  if (req.method === "GET" && path === "/alerts") {
    if (user.role !== "admin" && !ids.length) return { status: 200, payload: { alerts: [] } };
    let q = db.from("Alert").select("*").eq("agencyId", user.agencyId);
    if (user.role !== "admin") q = q.in("clientId", ids);
    const status = url.searchParams.get("status");
    if (status) q = q.eq("status", status);
    const { data, error } = await q.order("createdAt", { ascending: false });
    if (error) throw error;
    return { status: 200, payload: { alerts: data ?? [] } };
  }
  const am = path.match(/^\/alerts\/([^/]+)\/resolve$/);
  if (req.method === "PATCH" && am) {
    const { data, error } = await db
      .from("Alert")
      .update({ status: "resolved", resolvedAt: new Date().toISOString() })
      .eq("id", am[1])
      .in("clientId", ids)
      .select("*")
      .maybeSingle();
    if (error) throw error;
    if (!data) throw new HttpError(404, "Alert not found or access denied");
    return { status: 200, payload: { alert: data } };
  }
  return null;
}
