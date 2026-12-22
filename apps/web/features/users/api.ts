import { api, fetchPage } from "@/shared/api-client";
import type { Schemas } from "@/shared/api-client";

export type Member = Schemas["UserMember"];
export type Invitation = Schemas["Invitation"];
export type Role = Schemas["Role"];
export type PermissionItem = Schemas["Permission"];
export type InvitableRole = Schemas["InvitableRoleKey"];

export const listUsers = (query: Record<string, string | number>) =>
  fetchPage("/users", { query });

export const listInvitations = (query: Record<string, string | number>) =>
  fetchPage("/invitations", { query });

export async function changeRole(
  userId: string,
  roleKey: InvitableRole,
): Promise<Member> {
  const { data } = await api.put("/users/{user_id}/role", {
    path: { user_id: userId },
    body: { role_key: roleKey },
  });
  return data.data;
}

export async function deactivateUser(userId: string): Promise<Member> {
  const { data } = await api.post("/users/{user_id}/deactivate", {
    path: { user_id: userId },
  });
  return data.data;
}

export async function reactivateUser(userId: string): Promise<Member> {
  const { data } = await api.post("/users/{user_id}/reactivate", {
    path: { user_id: userId },
  });
  return data.data;
}

export async function createInvitation(
  body: Schemas["CreateInvitationRequest"],
): Promise<Invitation> {
  const { data } = await api.post("/invitations", { body });
  return data.data;
}

export async function resendInvitation(id: string): Promise<Invitation> {
  const { data } = await api.post("/invitations/{invitation_id}/resend", {
    path: { invitation_id: id },
  });
  return data.data;
}

export async function revokeInvitation(id: string): Promise<void> {
  await api.post("/invitations/{invitation_id}/revoke", {
    path: { invitation_id: id },
  });
}

export const listRoles = () => fetchPage("/roles");
export const listPermissions = () => fetchPage("/permissions");
