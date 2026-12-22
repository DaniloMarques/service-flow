import type { InvitableRole } from "./api";

/**
 * Who may manage whom, as the API decides it (BR-USR-03, BR-PER-10): the Owner handles Administrator, Dispatcher and
 * Technician, the Administrator only the last two, nobody handles the Owner. This only hides what the API would refuse; the
 * API still answers 403.
 */
const MANAGEABLE: Record<string, readonly InvitableRole[]> = {
  owner: ["administrator", "dispatcher", "technician"],
  administrator: ["dispatcher", "technician"],
};

export function manageableRoles(actorRole: string): readonly InvitableRole[] {
  return MANAGEABLE[actorRole] ?? [];
}

export function canManage(actorRole: string, targetRole: string): boolean {
  return (manageableRoles(actorRole) as readonly string[]).includes(targetRole);
}
