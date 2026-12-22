import type { WorkOrderStatus } from "./api";
import type { ActionName } from "./workflow-api";

/**
 * Which buttons of SCR-10 and SCR-13 an order gets. The API decides what is allowed (`allowed_actions`, which
 * already follows the matrix of the workflow, the status and the permission of the person); this file only decides where each allowed action goes
 * on the screen: the primary one, the secondary ones that fit in the header, the "Mais ações" menu. An action that is not in `allowed_actions`
 * is never on the screen, so there is no button for an action the API would refuse (US-SEC-08, "esconder o botão não é controle" is the other side:
 * the API still refuses it).
 */

/** The order in which the actions of a status are offered: the first allowed one that can be primary is the primary. */
const PREFERENCE: Record<WorkOrderStatus, readonly ActionName[]> = {
  open: ["assign", "edit", "cancel"],
  assigned: ["schedule", "start", "reassign", "unassign", "edit", "cancel"],
  scheduled: [
    "reschedule",
    "start",
    "unschedule",
    "reassign",
    "unassign",
    "edit",
    "cancel",
  ],
  in_progress: ["complete", "pause", "edit", "cancel"],
  waiting: ["reschedule_visit", "resume", "reassign", "edit", "cancel"],
  completed: ["close", "reopen"],
  closed: [],
  cancelled: [],
};

/** What goes in the header next to the primary action, when it is allowed (at most two); the rest is in "Mais ações". */
const VISIBLE: readonly ActionName[] = [
  "start",
  "resume",
  "pause",
  "reopen",
  "edit",
];

/** Edit and cancel are never primary: the wireframe has them as secondary and in the menu. */
const NEVER_PRIMARY: readonly ActionName[] = ["edit", "cancel"];

export type OfficePlan = {
  primary: ActionName | null;
  /** In the header, left of the primary, at most two */
  secondary: ActionName[];
  /** In "Mais ações", the destructive "cancel" last */
  more: ActionName[];
};

export function planOffice(
  status: WorkOrderStatus,
  allowed: readonly ActionName[],
): OfficePlan {
  const offered = PREFERENCE[status].filter((action) =>
    allowed.includes(action),
  );
  const primary =
    offered.find((action) => !NEVER_PRIMARY.includes(action)) ?? null;
  const rest = offered.filter((action) => action !== primary);
  const secondary = VISIBLE.filter((action) => rest.includes(action)).slice(
    0,
    2,
  );
  const more = rest.filter((action) => !secondary.includes(action));
  // "Cancelar ordem" is always the last one of the menu
  more.sort((a, b) => Number(a === "cancel") - Number(b === "cancel"));
  return { primary, secondary, more };
}

/** The actions of the bar of the Technician (SCR-13), in the order they are drawn: the secondary one first, the primary one last. */
const FIELD_BAR: Partial<Record<WorkOrderStatus, readonly ActionName[]>> = {
  assigned: ["start"],
  scheduled: ["start"],
  in_progress: ["pause", "complete"],
  waiting: ["resume"],
};

export function planField(
  status: WorkOrderStatus,
  allowed: readonly ActionName[],
): ActionName[] {
  return (FIELD_BAR[status] ?? []).filter((action) => allowed.includes(action));
}

/** The actions that need a dialog; the others (`start`, `resume`) are done with one press. */
export const NEEDS_DIALOG: readonly ActionName[] = [
  "assign",
  "reassign",
  "schedule",
  "reschedule",
  "reschedule_visit",
  "pause",
  "complete",
  "update_result",
  "unassign",
  "unschedule",
  "reopen",
  "cancel",
  "close",
];

export function needsDialog(action: ActionName): boolean {
  return NEEDS_DIALOG.includes(action);
}
