import { m } from "@/shared/i18n";
import { formatDateTime } from "@/shared/lib/format";

import type { HistoryEntry } from "./workflow-api";

/** A line of the history as the screen draws it. */
export type TimelineItem = {
  id: string;
  /** "Rafael Dias agendou a visita para 15/12 às 14:00" */
  text: string;
  /** The lines under it: from and to, the reason, the note */
  details: string[];
  /** The instant, for `<time>` */
  at: string;
};

/**
 * The events that a status row already says: a transition and its companion events share the instant, so the row "agendou a visita" and the
 * event `scheduled` are one line on the screen, with the date that the event adds. The companion events that say nothing more are left out.
 */
const COMPANIONS: Record<string, readonly string[]> = {
  T01: ["assigned"],
  T03: ["scheduled"],
  T04: ["unassigned"],
  T08: ["unscheduled"],
  T09: ["unassigned", "unscheduled"],
  T15: ["scheduled"],
  T18: ["reopened"],
};

type Change = {
  old?: unknown;
  new?: unknown;
  old_name?: string | null;
  new_name?: string | null;
};

function changesOf(entry: HistoryEntry): Record<string, Change> {
  return (entry.changes ?? {}) as Record<string, Change>;
}

function statusName(status: string | null | undefined): string {
  return status
    ? (m.status[status as keyof typeof m.status] ?? status)
    : m.workflow.historyNone;
}

function when(value: unknown, timeZone: string): string {
  return typeof value === "string"
    ? formatDateTime(value, timeZone, "sentence")
    : m.workflow.historyNone;
}

function valueOf(field: string, value: unknown, timeZone: string): string {
  if (value === null || value === undefined) return m.workflow.historyNone;
  if (field === "scheduled_at" || field === "due_at")
    return when(value, timeZone);
  if (field === "priority")
    return m.priority[value as keyof typeof m.priority] ?? String(value);
  if (field === "outcome")
    return m.workflow.outcomeOptions[String(value)] ?? String(value);
  return String(value);
}

/** The lines under an event that is not a transition: what changed, before and after, for the fields that fit in a line. */
function eventDetails(entry: HistoryEntry, timeZone: string): string[] {
  const changes = changesOf(entry);
  const lines: string[] = [];

  for (const field of [
    "priority",
    "due_at",
    "scheduled_at",
    "estimated_duration_minutes",
    "outcome",
  ]) {
    const change = changes[field];
    if (change && "old" in change && "new" in change)
      lines.push(
        m.workflow.historyChange(
          m.workflow.historyFields[field] ?? field,
          valueOf(field, change.old, timeZone),
          valueOf(field, change.new, timeZone),
        ),
      );
  }

  // Free text and references are only named, never copied into a line
  if (
    entry.event_type === "field_updated" ||
    entry.event_type === "result_updated"
  ) {
    const named = Object.keys(changes)
      .filter((field) => !["outcome"].includes(field))
      .map((field) => m.workflow.historyFields[field] ?? field);
    if (named.length > 0) lines.push(named.join(", "));
  }
  const technician = changes.technician_id;
  if (technician?.old_name) {
    lines.push(
      technician.new_name
        ? m.workflow.historyChange(
            m.workflow.historyTechnician,
            technician.old_name,
            technician.new_name,
          )
        : `${m.workflow.historyTechnician}: ${technician.old_name}`,
    );
  }
  if (entry.reason) lines.push(m.workflow.historyReason(entry.reason));
  return lines;
}

/**
 * The timeline of SCR-10 from the entries of the API (newest first): one line per transition, with the companion events folded into it, and one
 * line per other event. An event whose transition is not among the entries loaded (it is on the next page) stays as a line of its own.
 */
export function buildTimeline(
  entries: readonly HistoryEntry[],
  timeZone: string,
): TimelineItem[] {
  const folded = new Set<string>();
  const extra = new Map<string, HistoryEntry[]>();

  for (const row of entries) {
    if (row.kind !== "status_change" || !row.transition_code) continue;
    const companions = COMPANIONS[row.transition_code] ?? [];
    const mine = entries.filter(
      (event) =>
        event.kind === "event" &&
        event.occurred_at === row.occurred_at &&
        companions.includes(event.event_type) &&
        !folded.has(event.id),
    );
    for (const event of mine) folded.add(event.id);
    extra.set(row.id, mine);
  }

  const items: TimelineItem[] = [];
  for (const entry of entries) {
    if (folded.has(entry.id)) continue;
    const who = entry.actor?.name ?? m.workflow.historySystem;

    if (entry.kind === "status_change") {
      const code = entry.transition_code ?? "";
      let text = `${who} ${m.workflow.historyTransition[code] ?? m.workflow.historyEvent.field_updated}`;
      const assigned = (extra.get(entry.id) ?? []).find(
        (event) => event.event_type === "assigned",
      );
      const name = assigned
        ? changesOf(assigned).technician_id?.new_name
        : null;
      if (name) text = `${who} ${m.workflow.historyAssignedTo(name)}`;
      const scheduled = (extra.get(entry.id) ?? []).find(
        (event) => event.event_type === "scheduled",
      );
      const date = scheduled
        ? (changesOf(scheduled).scheduled_at?.new ?? null)
        : null;
      if (date) text += ` ${m.workflow.historyAt(when(date, timeZone))}`;

      const details = [
        m.workflow.historyFromTo(
          statusName(entry.from_status),
          statusName(entry.to_status),
        ),
      ];
      const reason =
        entry.reason ??
        (extra.get(entry.id) ?? []).find((event) => event.reason)?.reason;
      if (reason) details.push(m.workflow.historyReason(reason));
      if (entry.waiting_reason)
        details.push(
          m.workflow.historyWaiting(
            m.workflow.pauseReasons[entry.waiting_reason] ??
              entry.waiting_reason,
          ),
        );
      if (entry.note) details.push(m.workflow.historyNote(entry.note));
      if (entry.outcome)
        details.push(
          `${m.workflow.outcomeLegend}: ${m.workflow.outcomeOptions[entry.outcome] ?? entry.outcome}`,
        );
      items.push({ id: entry.id, text, details, at: entry.occurred_at });
    } else {
      const name = changesOf(entry).technician_id?.new_name;
      items.push({
        id: entry.id,
        text:
          entry.event_type === "assigned" && name
            ? `${who} ${m.workflow.historyAssignedTo(name)}`
            : `${who} ${m.workflow.historyEvent[entry.event_type] ?? entry.event_type}`,
        details: eventDetails(entry, timeZone),
        at: entry.occurred_at,
      });
    }
  }
  return items;
}
