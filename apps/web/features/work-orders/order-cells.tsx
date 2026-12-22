"use client";

import * as React from "react";
import Link from "next/link";

import { m } from "@/shared/i18n";
import { DateTime, PriorityLabel, StatusBadge } from "@/shared/patterns";

import type { WorkOrderSummary } from "./api";
import { elapsedText } from "./zoned";

/** "OS-2026-000123" as a link to the detail (SCR-10). `aria-label` says what the link opens. */
export function NumberLink({ order }: { order: WorkOrderSummary }) {
  return (
    <Link
      href={`/work-orders/${order.id}`}
      className="font-medium text-text-link hover:underline"
    >
      {order.number}
    </Link>
  );
}

/** The customer and, under it, the service: the second column of SCR-08 (the service keeps its name after it is archived). */
export function CustomerAndService({ order }: { order: WorkOrderSummary }) {
  return (
    <span className="flex flex-col">
      <span>{order.customer.name}</span>
      <span className="type-body-sm text-text-secondary">
        {order.service.name}
      </span>
    </span>
  );
}

/** The visit: date and time in the timezone of the company and the duration under it (US-SCH-01), or "Sem data". */
export function ScheduledCell({ order }: { order: WorkOrderSummary }) {
  if (!order.scheduled_at)
    return (
      <span className="text-text-secondary">{m.workOrders.notScheduled}</span>
    );
  return (
    <span className="flex flex-col">
      <DateTime value={order.scheduled_at} />
      <span className="type-body-sm text-text-secondary">
        {m.workOrders.minutes(order.estimated_duration_minutes)}
      </span>
    </span>
  );
}

/** The manual deadline; an order that is overdue says for how long (BR-WO-14), in text and not by color alone. */
export function DueCell({ order }: { order: WorkOrderSummary }) {
  if (!order.due_at)
    return <span className="text-text-secondary">{m.workOrders.noDue}</span>;
  return (
    <span className="flex flex-col">
      <DateTime value={order.due_at} />
      {order.is_overdue ? (
        <span className="type-body-sm font-medium text-text-critical">
          {m.workOrders.overdueFor(elapsedText(order.due_at))}
        </span>
      ) : null}
    </span>
  );
}

/** Status and priority as one line of badges, for the narrow screens and the cards. */
export function StatusAndPriority({ order }: { order: WorkOrderSummary }) {
  return (
    <span className="flex flex-wrap items-center gap-2">
      <StatusBadge status={order.status} />
      <PriorityLabel priority={order.priority} withNoun />
    </span>
  );
}

export function TechnicianName({ order }: { order: WorkOrderSummary }) {
  return order.technician ? (
    <>{order.technician.name}</>
  ) : (
    <span className="text-text-secondary">{m.workOrders.noTechnician}</span>
  );
}
