import { toClientSafeRecord } from "../../shared/clientSafeData.js";
import { roles } from "../../shared/permissions.js";
import { canAccessClient, scopedClientWhere } from "../../shared/tenantScope.js";

function assertClientAccess(user, client) {
  if (!client || client.agencyId !== user.agencyId || !canAccessClient(user, client.id)) {
    const error = new Error("Client not found or access denied");
    error.statusCode = 404;
    throw error;
  }
}

function clientHealth(client) {
  const scores = (client.websites ?? []).map((website) => website.seoScore).filter((score) => score != null);
  if (!scores.length) return null;
  return Math.round(scores.reduce((total, score) => total + score, 0) / scores.length);
}

function serializeClient(client, role) {
  const safe = toClientSafeRecord({ ...client, healthScore: clientHealth(client) }, role);
  if (role === roles.CLIENT) {
    delete safe.notes;
    delete safe.assignments;
  }
  return safe;
}

export class ClientService {
  constructor(repository) {
    this.repository = repository;
  }

  async listClients(user, pagination = {}) {
    const clients = await this.repository.listClients(scopedClientWhere(user), pagination);
    return { clients: clients.map((client) => serializeClient(client, user.role)) };
  }

  async getClient(user, clientId) {
    const client = await this.repository.findClientById(clientId);
    assertClientAccess(user, client);
    return { client: serializeClient(client, user.role) };
  }

  async createClient(user, input) {
    const client = await this.repository.createClient({ ...input, agencyId: user.agencyId });
    await this.repository.createActivity({ actorId: user.id, entityType: "client", entityId: client.id, action: "client.created", metadata: { companyName: client.companyName } });
    return { client: serializeClient(client, user.role) };
  }

  async updateClient(user, clientId, input) {
    const existing = await this.repository.findClientById(clientId);
    assertClientAccess(user, existing);
    const client = await this.repository.updateClient(clientId, input);
    await this.repository.createActivity({ actorId: user.id, entityType: "client", entityId: client.id, action: "client.updated", metadata: input });
    return { client: serializeClient(client, user.role) };
  }

  async deleteClient(user, clientId) {
    const existing = await this.repository.findClientById(clientId);
    assertClientAccess(user, existing);
    await this.repository.deleteClient(clientId);
    await this.repository.createActivity({ actorId: user.id, entityType: "client", entityId: clientId, action: "client.deleted", metadata: {} });
    return { deleted: true };
  }

  async addContact(user, clientId, input) {
    const client = await this.repository.findClientById(clientId);
    assertClientAccess(user, client);
    const contact = await this.repository.createContact(clientId, input);
    await this.repository.createActivity({ actorId: user.id, entityType: "client", entityId: clientId, action: "client.contact_added", metadata: { contactId: contact.id } });
    return { contact };
  }

  async deleteContact(user, clientId, contactId) {
    const client = await this.repository.findClientById(clientId);
    assertClientAccess(user, client);
    const existing = await this.repository.findContact?.(clientId, contactId);
    if (!existing) {
      const error = new Error("Contact not found");
      error.statusCode = 404;
      throw error;
    }
    await this.repository.deleteContact(contactId);
    await this.repository.createActivity({ actorId: user.id, entityType: "client", entityId: clientId, action: "client.contact_deleted", metadata: { contactId } });
    return { deleted: true };
  }

  async addNote(user, clientId, note) {
    const client = await this.repository.findClientById(clientId);
    assertClientAccess(user, client);
    const saved = await this.repository.createNote(clientId, user.id, note);
    await this.repository.createActivity({ actorId: user.id, entityType: "client", entityId: clientId, action: "client.note_added", metadata: { noteId: saved.id } });
    return { note: saved };
  }

  async deleteNote(user, clientId, noteId) {
    const client = await this.repository.findClientById(clientId);
    assertClientAccess(user, client);
    const existing = await this.repository.findNote?.(clientId, noteId);
    if (!existing) {
      const error = new Error("Note not found");
      error.statusCode = 404;
      throw error;
    }
    await this.repository.deleteNote(noteId);
    await this.repository.createActivity({ actorId: user.id, entityType: "client", entityId: clientId, action: "client.note_deleted", metadata: { noteId } });
    return { deleted: true };
  }

  async assignUser(user, clientId, userId) {
    const client = await this.repository.findClientById(clientId);
    assertClientAccess(user, client);
    const assignee = await this.repository.findUserInAgency(userId, user.agencyId);
    if (!assignee || !assignee.isActive || ![roles.MANAGER, roles.EMPLOYEE].includes(assignee.role.name)) {
      const error = new Error("Only active agency managers and employees can be assigned");
      error.statusCode = 422;
      throw error;
    }
    if (client.assignments?.some((assignment) => assignment.userId === userId)) {
      const error = new Error("This team member is already assigned to the client");
      error.statusCode = 409;
      throw error;
    }
    const assignment = await this.repository.assignUser(clientId, userId);
    await this.repository.createActivity({ actorId: user.id, entityType: "client", entityId: clientId, action: "client.assigned", metadata: { userId } });
    return { assignment };
  }

  async removeAssignment(user, clientId, userId) {
    const client = await this.repository.findClientById(clientId);
    assertClientAccess(user, client);
    const assignment = await this.repository.findAssignment?.(clientId, userId);
    if (!assignment) {
      const error = new Error("Assignment not found");
      error.statusCode = 404;
      throw error;
    }
    await this.repository.removeAssignment(assignment.id);
    await this.repository.createActivity({ actorId: user.id, entityType: "client", entityId: clientId, action: "client.unassigned", metadata: { userId } });
    return { deleted: true };
  }

  async inviteTeamMember(user, input) {
    if (![roles.ADMIN, roles.MANAGER].includes(user.role)) {
      const error = new Error("Insufficient permissions");
      error.statusCode = 403;
      throw error;
    }
    const email = input.email.trim().toLowerCase();
    const existing = await this.repository.findUserByEmail(email);
    if (existing) {
      const error = new Error("A user with this email already exists");
      error.statusCode = 409;
      throw error;
    }
    if (input.clientId) {
      const client = await this.repository.findClientById(input.clientId);
      assertClientAccess(user, client);
    }
    const roleName = input.role === "manager" ? roles.MANAGER : roles.EMPLOYEE;
    const role = await this.repository.findRoleByName(roleName);
    if (!role) {
      const error = new Error("Role is not available");
      error.statusCode = 422;
      throw error;
    }
    const member = await this.repository.createTeamMember({
      agencyId: user.agencyId,
      roleId: role.id,
      email,
      fullName: input.fullName.trim(),
      isActive: true,
    });
    const assignedClientIds = [];
    if (input.clientId) {
      await this.repository.assignUser(input.clientId, member.id);
      assignedClientIds.push(input.clientId);
      await this.repository.createActivity({ actorId: user.id, entityType: "client", entityId: input.clientId, action: "client.assigned", metadata: { userId: member.id } });
    }
    return {
      user: {
        id: member.id,
        email,
        fullName: member.fullName,
        role: roleName,
        isActive: true,
        assignedClientIds,
      },
    };
  }

  async setTeamMemberStatus(user, targetUserId, isActive) {
    if (![roles.ADMIN, roles.MANAGER].includes(user.role)) {
      const error = new Error("Insufficient permissions");
      error.statusCode = 403;
      throw error;
    }
    if (targetUserId === user.id && !isActive) {
      const error = new Error("You cannot deactivate your own account");
      error.statusCode = 422;
      throw error;
    }
    const target = await this.repository.findUserInAgency(targetUserId, user.agencyId);
    if (!target || ![roles.MANAGER, roles.EMPLOYEE].includes(target.role.name)) {
      const error = new Error("Team member not found");
      error.statusCode = 404;
      throw error;
    }
    const updated = await this.repository.updateUserStatus(targetUserId, isActive);
    return {
      user: {
        id: updated.id,
        fullName: updated.fullName,
        email: updated.email,
        role: updated.role.name,
        isActive: updated.isActive,
        assignedClientIds: updated.assignments.map((assignment) => assignment.clientId),
      },
    };
  }

  async listAssignableUsers(user) {
    const users = await this.repository.listAssignableUsers(user.agencyId);
    return {
      users: users.map((member) => ({
        id: member.id,
        fullName: member.fullName,
        email: member.email,
        role: member.role.name,
        isActive: member.isActive ?? true,
        assignedClientIds: member.assignments.map((assignment) => assignment.clientId),
      })),
    };
  }
}
