import { describe, expect, it } from "vitest";

import { canEdit, isLocked, whyClosed, type EditableField } from "./editable";
import type { WorkOrderStatus } from "./api";

const FIELDS: EditableField[] = [
  "customer_id",
  "address_id",
  "contact_id",
  "asset_id",
  "service_id",
  "description",
  "priority",
  "due_at",
];

describe("the table of editable fields (BR-WO-30), as the backend has it", () => {
  const allowed: Record<WorkOrderStatus, EditableField[]> = {
    open: FIELDS,
    assigned: FIELDS.filter((field) => field !== "customer_id"),
    scheduled: FIELDS.filter((field) => field !== "customer_id"),
    in_progress: ["description", "priority", "due_at"],
    waiting: ["description", "priority", "due_at"],
    completed: [],
    closed: [],
    cancelled: [],
  };

  for (const [status, fields] of Object.entries(allowed)) {
    it(`${status} allows exactly ${fields.length} of the 8 fields`, () => {
      const open = FIELDS.filter((field) =>
        canEdit(field, status as WorkOrderStatus),
      );
      expect(open).toEqual(fields);
    });
  }

  it("locks closed and cancelled orders as a whole", () => {
    expect(isLocked("closed")).toBe(true);
    expect(isLocked("cancelled")).toBe(true);
    expect(isLocked("completed")).toBe(false);
  });

  it("gives a reason for every field it keeps closed", () => {
    expect(whyClosed("customer_id")).toBe(
      "O cliente só pode mudar em ordem Aberta.",
    );
    expect(whyClosed("address_id")).toContain("visita ser agendada");
    expect(whyClosed("priority")).toContain("descrição, prioridade e prazo");
  });
});
