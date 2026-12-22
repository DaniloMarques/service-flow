import { describe, expect, it } from "vitest";

import {
  dayOf,
  elapsedText,
  instantToZoned,
  isPast,
  zonedToInstant,
} from "./zoned";

const SP = "America/Sao_Paulo";

describe("zonedToInstant", () => {
  it("turns the date and time of the company into the UTC instant (São Paulo is UTC-3)", () => {
    expect(zonedToInstant("2026-12-16", "18:00", SP)).toBe(
      "2026-12-16T21:00:00Z",
    );
    expect(zonedToInstant("2026-12-16", "23:30", SP)).toBe(
      "2026-12-17T02:30:00Z",
    );
  });

  it("follows the timezone given, east and west of UTC", () => {
    expect(zonedToInstant("2026-12-16", "08:00", "Asia/Tokyo")).toBe(
      "2026-12-15T23:00:00Z",
    );
    expect(zonedToInstant("2026-06-01", "12:00", "UTC")).toBe(
      "2026-06-01T12:00:00Z",
    );
  });

  it("settles an hour that exists after the change of the clock", () => {
    // New York changed to summer time on 2026-03-08 at 02:00: 12:00 that day is UTC-4
    expect(zonedToInstant("2026-03-08", "12:00", "America/New_York")).toBe(
      "2026-03-08T16:00:00Z",
    );
    expect(zonedToInstant("2026-03-07", "12:00", "America/New_York")).toBe(
      "2026-03-07T17:00:00Z",
    );
  });

  it("refuses what is not a real date or time", () => {
    for (const [date, time] of [
      ["2026-02-30", "10:00"],
      ["2026-13-01", "10:00"],
      ["2026-12-16", "24:00"],
      ["2026-12-16", "10:60"],
      ["16/12/2026", "10:00"],
      ["2026-12-16", "10h"],
      ["", ""],
    ] as const)
      expect(zonedToInstant(date, time, SP), `${date} ${time}`).toBeNull();
  });
});

describe("instantToZoned", () => {
  it("is the inverse of zonedToInstant", () => {
    expect(instantToZoned("2026-12-16T21:00:00Z", SP)).toEqual({
      date: "2026-12-16",
      time: "18:00",
    });
    expect(instantToZoned("2026-12-17T02:30:00Z", SP)).toEqual({
      date: "2026-12-16",
      time: "23:30",
    });
    const instant = "2026-07-04T13:45:00Z";
    const { date, time } = instantToZoned(instant, "Asia/Kolkata");
    expect(zonedToInstant(date, time, "Asia/Kolkata")).toBe(instant);
  });

  it("is empty for no instant or a bad one", () => {
    expect(instantToZoned(null, SP)).toEqual({ date: "", time: "" });
    expect(instantToZoned("not an instant", SP)).toEqual({
      date: "",
      time: "",
    });
  });
});

describe("dayOf and elapsedText", () => {
  it("names the day in the timezone", () => {
    expect(dayOf("2026-12-17T02:30:00Z", SP)).toBe("2026-12-16");
  });

  it("says how long ago, in days, hours or minutes", () => {
    const now = new Date("2026-12-20T12:00:00Z");
    expect(elapsedText("2026-12-17T12:00:00Z", now)).toBe("3 dias");
    expect(elapsedText("2026-12-19T11:00:00Z", now)).toBe("1 dia");
    expect(elapsedText("2026-12-20T09:00:00Z", now)).toBe("3 horas");
    expect(elapsedText("2026-12-20T10:30:00Z", now)).toBe("1 hora");
    expect(elapsedText("2026-12-20T11:45:00Z", now)).toBe("15 min");
    expect(elapsedText("2026-12-20T12:00:00Z", now)).toBe("1 min");
  });
});

describe("isPast", () => {
  it("allows a minute of slack for the clock of the device", () => {
    const now = new Date("2026-12-20T12:00:00Z");
    expect(isPast("2026-12-20T11:58:00Z", now)).toBe(true);
    expect(isPast("2026-12-20T11:59:30Z", now)).toBe(false);
    expect(isPast("2026-12-20T12:00:00Z", now)).toBe(false);
    expect(isPast("2027-01-01T00:00:00Z", now)).toBe(false);
  });
});
