import type { Dashboard } from "./api";

/** A fictitious answer of `GET /dashboard` as the API writes it (openapi.yaml: Dashboard), with the numbers of the wireframe. */
export function dashboard(extra: Partial<Dashboard> = {}): Dashboard {
  return {
    scope: "company",
    period: {
      from: "2026-12-01",
      to: "2026-12-18",
      timezone: "America/Sao_Paulo",
    },
    generated_at: "2026-12-18T17:30:00Z",
    open: { total: 12, by_status: { open: 4, assigned: 3, scheduled: 5 } },
    in_progress: { total: 5, by_status: { in_progress: 3, waiting: 2 } },
    completed: { total: 34 },
    overdue: {
      total: 3,
      without_due_date_total: 7,
      longest_overdue: [
        {
          id: "0193a5c2-7b1e-7259-9a1b-000000000101",
          number: "OS-2026-000101",
          customer_name: "Padaria Sol",
          due_at: "2026-12-15T21:00:00Z",
          overdue_minutes: 4290,
        },
        {
          id: "0193a5c2-7b1e-7259-9a1b-000000000108",
          number: "OS-2026-000108",
          customer_name: "Condomínio Aurora das Águas Claras e Jardins",
          due_at: "2026-12-17T12:00:00Z",
          overdue_minutes: 1530,
        },
      ],
    },
    active_by_status: {
      open: 4,
      assigned: 3,
      scheduled: 5,
      in_progress: 3,
      waiting: 2,
    },
    ...extra,
  };
}

export const EMPTY: Dashboard = dashboard({
  open: { total: 0, by_status: { open: 0, assigned: 0, scheduled: 0 } },
  in_progress: { total: 0, by_status: { in_progress: 0, waiting: 0 } },
  completed: { total: 0 },
  overdue: { total: 0, without_due_date_total: 0, longest_overdue: [] },
  active_by_status: {
    open: 0,
    assigned: 0,
    scheduled: 0,
    in_progress: 0,
    waiting: 0,
  },
});
