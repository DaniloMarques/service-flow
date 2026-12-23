import Link from "next/link";

import { m } from "@/shared/i18n";
import { cn } from "@/shared/lib/utils";

import { indicator, type Dashboard } from "./api";
import { listLinks, type SharedFilters } from "./links";
import { formatDate } from "./period";

/**
 * The one card of indicators of SCR-07: four cells divided by a 1 px line, two by two below 768. A cell is a link to the list
 * with the same filters when `links` is given; for the Technician (UX-28) it is text, because he does not reach the list. The value is the link, so
 * "N ativas sem prazo" can be a second link of its own, and each link has its whole name ("3 ordens atrasadas, ver lista").
 */
export function IndicatorCard({
  data,
  filters,
  links,
}: {
  data: Dashboard;
  filters: SharedFilters;
  /** False for the Technician: numbers as text, no link */
  links: boolean;
}) {
  const own = data.scope === "own";
  const period = {
    from: data.period.from,
    to: data.period.to,
  };
  const range = m.dashboard.periodRange(
    formatDate(period.from),
    formatDate(period.to),
  );

  return (
    <div
      role="region"
      aria-label={m.dashboard.indicatorsLabel}
      className="grid grid-cols-4 gap-px overflow-hidden rounded-card border border-border-default bg-border-default shadow-card max-md:grid-cols-2"
    >
      <Cell
        className="max-md:order-2"
        label={m.dashboard.open}
        count={data.open.total}
        spoken={m.dashboard.cellLabelOpen(data.open.total)}
        href={links ? listLinks.open(filters) : undefined}
        details={
          own
            ? [
                m.dashboard.openDetailTechnician(
                  data.open.by_status.assigned,
                  data.open.by_status.scheduled,
                ),
              ]
            : [
                `${data.open.by_status.open} ${m.dashboard.openLabelShort.open}`,
                `${data.open.by_status.assigned} ${m.dashboard.openLabelShort.assigned}`,
                `${data.open.by_status.scheduled} ${m.dashboard.openLabelShort.scheduled}`,
              ]
        }
      />
      <Cell
        className="max-md:order-3"
        label={m.dashboard.inProgress}
        count={data.in_progress.total}
        spoken={m.dashboard.cellLabelInProgress(data.in_progress.total)}
        href={links ? listLinks.inProgress(filters) : undefined}
        details={[
          `${data.in_progress.by_status.in_progress} ${m.dashboard.runningShort}`,
          `${data.in_progress.by_status.waiting} ${m.dashboard.waitingShort}`,
        ]}
      />
      <Cell
        className="max-md:order-4"
        label={m.dashboard.completed}
        count={data.completed.total}
        spoken={m.dashboard.cellLabelCompleted(data.completed.total)}
        href={links ? listLinks.completed(period, filters) : undefined}
        details={[m.dashboard.completedDetail(range)]}
      />
      <Cell
        className="max-md:order-1"
        label={m.dashboard.overdue}
        count={data.overdue.total}
        critical={data.overdue.total > 0}
        spoken={m.dashboard.cellLabelOverdue(data.overdue.total)}
        href={links ? listLinks.overdue(filters) : undefined}
        details={[]}
      >
        <WithoutDueDate
          count={data.overdue.without_due_date_total}
          href={links ? listLinks.withoutDueDate(filters) : undefined}
        />
      </Cell>
    </div>
  );
}

function Cell({
  label,
  count,
  spoken,
  href,
  details,
  critical = false,
  className,
  children,
}: {
  label: string;
  count: number | null;
  spoken: string;
  href?: string;
  details: readonly string[];
  critical?: boolean;
  className?: string;
  children?: React.ReactNode;
}) {
  const value = (
    <>
      <span className="type-body-sm text-text-secondary">{label}</span>
      <span
        className={cn(
          "type-heading-xl",
          critical ? "text-text-critical" : "text-text-default",
        )}
      >
        {indicator(count)}
        {count === null ? (
          <span className="sr-only">{m.dashboard.noDataSpoken}</span>
        ) : null}
      </span>
    </>
  );

  return (
    <div
      className={cn(
        "flex min-w-0 flex-col gap-1 bg-bg-surface-default p-4",
        className,
      )}
    >
      {href && count !== null ? (
        <Link
          href={href}
          aria-label={m.dashboard.cellLinkName(spoken, count)}
          className="flex flex-col rounded-control hover:bg-bg-surface-hover focus-visible:outline-2"
        >
          {value}
        </Link>
      ) : (
        <div className="flex flex-col">{value}</div>
      )}
      {details.map((detail) => (
        <p key={detail} className="type-body-sm text-text-secondary">
          {detail}
        </p>
      ))}
      {children}
    </div>
  );
}

/** "7 ativas sem prazo": counted apart from the overdue ones (BR-DASH-04), a link for the office and text for the Technician. */
function WithoutDueDate({ count, href }: { count: number; href?: string }) {
  if (count === 0) return null;
  const text = m.dashboard.withoutDueDate(count);
  return (
    <p className="type-body-sm text-text-secondary">
      {href ? (
        <Link href={href} className="underline underline-offset-2">
          {text}
        </Link>
      ) : (
        text
      )}
    </p>
  );
}
