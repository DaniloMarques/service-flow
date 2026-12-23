import { describe, expect, it } from "vitest";

import { listLinks } from "./links";

const none = {};

describe("the list that each cell opens", () => {
  it("open and in progress are the statuses of the cell", () => {
    expect(listLinks.open(none)).toBe(
      "/work-orders?status=open%2Cassigned%2Cscheduled",
    );
    expect(listLinks.inProgress(none)).toBe(
      "/work-orders?status=in_progress%2Cwaiting",
    );
  });

  it("overdue and without a deadline are the tabs of the list", () => {
    expect(listLinks.overdue(none)).toBe("/work-orders?view=overdue");
    expect(listLinks.withoutDueDate(none)).toBe(
      "/work-orders?view=no_due_date",
    );
  });

  it("completed carries the period of the panel, the finished statuses and nothing else", () => {
    const url = new URL(
      listLinks.completed({ from: "2026-12-01", to: "2026-12-18" }, none),
      "http://x",
    );
    expect(Object.fromEntries(url.searchParams)).toEqual({
      status: "completed,closed",
      completed_from: "2026-12-01",
      completed_to: "2026-12-18",
    });
  });

  it("the filters of the panel go to the list with every cell, and the period only to the completed ones", () => {
    const filters = {
      technician_id: "t1",
      service_id: "s1",
      priority: "high,urgent",
    };
    for (const href of [
      listLinks.open(filters),
      listLinks.inProgress(filters),
      listLinks.overdue(filters),
      listLinks.withoutDueDate(filters),
      listLinks.status("waiting", filters),
    ]) {
      const params = new URL(href, "http://x").searchParams;
      expect(params.get("technician_id")).toBe("t1");
      expect(params.get("service_id")).toBe("s1");
      expect(params.get("priority")).toBe("high,urgent");
      expect(params.has("completed_from")).toBe(false);
    }
  });

  it("a status row is the list of that one status", () => {
    expect(listLinks.status("waiting", none)).toBe(
      "/work-orders?status=waiting",
    );
  });
});
