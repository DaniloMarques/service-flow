import { api, fetchPage } from "@/shared/api-client";
import type { Schemas } from "@/shared/api-client";

export type ServiceCategory = Schemas["ServiceCategory"];
export type Service = Schemas["Service"];

// openapi-typescript marks a property with a `default` as required; the API takes it as optional (the server applies the default)
type Optional<T, K extends keyof T> = Omit<T, K> & Partial<Pick<T, K>>;
type CategoryBody = Optional<
  Schemas["CreateServiceCategoryRequest"],
  "sort_order" | "is_active"
>;
type ServiceBody = Optional<
  Schemas["CreateServiceRequest"],
  "estimated_duration_minutes" | "is_active"
>;

export const listServices = (query: Record<string, string | number>) =>
  fetchPage("/services", { query });

/** The side panel of SCR-17 asks for all the categories at once (`per_page=100`), inactive ones included, so they can be reactivated. */
export const listCategories = () =>
  fetchPage("/service-categories", {
    query: {
      per_page: 100,
      include_inactive: true,
    },
  });

export async function createCategory(
  body: CategoryBody,
): Promise<ServiceCategory> {
  const { data } = await api.post("/service-categories", {
    body: body as Schemas["CreateServiceCategoryRequest"],
  });
  return data.data;
}

export async function updateCategory(
  id: string,
  body: Partial<CategoryBody>,
): Promise<ServiceCategory> {
  const { data } = await api.patch("/service-categories/{category_id}", {
    path: { category_id: id },
    body: body as Schemas["UpdateServiceCategoryRequest"],
  });
  return data.data;
}

export async function archiveCategory(id: string): Promise<void> {
  await api.post("/service-categories/{category_id}/archive", {
    path: { category_id: id },
  });
}

export async function createService(body: ServiceBody): Promise<Service> {
  const { data } = await api.post("/services", {
    body: body as Schemas["CreateServiceRequest"],
  });
  return data.data;
}

export async function updateService(
  id: string,
  body: Partial<ServiceBody>,
): Promise<Service> {
  const { data } = await api.patch("/services/{service_id}", {
    path: { service_id: id },
    body: body as Schemas["UpdateServiceRequest"],
  });
  return data.data;
}

export async function archiveService(id: string): Promise<void> {
  await api.post("/services/{service_id}/archive", {
    path: { service_id: id },
  });
}
