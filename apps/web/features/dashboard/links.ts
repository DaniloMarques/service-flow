import type { ActiveStatus } from "./api";
import type { Period } from "./period";

/** The filters of the panel that the list of orders also has (the cell opens the list with the same filters, BR-DASH-00 e). */
export type SharedFilters = {
  technician_id?: string;
  service_id?: string;
  priority?: string;
};

function href(params: Record<string, string | undefined>): string {
  const query = new URLSearchParams();
  for (const [name, value] of Object.entries(params)) {
    if (value) query.set(name, value);
  }
  const text = query.toString();
  return text ? `/work-orders?${text}` : "/work-orders";
}

const shared = (filters: SharedFilters) => ({
  technician_id: filters.technician_id,
  service_id: filters.service_id,
  priority: filters.priority,
});

export const OPEN_STATUSES = "open,assigned,scheduled";
export const IN_PROGRESS_STATUSES = "in_progress,waiting";

/** SCR-08 with the tab or the status that the cell counts. */
export const listLinks = {
  open: (filters: SharedFilters) =>
    href({ status: OPEN_STATUSES, ...shared(filters) }),
  inProgress: (filters: SharedFilters) =>
    href({ status: IN_PROGRESS_STATUSES, ...shared(filters) }),
  completed: (period: Period, filters: SharedFilters) =>
    href({
      status: "completed,closed",
      completed_from: period.from,
      completed_to: period.to,
      ...shared(filters),
    }),
  overdue: (filters: SharedFilters) =>
    href({ view: "overdue", ...shared(filters) }),
  withoutDueDate: (filters: SharedFilters) =>
    href({ view: "no_due_date", ...shared(filters) }),
  status: (status: ActiveStatus, filters: SharedFilters) =>
    href({ status, ...shared(filters) }),
};
