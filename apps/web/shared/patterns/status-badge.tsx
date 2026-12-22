import * as React from "react";
import { Ban } from "lucide-react";

import type { Schemas } from "@/shared/api-client";
import { m } from "@/shared/i18n";
import { cn } from "@/shared/lib/utils";

export type WorkOrderStatus = Schemas["WorkOrderStatus"];
export type WorkOrderPriority = Schemas["WorkOrderPriority"];

type Marker = "ring" | "half" | "full" | "ban";

// tone and marker of each status. The text always says the status; color and marker only reinforce it.
const STATUS: Record<WorkOrderStatus, { classes: string; marker: Marker }> = {
  open: { classes: "bg-status-open-bg text-status-open-fg", marker: "ring" },
  assigned: {
    classes: "bg-status-assigned-bg text-status-assigned-fg",
    marker: "ring",
  },
  scheduled: {
    classes: "bg-status-scheduled-bg text-status-scheduled-fg",
    marker: "ring",
  },
  in_progress: {
    classes: "bg-status-in-progress-bg text-status-in-progress-fg",
    marker: "half",
  },
  waiting: {
    classes: "bg-status-waiting-bg text-status-waiting-fg",
    marker: "half",
  },
  completed: {
    classes: "bg-status-completed-bg text-status-completed-fg",
    marker: "full",
  },
  closed: {
    classes: "bg-status-closed-bg text-status-closed-fg",
    marker: "full",
  },
  cancelled: {
    classes: "bg-status-cancelled-bg text-status-cancelled-fg",
    marker: "ban",
  },
};

/** 8 by 8 marker in the color of the text: ring, left half filled, or full (aria-hidden: the word is the information). */
function StatusMarker({ marker }: { marker: Exclude<Marker, "ban"> }) {
  return (
    <svg
      width="8"
      height="8"
      viewBox="0 0 8 8"
      aria-hidden="true"
      data-marker={marker}
      className="shrink-0"
    >
      <circle
        cx="4"
        cy="4"
        r="3.25"
        fill={marker === "full" ? "currentColor" : "none"}
        stroke="currentColor"
        strokeWidth="1.5"
      />
      {marker === "half" ? (
        <path d="M4 0.75a3.25 3.25 0 0 0 0 6.5z" fill="currentColor" />
      ) : null}
    </svg>
  );
}

/** Badge of a work order status: height 20, radius 6, no border, the 8 labels. */
export function StatusBadge({
  status,
  className,
}: {
  status: WorkOrderStatus;
  className?: string;
}) {
  const { classes, marker } = STATUS[status];

  return (
    <span
      data-status={status}
      className={cn(
        "inline-flex h-5 items-center gap-1 rounded-badge px-(--spacing-badge-inline) type-badge whitespace-nowrap",
        marker !== "ban" && "pl-1.5",
        classes,
        className,
      )}
    >
      {marker === "ban" ? (
        <Ban className="size-3 shrink-0" aria-hidden="true" />
      ) : (
        <StatusMarker marker={marker} />
      )}
      {m.status[status]}
    </span>
  );
}

/**
 * Priority: low and normal are plain text, high is bold text, and urgent is the only colored
 * label. `withNoun` writes "Prioridade alta" for use outside a "Prioridade" column.
 */
export function PriorityLabel({
  priority,
  withNoun = false,
  className,
}: {
  priority: WorkOrderPriority;
  withNoun?: boolean;
  className?: string;
}) {
  const label = withNoun
    ? `Prioridade ${m.priority[priority].toLowerCase()}`
    : m.priority[priority];

  if (priority === "urgent") {
    return (
      <span
        data-priority={priority}
        className={cn(
          "inline-flex h-5 items-center rounded-badge bg-priority-urgent-bg px-(--spacing-badge-inline) type-badge whitespace-nowrap text-priority-urgent-fg",
          className,
        )}
      >
        {label}
      </span>
    );
  }

  return (
    <span
      data-priority={priority}
      className={cn(
        priority === "low" ? "text-text-secondary" : "text-text-default",
        priority === "high" && "font-semibold",
        className,
      )}
    >
      {label}
    </span>
  );
}
