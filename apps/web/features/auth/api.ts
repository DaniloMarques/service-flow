import { api, ApiError, refreshCsrfCookie } from "@/shared/api-client";
import type { Me, Schemas } from "@/shared/api-client";

// The token of the CSRF cookie changes after login, logout and password change (conventions.md 8.2): renew it at once.

export async function login(body: Schemas["LoginRequest"]): Promise<Me> {
  const { data } = await api.post("/auth/login", { body });
  await refreshCsrfCookie();
  return data.data;
}

export async function registerCompany(
  body: Schemas["RegisterCompanyRequest"],
): Promise<Me> {
  const { data } = await api.post("/auth/register-company", { body });
  await refreshCsrfCookie();
  return data.data;
}

export async function requestPasswordReset(
  body: Schemas["ForgotPasswordRequest"],
): Promise<void> {
  await api.post("/auth/forgot-password", { body });
}

export async function resetPassword(
  body: Schemas["ResetPasswordRequest"],
): Promise<void> {
  await api.post("/auth/reset-password", { body });
}

/** A 401 on logout means the session is already gone: the user wanted to leave, so it counts as done. */
export async function logout(): Promise<void> {
  try {
    await api.post("/auth/logout", { ignoreAuthFailure: true });
  } catch (error) {
    if (!(error instanceof ApiError && error.status === 401)) throw error;
  }
  await refreshCsrfCookie();
}
