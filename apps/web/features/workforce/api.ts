import { api, fetchPage } from "@/shared/api-client";
import type { Schemas } from "@/shared/api-client";

export type Technician = Schemas["Technician"];

export const listTechnicians = (query: Record<string, string | number>) =>
  fetchPage("/technicians", { query });

/**
 * The users of the company with the role Technician and no profile yet: the selector of the new profile and the pending banner
 * (UX-08). It needs `users.view`, which the Dispatcher lacks, so the screen asks only people who can manage technicians.
 */
export const listEligibleUsers = () =>
  fetchPage("/users", {
    query: {
      role: "technician",
      has_technician_profile: false,
      per_page: 100,
      sort: "name",
    },
  });

export async function getTechnician(id: string): Promise<Technician> {
  const { data } = await api.get("/technicians/{technician_id}", {
    path: { technician_id: id },
  });
  return data.data;
}

export async function createTechnician(
  body: Schemas["CreateTechnicianRequest"],
): Promise<Technician> {
  const { data } = await api.post("/technicians", { body });
  return data.data;
}

export async function updateTechnician(
  id: string,
  body: Schemas["UpdateTechnicianRequest"],
): Promise<Technician> {
  const { data } = await api.patch("/technicians/{technician_id}", {
    path: { technician_id: id },
    body,
  });
  return data.data;
}

export async function deactivateTechnician(id: string): Promise<Technician> {
  const { data } = await api.post("/technicians/{technician_id}/deactivate", {
    path: { technician_id: id },
  });
  return data.data;
}

export async function reactivateTechnician(id: string): Promise<Technician> {
  const { data } = await api.post("/technicians/{technician_id}/reactivate", {
    path: { technician_id: id },
  });
  return data.data;
}

export async function archiveTechnician(id: string): Promise<void> {
  await api.post("/technicians/{technician_id}/archive", {
    path: { technician_id: id },
  });
}
