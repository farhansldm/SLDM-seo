import { Router } from "express";
import { z } from "zod";

import { SupabaseAuthProvider } from "../auth/supabase.js";
import { authenticate } from "../middleware/authenticate.js";
import { requireAnyPermission } from "../middleware/requirePermission.js";
import { PrismaClientRepository } from "../repositories/clientRepository.js";
import { PrismaUserRepository } from "../repositories/userRepository.js";
import { sendError } from "../http/errors.js";
import { ClientService } from "../services/clientService.js";

const clientSchema = z.object({
  companyName: z.string().trim().min(2).max(160),
  status: z.enum(["active", "paused", "churned"]).default("active"),
  retainerAmount: z.coerce.number().nonnegative().nullable().optional(),
  retainerCycle: z.string().trim().max(40).nullable().optional(),
});
const contactSchema = z.object({
  name: z.string().trim().max(120).optional(),
  email: z.string().trim().email().optional(),
  phone: z.string().trim().max(40).optional(),
  roleTitle: z.string().trim().max(80).optional(),
  isPrimary: z.boolean().optional(),
});
const noteSchema = z.object({ note: z.string().trim().min(1).max(5000) });
const assignSchema = z.object({ userId: z.string().min(1) });
const statusSchema = z.object({ isActive: z.boolean() });
const inviteSchema = z.object({
  email: z.string().trim().email(),
  fullName: z.string().trim().min(2).max(120),
  role: z.enum(["manager", "employee"]),
  clientId: z.string().min(1).optional(),
});
const paginationSchema = z.object({
  limit: z.coerce.number().int().min(1).max(200).optional(),
  offset: z.coerce.number().int().min(0).optional(),
});

function handleError(res, error) {
  if (error instanceof z.ZodError) return res.status(422).json({ error: "Invalid request", issues: error.issues });
  return sendError(res, error);
}

export function createClientRouter({ userRepository = new PrismaUserRepository(), clientRepository = new PrismaClientRepository(), authProvider = new SupabaseAuthProvider(), clientService } = {}) {
  const router = Router();
  const service = clientService ?? new ClientService(clientRepository);
  const canReadClients = requireAnyPermission("client:manage_all", "client:manage_assigned", "client:view_assigned", "client:view_own_safe");
  const canManageClients = requireAnyPermission("client:manage_all", "client:manage_assigned");
  const canManageTeam = requireAnyPermission("team:manage", "client:manage_all", "client:manage_assigned");

  router.use(authenticate(userRepository, authProvider));

  router.get("/clients", canReadClients, async (req, res) => {
    try {
      const { limit, offset } = paginationSchema.parse(req.query);
      return res.json(await service.listClients(req.auth, { take: limit, skip: offset }));
    } catch (error) {
      return handleError(res, error);
    }
  });

  router.get("/team-members", canManageTeam, async (req, res) => {
    try { return res.json(await service.listAssignableUsers(req.auth)); } catch (error) { return handleError(res, error); }
  });

  router.post("/team-members", canManageTeam, async (req, res) => {
    try { return res.status(201).json(await service.inviteTeamMember(req.auth, inviteSchema.parse(req.body))); } catch (error) { return handleError(res, error); }
  });

  router.patch("/team-members/:userId/status", canManageTeam, async (req, res) => {
    try { return res.json(await service.setTeamMemberStatus(req.auth, req.params.userId, statusSchema.parse(req.body).isActive)); } catch (error) { return handleError(res, error); }
  });

  router.post("/clients", canManageClients, async (req, res) => {
    try { return res.status(201).json(await service.createClient(req.auth, clientSchema.parse(req.body))); } catch (error) { return handleError(res, error); }
  });

  router.get("/clients/:clientId", canReadClients, async (req, res) => {
    try { return res.json(await service.getClient(req.auth, req.params.clientId)); } catch (error) { return handleError(res, error); }
  });

  router.patch("/clients/:clientId", canManageClients, async (req, res) => {
    try { return res.json(await service.updateClient(req.auth, req.params.clientId, clientSchema.partial().parse(req.body))); } catch (error) { return handleError(res, error); }
  });

  router.delete("/clients/:clientId", canManageClients, async (req, res) => {
    try { return res.json(await service.deleteClient(req.auth, req.params.clientId)); } catch (error) { return handleError(res, error); }
  });

  router.post("/clients/:clientId/contacts", canManageClients, async (req, res) => {
    try { return res.status(201).json(await service.addContact(req.auth, req.params.clientId, contactSchema.parse(req.body))); } catch (error) { return handleError(res, error); }
  });

  router.delete("/clients/:clientId/contacts/:contactId", canManageClients, async (req, res) => {
    try { return res.json(await service.deleteContact(req.auth, req.params.clientId, req.params.contactId)); } catch (error) { return handleError(res, error); }
  });

  router.post("/clients/:clientId/notes", canManageClients, async (req, res) => {
    try { return res.status(201).json(await service.addNote(req.auth, req.params.clientId, noteSchema.parse(req.body).note)); } catch (error) { return handleError(res, error); }
  });

  router.delete("/clients/:clientId/notes/:noteId", canManageClients, async (req, res) => {
    try { return res.json(await service.deleteNote(req.auth, req.params.clientId, req.params.noteId)); } catch (error) { return handleError(res, error); }
  });

  router.post("/clients/:clientId/assignments", canManageTeam, async (req, res) => {
    try { return res.status(201).json(await service.assignUser(req.auth, req.params.clientId, assignSchema.parse(req.body).userId)); } catch (error) { return handleError(res, error); }
  });

  router.delete("/clients/:clientId/assignments/:userId", canManageTeam, async (req, res) => {
    try { return res.json(await service.removeAssignment(req.auth, req.params.clientId, req.params.userId)); } catch (error) { return handleError(res, error); }
  });

  return router;
}
