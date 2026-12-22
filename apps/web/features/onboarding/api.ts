import { api } from "@/shared/api-client";
import type { Schemas } from "@/shared/api-client";

export type Onboarding = Schemas["Onboarding"];

export async function getOnboarding(): Promise<Onboarding> {
  const { data } = await api.get("/companies/current/onboarding");
  return data.data;
}
