import { describe, expect, it } from "vitest";

import { formatDate, formatDateTime, formatMoney, formatPhone } from "./format";

// Spaces that Intl puts between the symbol and the number are no-break spaces
const plain = (text: string) => text.replace(/ /g, " ");

describe("formatMoney (BRL, pt-BR, decimal string)", () => {
  it("formats the decimal string with the Brazilian separators", () => {
    expect(plain(formatMoney("1234.5"))).toBe("R$ 1.234,50");
    expect(plain(formatMoney("0.00"))).toBe("R$ 0,00");
    expect(plain(formatMoney("1000000"))).toBe("R$ 1.000.000,00");
    expect(plain(formatMoney("-15.9"))).toBe("-R$ 15,90");
  });

  it("does not lose digits that a float would (the value stays a string)", () => {
    expect(plain(formatMoney("9007199254740993.01"))).toBe(
      "R$ 9.007.199.254.740.993,01",
    );
  });

  it("shows a dash for an absent or malformed value, never a wrong amount", () => {
    for (const bad of [null, undefined, "", "abc", "1,5", "1e3", "12."]) {
      expect(formatMoney(bad)).toBe("-");
    }
  });

  it("takes the currency of the company", () => {
    expect(plain(formatMoney("10", "USD"))).toBe("US$ 10,00");
  });
});

describe("formatPhone (digits with country code)", () => {
  it("formats Brazilian mobile and landline numbers, with or without the country code", () => {
    expect(formatPhone("5511999990000")).toBe("(11) 99999-0000");
    expect(formatPhone("551133334444")).toBe("(11) 3333-4444");
    expect(formatPhone("11999990000")).toBe("(11) 99999-0000");
    expect(formatPhone("1133334444")).toBe("(11) 3333-4444");
  });

  it("ignores punctuation already present", () => {
    expect(formatPhone("+55 (21) 98888-7777")).toBe("(21) 98888-7777");
  });

  it("keeps a foreign number as +digits and returns a short value untouched", () => {
    expect(formatPhone("14155550123")).toBe("(14) 15555-0123");
    expect(formatPhone("447911123456")).toBe("+447911123456");
    expect(formatPhone("1234")).toBe("1234");
    expect(formatPhone(null)).toBe("-");
    expect(formatPhone("")).toBe("-");
  });
});

describe("formatDateTime (company timezone, year rule of wireframes 2.4)", () => {
  const now = new Date("2026-12-20T15:00:00Z");

  it("omits the year in the current year: table and sentence styles", () => {
    expect(
      formatDateTime("2026-12-11T12:00:00Z", "America/Sao_Paulo", "table", now),
    ).toBe("11/12 09:00");
    expect(
      formatDateTime(
        "2026-12-11T12:00:00Z",
        "America/Sao_Paulo",
        "sentence",
        now,
      ),
    ).toBe("11/12 às 09:00");
  });

  it("shows the year of another year", () => {
    expect(
      formatDateTime("2025-12-11T12:00:00Z", "America/Sao_Paulo", "table", now),
    ).toBe("11/12/2025 09:00");
    expect(
      formatDateTime(
        "2025-12-11T12:00:00Z",
        "America/Sao_Paulo",
        "sentence",
        now,
      ),
    ).toBe("11/12/2025 às 09:00");
  });

  it("uses the timezone of the company, not the one of the browser", () => {
    const instant = "2026-12-11T02:30:00Z";
    expect(formatDateTime(instant, "America/Sao_Paulo", "table", now)).toBe(
      "10/12 23:30",
    );
    expect(formatDateTime(instant, "America/Manaus", "table", now)).toBe(
      "10/12 22:30",
    );
    expect(formatDateTime(instant, "UTC", "table", now)).toBe("11/12 02:30");
  });

  it("decides the current year in the company timezone too (new year eve)", () => {
    const nowUtc = new Date("2027-01-01T01:00:00Z"); // still 2026 in São Paulo
    expect(
      formatDateTime(
        "2026-12-31T20:00:00Z",
        "America/Sao_Paulo",
        "table",
        nowUtc,
      ),
    ).toBe("31/12 17:00");
    expect(formatDateTime("2026-12-31T20:00:00Z", "UTC", "table", nowUtc)).toBe(
      "31/12/2026 20:00",
    );
  });

  it("answers a dash for an absent or invalid instant", () => {
    expect(formatDateTime(null, "UTC")).toBe("-");
    expect(formatDateTime("not a date", "UTC")).toBe("-");
  });

  it("formats a date alone with the same year rule", () => {
    expect(formatDate("2026-12-11T12:00:00Z", "America/Sao_Paulo", now)).toBe(
      "11/12",
    );
    expect(formatDate("2025-12-11T12:00:00Z", "America/Sao_Paulo", now)).toBe(
      "11/12/2025",
    );
  });
});
