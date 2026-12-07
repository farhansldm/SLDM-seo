import { roles } from "../../shared/permissions.js";
import { prisma } from "../db/prisma.js";

const clientInclude = {
  contacts: true,
  notes: true,
  assignments: { include: { user: { include: { role: true } } } },
  websites: true,
};

export class PrismaClientRepository {
  constructor(client = prisma) {
    this.client = client;
  }

  listClients(where, { take = 100, skip = 0 } = {}) {
    return this.client.client.findMany({ where, include: clientInclude, orderBy: { companyName: "asc" }, take, skip });
  }

  findClientById(id) {
    return this.client.client.findUnique({ where: { id }, include: clientInclude });
  }

  createClient(data) {
    return this.client.client.create({ data, include: clientInclude });
  }

  updateClient(id, data) {
    return this.client.client.update({ where: { id }, data, include: clientInclude });
  }

  deleteClient(id) {
    return this.client.client.delete({ where: { id } });
  }

  createContact(clientId, data) {
    return this.client.clientContact.create({ data: { ...data, clientId } });
  }

  findContact(clientId, contactId) {
    return this.client.clientContact.findFirst({ where: { id: contactId, clientId } });
  }

  deleteContact(contactId) {
    return this.client.clientContact.delete({ where: { id: contactId } });
  }

  createNote(clientId, authorId, note) {
    return this.client.clientNote.create({ data: { clientId, authorId, note } });
  }

  findNote(clientId, noteId) {
    return this.client.clientNote.findFirst({ where: { id: noteId, clientId } });
  }

  deleteNote(noteId) {
    return this.client.clientNote.delete({ where: { id: noteId } });
  }

  findUserInAgency(userId, agencyId) {
    return this.client.user.findFirst({ where: { id: userId, agencyId }, include: { role: true } });
  }

  assignUser(clientId, userId) {
    return this.client.clientAssignment.create({ data: { clientId, userId } });
  }

  findAssignment(clientId, userId) {
    return this.client.clientAssignment.findFirst({ where: { clientId, userId } });
  }

  removeAssignment(assignmentId) {
    return this.client.clientAssignment.delete({ where: { id: assignmentId } });
  }

  findUserByEmail(email) {
    return this.client.user.findUnique({ where: { email } });
  }

  findRoleByName(name) {
    return this.client.role.findUnique({ where: { name } });
  }

  createTeamMember(data) {
    return this.client.user.create({ data, include: { role: true, assignments: true } });
  }

  updateUserStatus(userId, isActive) {
    return this.client.user.update({ where: { id: userId }, data: { isActive }, include: { role: true, assignments: true } });
  }

  listAssignableUsers(agencyId, includeInactive = false) {
    return this.client.user.findMany({
      where: {
        agencyId,
        ...(includeInactive ? {} : { isActive: true }),
        role: { name: { in: [roles.MANAGER, roles.EMPLOYEE] } },
      },
      include: { role: true, assignments: true },
      orderBy: [{ fullName: "asc" }, { email: "asc" }],
      take: 200,
    });
  }

  createActivity(data) {
    return this.client.activity.create({ data });
  }
}
