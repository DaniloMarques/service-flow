import { describe, expect, it } from "vitest";

import { needsDialog, planField, planOffice } from "./actions";
import { ORDER_STATUSES } from "./api";
import type { ActionName } from "./workflow-api";

// The allowed actions that the API gives the office, by status, for a role that holds every permission of the workflow (the same list as the
// backend `Workflow::allowedActions`, and the table SCR-10)
const OFFICE: Record<string, ActionName[]> = {
  open: ["assign", "cancel", "edit"],
  assigned: ["schedule", "unassign", "start", "cancel", "reassign", "edit"],
  scheduled: [
    "unassign",
    "unschedule",
    "start",
    "cancel",
    "reassign",
    "reschedule",
    "edit",
  ],
  in_progress: ["pause", "complete", "cancel", "edit", "update_result"],
  waiting: [
    "resume",
    "reschedule_visit",
    "cancel",
    "reassign",
    "edit",
    "update_result",
  ],
  completed: ["close", "reopen", "update_result"],
  closed: [],
  cancelled: [],
};

describe("as ações do escritório por status", () => {
  it.each([
    ["open", "assign", ["edit"], ["cancel"]],
    [
      "assigned",
      "schedule",
      ["start", "edit"],
      ["reassign", "unassign", "cancel"],
    ],
    [
      "scheduled",
      "reschedule",
      ["start", "edit"],
      ["unschedule", "reassign", "unassign", "cancel"],
    ],
    ["in_progress", "complete", ["pause", "edit"], ["cancel"]],
    ["waiting", "reschedule_visit", ["resume", "edit"], ["reassign", "cancel"]],
    ["completed", "close", ["reopen"], []],
    ["closed", null, [], []],
    ["cancelled", null, [], []],
  ] as const)(
    "%s: primary %s, secondary %j, menu %j",
    (status, primary, secondary, more) => {
      const plan = planOffice(status, OFFICE[status]);
      expect(plan.primary).toBe(primary);
      expect(plan.secondary).toEqual(secondary);
      expect(plan.more).toEqual(more);
    },
  );

  it("never offers more than the allowed actions, and the result is a card action that is in no button", () => {
    for (const status of ORDER_STATUSES) {
      const plan = planOffice(status, OFFICE[status]);
      const shown = [plan.primary, ...plan.secondary, ...plan.more].filter(
        Boolean,
      );
      for (const action of shown)
        expect(OFFICE[status]).toContain(action as ActionName);
      expect(shown).not.toContain("update_result");
      expect(plan.secondary.length).toBeLessThanOrEqual(2);
      // "Cancelar ordem" is always the last of the menu
      if (plan.more.includes("cancel")) expect(plan.more.at(-1)).toBe("cancel");
    }
  });

  it("without schedule.manage the start is the primary one of an assigned or scheduled order, and the resume the one of a waiting order", () => {
    expect(planOffice("scheduled", ["start", "reassign", "edit"]).primary).toBe(
      "start",
    );
    expect(planOffice("assigned", ["start", "edit"]).primary).toBe("start");
    expect(planOffice("waiting", ["resume", "edit"]).primary).toBe("resume");
  });

  it("an order the person may only read has no primary action and no menu", () => {
    for (const status of ORDER_STATUSES)
      expect(planOffice(status, [])).toEqual({
        primary: null,
        secondary: [],
        more: [],
      });
    // edit alone is a secondary action, never a primary one
    expect(planOffice("open", ["edit"])).toEqual({
      primary: null,
      secondary: ["edit"],
      more: [],
    });
  });
});

describe("a barra do técnico (SCR-13)", () => {
  it.each([
    ["assigned", ["start"], ["start"]],
    ["scheduled", ["start"], ["start"]],
    [
      "in_progress",
      ["pause", "complete", "update_result"],
      ["pause", "complete"],
    ],
    ["waiting", ["resume", "update_result"], ["resume"]],
    ["completed", ["update_result"], []],
    ["closed", [], []],
    ["cancelled", [], []],
    ["open", [], []],
  ] as const)("%s: %j gives the bar %j", (status, allowed, bar) => {
    expect(planField(status, [...allowed])).toEqual(bar);
  });

  it("an action that the order does not allow is not in the bar", () => {
    expect(planField("in_progress", ["pause"])).toEqual(["pause"]);
    expect(planField("in_progress", [])).toEqual([]);
  });
});

describe("quais ações abrem um diálogo", () => {
  it("start and resume are done with one press; every other action asks for something", () => {
    expect(needsDialog("start")).toBe(false);
    expect(needsDialog("resume")).toBe(false);
    expect(needsDialog("edit")).toBe(false);
    for (const action of [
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
    ] as const)
      expect(needsDialog(action)).toBe(true);
  });
});
