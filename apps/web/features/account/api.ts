import { api, refreshCsrfCookie } from "@/shared/api-client";
import type { Me, Schemas } from "@/shared/api-client";

/** PUT /auth/me/password. The CSRF token changes with it (conventions.md 8.2), so the cookie is renewed at once. */
export async function changePassword(
  body: Schemas["ChangePasswordRequest"],
): Promise<void> {
  await api.put("/auth/me/password", { body });
  await refreshCsrfCookie();
}

export async function updateProfile(
  body: Schemas["UpdateProfileRequest"],
): Promise<Me> {
  const { data } = await api.patch("/auth/me", { body });
  return data.data;
}
