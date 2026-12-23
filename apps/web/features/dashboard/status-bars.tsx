import Link from "next/link";

import { m } from "@/shared/i18n";
import { Card, CardTitle } from "@/shared/ui/card";

import { ACTIVE_STATUSES, type Dashboard } from "./api";
import { listLinks, type SharedFilters } from "./links";

/**
 * "Ordens ativas por status": the name of the status, a bar of 8 px in one hue and the count written out, on a row of 32.
 * The bar is a picture of the number and is hidden from assistive technology; the text carries the value. For the office each row opens the list of that status.
 */
export function StatusBars({
  data,
  filters,
  links,
}: {
  data: Dashboard;
  filters: SharedFilters;
  links: boolean;
}) {
  const counts = data.active_by_status;
  const max = Math.max(1, ...ACTIVE_STATUSES.map((status) => counts[status]));

  return (
    <Card
      role="region"
      aria-labelledby="bars-title"
      className="flex flex-col gap-3"
    >
      <CardTitle id="bars-title">{m.dashboard.barsTitle}</CardTitle>
      <ul aria-label={m.dashboard.barsCaption} className="flex flex-col">
        {ACTIVE_STATUSES.map((status) => {
          const row = (
            <>
              <span className="w-28 shrink-0 type-body-md">
                {m.status[status]}
              </span>
              <span
                aria-hidden="true"
                className="h-2 min-w-0 flex-1 rounded-[2px] bg-bg-surface-selected"
              >
                <span
                  className="block h-2 rounded-[2px] bg-chart-bar"
                  style={{ width: `${(counts[status] / max) * 100}%` }}
                />
              </span>
              <span className="w-8 shrink-0 text-right type-body-md font-medium">
                {counts[status]}
              </span>
            </>
          );
          return (
            <li key={status}>
              {links ? (
                <Link
                  href={listLinks.status(status, filters)}
                  aria-label={m.dashboard.barRow(
                    m.status[status],
                    counts[status],
                  )}
                  className="flex min-h-11 items-center gap-3 rounded-control px-2 hover:bg-bg-surface-hover md:min-h-8"
                >
                  {row}
                </Link>
              ) : (
                <div
                  aria-label={m.dashboard.barRow(
                    m.status[status],
                    counts[status],
                  )}
                  role="group"
                  className="flex min-h-8 items-center gap-3 px-2"
                >
                  {row}
                </div>
              )}
            </li>
          );
        })}
      </ul>
    </Card>
  );
}
