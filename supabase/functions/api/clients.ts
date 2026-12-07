import type { SupabaseClient } from "npm:@supabase/supabase-js@2";
import {
  authenticate,
  clientsFor,
  requirePermission,
  type AppUser,
} from "./_shared/auth.ts";
import { activity, assertClient } from "./_shared/data.ts";
import { body, HttpError, requiredString } from "./_shared/http.ts";

const readPermissions = [
  "client:manage_all",
  "client:manage_assigned",
  "client:view_assigned",
  "client:view_own_safe",
];
const managePermissions = ["client:manage_all", "client:manage_assigned"];
const teamPermissions = [
  "team:manage",
  "client:manage_all",
  "client:manage_assigned",
];

function cleanClientInput(input: Record<string, unknown>, partial = false) {
  const output: Record<string, unknown> = {};
  if (!partial || input.companyName !== undefined)
    output.companyName = requiredString(
      input.companyName,
      "companyName",
      2,
      160,
    );
  if (input.status !== undefined || !partial)
    output.status = typeof input.status === "string" ? input.status : "active";
  if (input.retainerAmount !== undefined) {
    if (
      input.retainerAmount !== null &&
      (!Number.isFinite(Number(input.retainerAmount)) ||
        Number(input.retainerAmount) < 0)
    )
      throw new HttpError(422, "Invalid retainer amount");
    output.retainerAmount =
      input.retainerAmount === null ? null : Number(input.retainerAmount);
  }
  if (input.retainerCycle !== undefined)
    output.retainerCycle = input.retainerCycle;
  return output;
}

async function hydrateClient(
  db: SupabaseClient,
  client: Record<string, unknown>,
  role: string,
) {
  const clientId = client.id as string;
  const [contactsResult, notesResult, assignmentsResult, websitesResult] =
    await Promise.all([
      db.from("ClientContact").select("*").eq("clientId", clientId),
      db
        .from("ClientNote")
        .select("*")
        .eq("clientId", clientId)
        .order("createdAt", { ascending: false }),
      db.from("ClientAssignment").select("*").eq("clientId", clientId),
      db
        .from("Website")
        .select("*")
        .eq("clientId", clientId)
        .order("createdAt", { ascending: false }),
    ]);
  for (const result of [
    contactsResult,
    notesResult,
    assignmentsResult,
    websitesResult,
  ])
    if (result.error) throw result.error;

  const assignments = assignmentsResult.data ?? [];
  const userIds = assignments.map((item) => item.userId);
  const usersResult = userIds.length
    ? await db
        .from("User")
        .select("id, email, fullName, roleId")
        .in("id", userIds)
    : { data: [], error: null };
  if (usersResult.error) throw usersResult.error;
  const roleIds = [
    ...new Set((usersResult.data ?? []).map((item) => item.roleId)),
  ];
  const rolesResult = roleIds.length
    ? await db.from("Role").select("id, name").in("id", roleIds)
    : { data: [], error: null };
  if (rolesResult.error) throw rolesResult.error;
  const roles = new Map(
    (rolesResult.data ?? []).map((item) => [item.id, item]),
  );
  const users = new Map(
    (usersResult.data ?? []).map((item) => [
      item.id,
      { ...item, role: roles.get(item.roleId) },
    ]),
  );
  const enrichedAssignments = assignments.map((item) => ({
    ...item,
    user: users.get(item.userId),
  }));
  const result: Record<string, unknown> = {
    ...client,
    contacts: contactsResult.data ?? [],
    notes: notesResult.data ?? [],
    assignments: enrichedAssignments,
    websites: websitesResult.data ?? [],
    healthScore: (() => {
      const scores = (websitesResult.data ?? []).map((website) => website.seoScore).filter((score) => score != null);
      if (!scores.length) return null;
      return Math.round(scores.reduce((total, score) => total + Number(score), 0) / scores.length);
    })(),
  };
  if (role === "client") {
    delete result.retainerAmount;
    delete result.retainerCycle;
    delete result.notes;
    delete result.assignments;
  }
  return result;
}

function groupByClient(rows: Array<Record<string, unknown>> | null) {
  const grouped = new Map<string, Array<Record<string, unknown>>>();
  for (const row of rows ?? []) {
    const key = String(row.clientId);
    const list = grouped.get(key) ?? [];
    list.push(row);
    grouped.set(key, list);
  }
  return grouped;
}

async function listClients(db: SupabaseClient, user: AppUser) {
  let query = db
    .from("Client")
    .select("*")
    .eq("agencyId", user.agencyId)
    .order("companyName");
  const allowed = clientsFor(user);
  if (allowed !== null) {
    if (!allowed.length) return [];
    query = query.in("id", allowed);
  }
  const { data, error } = await query;
  if (error) throw error;
  const clients = data ?? [];
  const ids = clients.map((client) => client.id as string);
  if (!ids.length) return [];

  const [contactsResult, notesResult, assignmentsResult, websitesResult] =
    await Promise.all([
      db.from("ClientContact").select("*").in("clientId", ids),
      db.from("ClientNote").select("*").in("clientId", ids).order("createdAt", { ascending: false }),
      db.from("ClientAssignment").select("*").in("clientId", ids),
      db.from("Website").select("*").in("clientId", ids).order("createdAt", { ascending: false }),
    ]);
  for (const result of [contactsResult, notesResult, assignmentsResult, websitesResult]) {
    if (result.error) throw result.error;
  }

  const assignments = assignmentsResult.data ?? [];
  const userIds = [...new Set(assignments.map((item) => item.userId))];
  const usersResult = userIds.length
    ? await db.from("User").select("id, email, fullName, roleId").in("id", userIds)
    : { data: [], error: null };
  if (usersResult.error) throw usersResult.error;
  const roleIds = [...new Set((usersResult.data ?? []).map((item) => item.roleId))];
  const rolesResult = roleIds.length
    ? await db.from("Role").select("id, name").in("id", roleIds)
    : { data: [], error: null };
  if (rolesResult.error) throw rolesResult.error;
  const roles = new Map((rolesResult.data ?? []).map((item) => [item.id, item]));
  const users = new Map(
    (usersResult.data ?? []).map((item) => [item.id, { ...item, role: roles.get(item.roleId) }]),
  );
  const contacts = groupByClient(contactsResult.data);
  const notes = groupByClient(notesResult.data);
  const websites = groupByClient(websitesResult.data);
  const assignmentGroups = groupByClient(
    assignments.map((item) => ({ ...item, user: users.get(item.userId) })),
  );

  return clients.map((client) => {
    const clientId = client.id as string;
    const result: Record<string, unknown> = {
      ...client,
      contacts: contacts.get(clientId) ?? [],
      notes: notes.get(clientId) ?? [],
      assignments: assignmentGroups.get(clientId) ?? [],
      websites: websites.get(clientId) ?? [],
      healthScore: (() => {
        const scores = (websites.get(clientId) ?? []).map((website) => website.seoScore).filter((score) => score != null);
        if (!scores.length) return null;
        return Math.round(scores.reduce((total, score) => total + Number(score), 0) / scores.length);
      })(),
    };
    if (user.role === "client") {
      delete result.retainerAmount;
      delete result.retainerCycle;
      delete result.notes;
      delete result.assignments;
    }
    return result;
  });
}

export async function clientRoutes(
  req: Request,
  path: string,
  db: SupabaseClient,
) {
  if (!path.startsWith("/clients") && !path.startsWith("/team-members")) return null;
  if (/^\/clients\/[^/]+\/websites$/.test(path)) return null;
  const user = await authenticate(req, db);

  if (req.method === "GET" && path === "/clients") {
    requirePermission(user, ...readPermissions);
    return { status: 200, payload: { clients: await listClients(db, user) } };
  }
  if (req.method === "GET" && path === "/team-members") {
    requirePermission(user, ...teamPermissions);
    const { data: roleRows, error: roleError } = await db
      .from("Role")
      .select("id, name")
      .in("name", ["manager", "employee"]);
    if (roleError) throw roleError;
    const roleMap = new Map((roleRows ?? []).map((item) => [item.id, item]));
    const { data: users, error } = await db
      .from("User")
      .select("id, fullName, email, roleId, isActive")
      .eq("agencyId", user.agencyId)
      .in("roleId", [...roleMap.keys()])
      .order("fullName");
    if (error) throw error;
    const ids = (users ?? []).map((member) => member.id);
    const assignmentResult = ids.length
      ? await db
          .from("ClientAssignment")
          .select("userId, clientId")
          .in("userId", ids)
      : { data: [], error: null };
    if (assignmentResult.error) throw assignmentResult.error;
    return {
      status: 200,
      payload: {
        users: (users ?? []).map((member) => ({
          id: member.id,
          fullName: member.fullName,
          email: member.email,
          isActive: Boolean(member.isActive),
          role: roleMap.get(member.roleId)?.name,
          assignedClientIds: (assignmentResult.data ?? [])
            .filter((item) => item.userId === member.id)
            .map((item) => item.clientId),
        })),
      },
    };
  }
  const memberStatusMatch = path.match(/^\/team-members\/([^/]+)\/status$/);
  if (req.method === "PATCH" && memberStatusMatch) {
    requirePermission(user, ...teamPermissions);
    const targetId = memberStatusMatch[1];
    if (targetId === user.id) throw new HttpError(409, "You cannot change your own active status");
    const input = await body(req);
    if (typeof input.isActive !== "boolean") throw new HttpError(422, "isActive boolean is required");
    const { data: target, error: targetError } = await db
      .from("User")
      .select("id, agencyId, fullName, email, roleId, isActive")
      .eq("id", targetId)
      .eq("agencyId", user.agencyId)
      .maybeSingle();
    if (targetError) throw targetError;
    if (!target) throw new HttpError(404, "Team member not found");
    const { data: roleRow } = await db.from("Role").select("name").eq("id", target.roleId).maybeSingle();
    if (!roleRow || !["manager", "employee"].includes(roleRow.name)) {
      throw new HttpError(403, "Only agency managers and employees can be updated here");
    }
    const { data: updated, error: updateError } = await db
      .from("User")
      .update({ isActive: input.isActive })
      .eq("id", target.id)
      .select("id, fullName, email, isActive")
      .single();
    if (updateError) throw updateError;
    await activity(db, user.id, "user", updated.id, "team_member.status_updated", { isActive: input.isActive });
    return {
      status: 200,
      payload: { user: { ...updated, role: roleRow.name } },
    };
  }
  if (req.method === "POST" && path === "/team-members") {
    requirePermission(user, ...teamPermissions);
    const input = await body(req);
    const email = requiredString(input.email, "email", 3, 180).toLowerCase();
    if (!/^[^\s@]+@[^\s@]+\.[^\s@]+$/.test(email)) {
      throw new HttpError(422, "Invalid request", [{ field: "email", message: "Must be an email" }]);
    }
    const fullName = requiredString(input.fullName, "fullName", 2, 120);
    const roleName = input.role === "manager" || input.role === "employee" ? input.role : "";
    if (!roleName) throw new HttpError(422, "Role must be manager or employee");
    if (typeof input.clientId === "string" && input.clientId) {
      await assertClient(db, user, input.clientId);
    }
    const { data: existing, error: existingError } = await db.from("User").select("id").eq("email", email).maybeSingle();
    if (existingError) throw existingError;
    if (existing) throw new HttpError(409, "A user with this email already exists");
    const { data: roleRow, error: roleLookupError } = await db.from("Role").select("id").eq("name", roleName).maybeSingle();
    if (roleLookupError) throw roleLookupError;
    if (!roleRow) throw new HttpError(422, "Role is not available");
    const memberId = crypto.randomUUID();
    const { error: insertError } = await db.from("User").insert({
      id: memberId,
      agencyId: user.agencyId,
      roleId: roleRow.id,
      email,
      fullName,
      isActive: true,
    });
    if (insertError) throw insertError;
    const assignedClientIds: string[] = [];
    if (typeof input.clientId === "string" && input.clientId) {
      const { error: assignmentError } = await db.from("ClientAssignment").insert({
        id: crypto.randomUUID(),
        clientId: input.clientId,
        userId: memberId,
      });
      if (assignmentError) throw assignmentError;
      assignedClientIds.push(input.clientId);
      await activity(db, user.id, "client", input.clientId, "client.assigned", { userId: memberId });
    }
    return {
      status: 201,
      payload: { user: { id: memberId, email, fullName, isActive: true, role: roleName, assignedClientIds } },
    };
  }
  if (req.method === "POST" && path === "/clients") {
    requirePermission(user, ...managePermissions);
    const data = {
      id: crypto.randomUUID(),
      agencyId: user.agencyId,
      ...cleanClientInput(await body(req)),
    };
    const { data: created, error } = await db
      .from("Client")
      .insert(data)
      .select("*")
      .single();
    if (error) throw error;
    await activity(db, user.id, "client", created.id, "client.created", {
      companyName: created.companyName,
    });
    return {
      status: 201,
      payload: { client: await hydrateClient(db, created, user.role) },
    };
  }

  const itemMatch = path.match(/^\/clients\/([^/]+)\/(contacts|notes|assignments)\/([^/]+)$/);
  if (itemMatch && req.method === "DELETE") {
    const [, itemClientId, subType, subId] = itemMatch;
    await assertClient(db, user, itemClientId);
    requirePermission(user, ...(subType === "assignments" ? teamPermissions : managePermissions));
    if (subType === "contacts") {
      const { data: existing } = await db.from("ClientContact").select("id").eq("id", subId).eq("clientId", itemClientId).maybeSingle();
      if (!existing) throw new HttpError(404, "Contact not found");
      const { error } = await db.from("ClientContact").delete().eq("id", subId);
      if (error) throw error;
      await activity(db, user.id, "client", itemClientId, "client.contact_deleted", { contactId: subId });
      return { status: 200, payload: { deleted: true } };
    }
    if (subType === "notes") {
      const { data: existing } = await db.from("ClientNote").select("id").eq("id", subId).eq("clientId", itemClientId).maybeSingle();
      if (!existing) throw new HttpError(404, "Note not found");
      const { error } = await db.from("ClientNote").delete().eq("id", subId);
      if (error) throw error;
      await activity(db, user.id, "client", itemClientId, "client.note_deleted", { noteId: subId });
      return { status: 200, payload: { deleted: true } };
    }
    if (subType === "assignments") {
      const { data: existing } = await db.from("ClientAssignment").select("id").eq("clientId", itemClientId).eq("userId", subId).maybeSingle();
      if (!existing) throw new HttpError(404, "Assignment not found");
      const { error } = await db.from("ClientAssignment").delete().eq("id", existing.id);
      if (error) throw error;
      await activity(db, user.id, "client", itemClientId, "client.unassigned", { userId: subId });
      return { status: 200, payload: { deleted: true } };
    }
  }

  const match = path.match(
    /^\/clients\/([^/]+)(?:\/(contacts|notes|assignments|websites))?$/,
  );
  if (!match) return null;
  const [, clientId, action] = match;
  const client = await assertClient(db, user, clientId);
  if (req.method === "GET" && !action) {
    requirePermission(user, ...readPermissions);
    return {
      status: 200,
      payload: { client: await hydrateClient(db, client, user.role) },
    };
  }
  requirePermission(
    user,
    ...(action === "assignments" ? teamPermissions : managePermissions),
  );

  if (req.method === "PATCH" && !action) {
    const input = cleanClientInput(await body(req), true);
    const { data: updated, error } = await db
      .from("Client")
      .update(input)
      .eq("id", clientId)
      .select("*")
      .single();
    if (error) throw error;
    await activity(db, user.id, "client", clientId, "client.updated", input);
    return {
      status: 200,
      payload: { client: await hydrateClient(db, updated, user.role) },
    };
  }
  if (req.method === "DELETE" && !action) {
    const { error } = await db.from("Client").delete().eq("id", clientId);
    if (error) throw error;
    await activity(db, user.id, "client", clientId, "client.deleted");
    return { status: 200, payload: { deleted: true } };
  }

  const input = await body(req);
  if (req.method === "POST" && action === "contacts") {
    if (
      input.email !== undefined &&
      (typeof input.email !== "string" || !/^\S+@\S+\.\S+$/.test(input.email))
    )
      throw new HttpError(422, "Invalid contact email");
    const record = {
      id: crypto.randomUUID(),
      clientId,
      name: input.name ?? null,
      email: input.email ?? null,
      phone: input.phone ?? null,
      roleTitle: input.roleTitle ?? null,
      isPrimary: Boolean(input.isPrimary),
    };
    const { data, error } = await db
      .from("ClientContact")
      .insert(record)
      .select("*")
      .single();
    if (error) throw error;
    await activity(db, user.id, "client", clientId, "client.contact_added", {
      contactId: data.id,
    });
    return { status: 201, payload: { contact: data } };
  }
  if (req.method === "POST" && action === "notes") {
    const note = requiredString(input.note, "note", 1, 5000);
    const { data, error } = await db
      .from("ClientNote")
      .insert({ id: crypto.randomUUID(), clientId, authorId: user.id, note })
      .select("*")
      .single();
    if (error) throw error;
    await activity(db, user.id, "client", clientId, "client.note_added", {
      noteId: data.id,
    });
    return { status: 201, payload: { note: data } };
  }
  if (req.method === "POST" && action === "assignments") {
    const userId = requiredString(input.userId, "userId");
    const { data: member, error: memberError } = await db
      .from("User")
      .select("id, roleId")
      .eq("id", userId)
      .eq("agencyId", user.agencyId)
      .eq("isActive", true)
      .maybeSingle();
    if (memberError) throw memberError;
    if (!member)
      throw new HttpError(
        422,
        "Only agency managers and employees can be assigned",
      );
    const { data: role } = await db
      .from("Role")
      .select("name")
      .eq("id", member.roleId)
      .single();
    if (!role || !["manager", "employee"].includes(role.name))
      throw new HttpError(
        422,
        "Only agency managers and employees can be assigned",
      );
    const { data: existing } = await db
      .from("ClientAssignment")
      .select("id")
      .eq("clientId", clientId)
      .eq("userId", userId)
      .maybeSingle();
    if (existing)
      throw new HttpError(
        409,
        "This team member is already assigned to the client",
      );
    const { data, error } = await db
      .from("ClientAssignment")
      .insert({ id: crypto.randomUUID(), clientId, userId })
      .select("*")
      .single();
    if (error) throw error;
    await activity(db, user.id, "client", clientId, "client.assigned", {
      userId,
    });
    return { status: 201, payload: { assignment: data } };
  }
  return null;
}
