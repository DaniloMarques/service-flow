import { describe, expect, it } from "vitest";

import {
  addDays,
  daysBetween,
  formatDate,
  isValidPeriod,
  periodFor,
  todayIn,
} from "./period";

describe("todayIn", () => {
  it("is the day of the company, not the one of UTC: 02:00Z of the 19th is still the 18th in São Paulo", () => {
    expect(todayIn("America/Sao_Paulo", new Date("2026-12-19T02:00:00Z"))).toBe(
      "2026-12-18",
    );
    expect(todayIn("UTC", new Date("2026-12-19T02:00:00Z"))).toBe("2026-12-19");
  });
});

describe("periodFor", () => {
  it("the month so far, the previous month, and the last 7 and 30 days counted with today", () => {
    expect(periodFor("this_month", "2026-12-18")).toEqual({
      from: "2026-12-01",
      to: "2026-12-18",
    });
    expect(periodFor("last_month", "2026-12-18")).toEqual({
      from: "2026-11-01",
      to: "2026-11-30",
    });
    expect(periodFor("last_7", "2026-12-18")).toEqual({
      from: "2026-12-12",
      to: "2026-12-18",
    });
    expect(periodFor("last_30", "2026-12-18")).toEqual({
      from: "2026-11-19",
      to: "2026-12-18",
    });
  });

  it("the previous month of January is December of the year before, and February of a leap year has 29 days", () => {
    expect(periodFor("last_month", "2027-01-05")).toEqual({
      from: "2026-12-01",
      to: "2026-12-31",
    });
    expect(periodFor("last_month", "2028-03-10")).toEqual({
      from: "2028-02-01",
      to: "2028-02-29",
    });
  });

  it("a custom period is what was typed, and the month so far where nothing was typed", () => {
    expect(
      periodFor("custom", "2026-12-18", {
        from: "2026-10-05",
        to: "2026-10-09",
      }),
    ).toEqual({ from: "2026-10-05", to: "2026-10-09" });
    expect(periodFor("custom", "2026-12-18")).toEqual({
      from: "2026-12-01",
      to: "2026-12-18",
    });
  });
});

describe("isValidPeriod", () => {
  it("accepts up to 366 days counted on both ends and refuses the 367th", () => {
    expect(daysBetween("2026-01-01", "2027-01-01")).toBe(366);
    expect(isValidPeriod({ from: "2026-01-01", to: "2027-01-01" })).toBe(true);
    expect(isValidPeriod({ from: "2026-01-01", to: "2027-01-02" })).toBe(false);
  });

  it("refuses a start after the end, a date that does not exist and text", () => {
    expect(isValidPeriod({ from: "2026-12-10", to: "2026-12-09" })).toBe(false);
    expect(isValidPeriod({ from: "2026-02-30", to: "2026-03-01" })).toBe(false);
    expect(isValidPeriod({ from: "", to: "2026-03-01" })).toBe(false);
    expect(isValidPeriod({ from: "01/12/2026", to: "18/12/2026" })).toBe(false);
  });

  it("one day is a period", () => {
    expect(isValidPeriod({ from: "2026-12-18", to: "2026-12-18" })).toBe(true);
  });
});

describe("dates", () => {
  it("adds days across months and years and writes the date as the person reads it", () => {
    expect(addDays("2026-12-31", 1)).toBe("2027-01-01");
    expect(addDays("2026-03-01", -1)).toBe("2026-02-28");
    expect(formatDate("2026-12-01")).toBe("01/12/2026");
  });
});
