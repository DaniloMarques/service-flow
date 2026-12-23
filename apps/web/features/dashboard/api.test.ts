import { describe, expect, it } from "vitest";

import { mockApi, json, problem } from "@/test/fixtures";

import { getDashboard, indicator, isEmpty } from "./api";
import { dashboard, EMPTY } from "./test-data";

describe("getDashboard", () => {
  it("asks GET /dashboard with the period and the filters, and gives back the data of the envelope", async () => {
    const calls = mockApi({
      "GET /api/v1/dashboard": json(200, { data: dashboard() }),
    });

    const data = await getDashboard({
      from: "2026-12-01",
      to: "2026-12-18",
      priority: "high,urgent",
    });

    expect(data.open.total).toBe(12);
    const url = new URL(
      calls.find((call) => call.url.includes("/dashboard"))!.url,
    );
    expect(Object.fromEntries(url.searchParams)).toEqual({
      from: "2026-12-01",
      to: "2026-12-18",
      priority: "high,urgent",
    });
  });

  it("the 403 of the Technician with a technician filter is an error with its code", async () => {
    mockApi({
      "GET /api/v1/dashboard": problem(403, "field_forbidden"),
    });

    await expect(getDashboard({ technician_id: "t1" })).rejects.toMatchObject({
      status: 403,
      code: "field_forbidden",
    });
  });
});

describe("indicator", () => {
  it("a value that is missing is a dash, never a zero (BR-DASH-00 f); a real zero is 0", () => {
    expect(indicator(null)).toBe("-");
    expect(indicator(undefined)).toBe("-");
    expect(indicator(0)).toBe("0");
    expect(indicator(34)).toBe("34");
  });
});

describe("isEmpty", () => {
  it("is true only when nothing is open, in progress, completed or overdue", () => {
    expect(isEmpty(EMPTY)).toBe(true);
    expect(isEmpty(dashboard())).toBe(false);
    expect(isEmpty({ ...EMPTY, completed: { total: 1 } })).toBe(false);
  });
});
