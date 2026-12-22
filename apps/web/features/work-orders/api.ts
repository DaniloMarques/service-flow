import { api, fetchPage } from "@/shared/api-client";
import type { PageResult, Schemas } from "@/shared/api-client";

export type WorkOrderSummary = Schemas["WorkOrderSummary"];
export type WorkOrder = Schemas["WorkOrder"];
export type WorkOrderStatus = Schemas["WorkOrderStatus"];
export type WorkOrderPriority = Schemas["WorkOrderPriority"];
export type BoardColumn = Schemas["BoardColumn"];
export type TechnicianWorkOrderItem = Schemas["TechnicianWorkOrderItem"];

/** What the screens put in the query: text and numbers, the lists as the comma text of conventions.md 5. */
export type Query = Record<string, string | number | boolean>;

// The typed client wants the arrays that the contract names for `status` and `priority`; the browser sends them as the comma
// text that the contract describes (`style: form`, `explode: false`), so the query is passed through one loose door.
const loose = <T>(query: Query) => query as unknown as T;

export const ORDER_STATUSES = [
  "open",
  "assigned",
  "scheduled",
  "in_progress",
  "waiting",
  "completed",
  "closed",
  "cancelled",
] as const satisfies readonly WorkOrderStatus[];

export const PRIORITIES = [
  "low",
  "normal",
  "high",
  "urgent",
] as const satisfies readonly WorkOrderPriority[];

export const listWorkOrders = (query: Query) =>
  fetchPage("/work-orders", {
    query:
      loose<
        NonNullable<Parameters<typeof fetchPage<"/work-orders">>[1]>["query"]
      >(query),
  });

export async function getBoard(query: Query): Promise<BoardColumn[]> {
  const { data } = await api.get("/work-orders/board", {
    query: loose(query),
  });
  return data.data.columns;
}

export type BoardPage = {
  items: WorkOrderSummary[];
  nextCursor: string | null;
  total: number;
};

export async function getBoardColumn(
  status: WorkOrderStatus,
  query: Query,
): Promise<BoardPage> {
  const { data } = await api.get("/work-orders/board/{status}", {
    path: { status },
    query: loose(query),
  });
  return {
    items: data.data,
    nextCursor: data.meta.next_cursor ?? null,
    total: data.meta.total,
  };
}

export async function getWorkOrder(id: string): Promise<WorkOrder> {
  const { data } = await api.get("/work-orders/{work_order_id}", {
    path: { work_order_id: id },
  });
  return data.data;
}

export async function createWorkOrder(
  body: Schemas["CreateWorkOrderRequest"],
  idempotencyKey: string,
): Promise<WorkOrder> {
  const { data } = await api.post("/work-orders", { body, idempotencyKey });
  return data.data;
}

export async function updateWorkOrder(
  id: string,
  body: Schemas["UpdateWorkOrderRequest"],
): Promise<WorkOrder> {
  const { data } = await api.patch("/work-orders/{work_order_id}", {
    path: { work_order_id: id },
    body,
  });
  return data.data;
}

export const listCustomerOrders = (customerId: string, query: Query) =>
  fetchPage("/customers/{customer_id}/work-orders", {
    path: { customer_id: customerId },
    query: loose(query),
  });

export const listTechnicianOrders = (
  technicianId: string,
  query: Query,
): Promise<PageResult<"/technicians/{technician_id}/work-orders">> =>
  fetchPage("/technicians/{technician_id}/work-orders", {
    path: { technician_id: technicianId },
    query: loose(query),
  });

// What the form and the filters read of the other modules, through their own contract operations (the feature does not import them)

export type CustomerOption = Pick<
  Schemas["CustomerSummary"],
  "id" | "name" | "trade_name" | "type" | "phone" | "email" | "archived_at"
>;

export async function searchCustomers(term: string): Promise<CustomerOption[]> {
  const { items } = await fetchPage("/customers", {
    query: { search: term, per_page: 8, sort: "name" },
  });
  return items;
}

export async function getCustomerName(id: string): Promise<string> {
  const { data } = await api.get("/customers/{customer_id}", {
    path: { customer_id: id },
  });
  return data.data.name;
}

export async function listCustomerAddresses(customerId: string) {
  const { items } = await fetchPage("/customers/{customer_id}/addresses", {
    path: { customer_id: customerId },
    query: { per_page: 100 },
  });
  return items;
}

export async function listCustomerContacts(customerId: string) {
  const { items } = await fetchPage("/customers/{customer_id}/contacts", {
    path: { customer_id: customerId },
    query: { per_page: 100 },
  });
  return items;
}

export async function listCustomerAssets(customerId: string) {
  const { items } = await fetchPage("/customers/{customer_id}/assets", {
    path: { customer_id: customerId },
    query: { per_page: 100 },
  });
  return items;
}

export async function listActiveServices() {
  const { items } = await fetchPage("/services", {
    query: { per_page: 100, sort: "name" },
  });
  return items;
}

export async function listActiveTechnicians() {
  const { items } = await fetchPage("/technicians", {
    query: { per_page: 100, sort: "name" },
  });
  return items;
}
