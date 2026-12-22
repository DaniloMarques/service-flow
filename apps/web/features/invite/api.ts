import { api, refreshCsrfCookie } from "@/shared/api-client";
import type { Me, Schemas } from "@/shared/api-client";

/** GET /invitations/{token}: public. Any token that does not open an invitation is a 410, whatever the reason. */
export async function previewInvitation(
  token: string,
): Promise<Schemas["InvitationPreview"]> {
  const { data } = await api.get("/invitations/{token}", {
    path: { token },
    ignoreAuthFailure: true,
  });
  return data.data;
}

/** POST /invitations/{token}/accept: opens the session, so the CSRF cookie is renewed at once (conventions.md 8.2). */
export async function acceptInvitation(
  token: string,
  body: Schemas["AcceptInvitationRequest"],
): Promise<Me> {
  const { data } = await api.post("/invitations/{token}/accept", {
    path: { token },
    body,
    ignoreAuthFailure: true,
  });
  await refreshCsrfCookie();
  return data.data;
}
