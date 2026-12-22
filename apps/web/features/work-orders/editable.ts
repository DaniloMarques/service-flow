import { m } from "@/shared/i18n";

import type { WorkOrderStatus } from "./api";

/**
 * Which field of an order may be edited in which status (BR-WO-30, the same table as the backend `EditableFields`): the customer only in
 * `open`; address, contact, equipment and service until the visit is scheduled; description, priority and deadline until the work is done.
 * The API is the real control (a 409 `field_not_editable`); this table only tells the form which fields to open and why the others are closed.
 */
export type EditableField =
  | "customer_id"
  | "address_id"
  | "contact_id"
  | "asset_id"
  | "service_id"
  | "description"
  | "priority"
  | "due_at";

const BEFORE_VISIT: readonly WorkOrderStatus[] = [
  "open",
  "assigned",
  "scheduled",
];
const UNTIL_DONE: readonly WorkOrderStatus[] = [
  "open",
  "assigned",
  "scheduled",
  "in_progress",
  "waiting",
];

const RULES: Record<EditableField, readonly WorkOrderStatus[]> = {
  customer_id: ["open"],
  address_id: BEFORE_VISIT,
  contact_id: BEFORE_VISIT,
  asset_id: BEFORE_VISIT,
  service_id: BEFORE_VISIT,
  description: UNTIL_DONE,
  priority: UNTIL_DONE,
  due_at: UNTIL_DONE,
};

export function canEdit(
  field: EditableField,
  status: WorkOrderStatus,
): boolean {
  return RULES[field].includes(status);
}

/** Closed or cancelled: read only as a whole (BR-WO-31). */
export function isLocked(status: WorkOrderStatus): boolean {
  return status === "closed" || status === "cancelled";
}

/** The reason that the form gives for a field it keeps closed ("Cliente só pode mudar em ordem Aberta"). */
export function whyClosed(field: EditableField): string {
  if (field === "customer_id") return m.workOrders.onlyOpenCustomer;
  if (RULES[field] === BEFORE_VISIT) return m.workOrders.onlyBeforeVisit;
  return m.workOrders.noMoreEdits;
}
