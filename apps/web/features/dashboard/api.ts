import { api } from "@/shared/api-client";
import type { Schemas } from "@/shared/api-client";

export type Dashboard = Schemas["Dashboard"];

/** What the screen asks of `GET /dashboard`: the period in dates of the company and the optional filters (the priorities as the comma text of the contract). */
export type DashboardQuery = {
  from?: string;
  to?: string;
  technician_id?: string;
  service_id?: string;
  priority?: string;
};

// The typed client wants the array of priorities the contract names; the browser sends the comma text it describes (`style: form`, `explode: false`)
type ApiQuery = NonNullable<
  Parameters<typeof api.get<"/dashboard">>[1]
>["query"];

export async function getDashboard(query: DashboardQuery): Promise<Dashboard> {
  const { data } = await api.get("/dashboard", {
    query: query as unknown as ApiQuery,
  });
  return data.data;
}

/** The counters of "Ordens ativas por status" in the order of the workflow. */
export const ACTIVE_STATUSES = [
  "open",
  "assigned",
  "scheduled",
  "in_progress",
  "waiting",
] as const;
export type ActiveStatus = (typeof ACTIVE_STATUSES)[number];

/** BR-DASH-00 f: a value that is missing is "-" and never a 0 that would be read as an answer. */
export function indicator(value: number | null | undefined): string {
  return value === null || value === undefined ? "-" : String(value);
}

/** Nothing to show: no active order and none completed in the period (the empty state of the screen, not a panel of zeros). */
export function isEmpty(data: Dashboard): boolean {
  return (
    data.open.total +
      data.in_progress.total +
      data.completed.total +
      data.overdue.total ===
    0
  );
}
