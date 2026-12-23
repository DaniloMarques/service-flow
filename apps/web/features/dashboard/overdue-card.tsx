import Link from "next/link";

import { m } from "@/shared/i18n";
import { Card, CardTitle } from "@/shared/ui/card";

import type { Dashboard } from "./api";
import { overdueText } from "./format";
import { listLinks, type SharedFilters } from "./links";

/**
 * "Atrasadas há mais tempo" (UX-14): up to five orders with the number, the customer and for how long. Each item opens the order (SCR-10; for the
 * Technician it is his own order, SCR-13). "Ver todas as atrasadas" is the list for the office only: the Technician does not reach it (UX-28).
 */
export function OverdueCard({
  data,
  filters,
  listLink,
}: {
  data: Dashboard;
  filters: SharedFilters;
  listLink: boolean;
}) {
  const items = data.overdue.longest_overdue;

  return (
    <Card
      role="region"
      aria-labelledby="overdue-title"
      className="flex flex-col gap-3"
    >
      <CardTitle id="overdue-title">{m.dashboard.longestTitle}</CardTitle>
      {items.length === 0 ? (
        <p className="type-body-md text-text-secondary">
          {m.dashboard.longestEmpty}
        </p>
      ) : (
        <ul className="flex flex-col">
          {items.map((item) => (
            <li
              key={item.id}
              className="border-t border-border-default first:border-t-0"
            >
              <Link
                href={`/work-orders/${item.id}`}
                aria-label={m.dashboard.longestItem(
                  item.number,
                  item.customer_name,
                  overdueText(item.overdue_minutes),
                )}
                className="flex min-h-11 flex-wrap items-center justify-between gap-x-3 gap-y-1 rounded-control px-2 py-2 hover:bg-bg-surface-hover"
              >
                <span className="flex min-w-0 flex-col">
                  <span className="type-body-md font-medium">
                    {item.number}
                  </span>
                  <span className="type-body-sm [overflow-wrap:anywhere] text-text-secondary">
                    {item.customer_name}
                  </span>
                </span>
                <span className="type-body-sm font-medium text-text-critical">
                  {m.dashboard.overdueFor(overdueText(item.overdue_minutes))}
                </span>
              </Link>
            </li>
          ))}
        </ul>
      )}
      {listLink && data.overdue.total > items.length ? (
        <Link
          href={listLinks.overdue(filters)}
          className="type-body-md font-medium underline underline-offset-2"
        >
          {m.dashboard.seeAllOverdue}
        </Link>
      ) : null}
    </Card>
  );
}
