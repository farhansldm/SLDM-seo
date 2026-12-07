import { roles } from "../../shared/permissions.js";

function authError(message, statusCode) {
  const error = new Error(message);
  error.statusCode = statusCode;
  return error;
}

export class AuthService {
  constructor(userRepository) {
    this.userRepository = userRepository;
  }

  async bootstrapAgencyAdmin(supabaseUser, input) {
    await this.userRepository.ensureRoles?.();
    const email = supabaseUser.email?.toLowerCase();
    if (!email) throw authError("Supabase user email is required", 422);

    const existingAuthUser = await this.userRepository.findUserBySupabaseAuthId(supabaseUser.id);
    if (existingAuthUser) {
      if (!existingAuthUser.isActive) throw authError("Application profile not found or inactive", 403);
      return { user: toAuthContext(existingAuthUser) };
    }
    const existingEmailUser = await this.userRepository.findUserByEmail(email);
    if (existingEmailUser) {
      if (existingEmailUser.supabaseAuthId) throw authError("Email already exists in this workspace", 409);
      if (Object.hasOwn(supabaseUser, "email_confirmed_at") && !supabaseUser.email_confirmed_at && !supabaseUser.confirmed_at) {
        throw authError("Confirm your email address before linking this workspace account", 403);
      }
      if (!existingEmailUser.isActive) throw authError("Application profile not found or inactive", 403);
      const linkedUser = await this.userRepository.linkSupabaseIdentity(existingEmailUser.id, supabaseUser.id);
      return { user: toAuthContext(linkedUser) };
    }

    if (!input.agencyName || !input.fullName) throw authError("Agency name and full name are required", 422);

    const agency = await this.userRepository.createAgencyAdmin({
      agencyName: input.agencyName,
      fullName: input.fullName,
      email,
      supabaseAuthId: supabaseUser.id,
      emailVerifiedAt: supabaseUser.email_confirmed_at ? new Date(supabaseUser.email_confirmed_at) : null,
    });
    return { user: toAuthContext(agency.users[0]) };
  }
}

export function toAuthContext(user) {
  return {
    id: user.id,
    agencyId: user.agencyId,
    role: user.role?.name ?? roles.CLIENT,
    email: user.email,
    fullName: user.fullName,
    clientId: user.clientId,
    assignedClientIds: user.assignments?.map((assignment) => assignment.clientId) ?? [],
  };
}
