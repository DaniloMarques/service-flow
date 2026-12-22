// pt-BR formatting for what the API sends as plain data: money as a decimal string,
// phones as digits with the country code, instants in UTC. Pure functions, no state: the company timezone and currency
// come in as arguments (the components read them from the session).

const LOCALE = "pt-BR";

/**
 * Money. The API sends a decimal string ("1234.50"): it goes to Intl as the string, never through a float, so no
 * digit is lost. An empty or malformed value is "-" instead of a wrong amount.
 */
export function formatMoney(
  value: string | null | undefined,
  currency = "BRL",
): string {
  if (value === null || value === undefined || !/^-?\d+(\.\d+)?$/.test(value))
    return "-";
  return new Intl.NumberFormat(LOCALE, { style: "currency", currency }).format(
    value as unknown as number,
  );
}

/**
 * Phone from digits with the country code (conventions.md 6.4: "5511999990000"). Brazilian numbers show as
 * "(11) 99999-0000" or "(11) 3333-4444"; any other country keeps "+code digits" without guessing a national format.
 * Anything that is not a plausible phone is returned as it came, so nothing is hidden.
 */
export function formatPhone(value: string | null | undefined): string {
  if (!value) return "-";
  const digits = value.replace(/\D/g, "");
  const national =
    digits.startsWith("55") && (digits.length === 12 || digits.length === 13)
      ? digits.slice(2)
      : digits.length === 10 || digits.length === 11
        ? digits
        : null;

  if (national) {
    const area = national.slice(0, 2);
    const number = national.slice(2);
    const split = number.length - 4;
    return `(${area}) ${number.slice(0, split)}-${number.slice(split)}`;
  }
  return digits.length >= 8 ? `+${digits}` : value;
}

export type DateTimeStyle = "table" | "sentence";

type Zoned = {
  year: number;
  month: string;
  day: string;
  hour: string;
  minute: string;
};

function zoned(date: Date, timeZone: string): Zoned {
  const parts = Object.fromEntries(
    new Intl.DateTimeFormat("en-GB", {
      timeZone,
      hourCycle: "h23",
      year: "numeric",
      month: "2-digit",
      day: "2-digit",
      hour: "2-digit",
      minute: "2-digit",
    })
      .formatToParts(date)
      .map((part) => [part.type, part.value]),
  );
  return {
    year: Number(parts.year),
    month: parts.month,
    day: parts.day,
    hour: parts.hour,
    minute: parts.minute,
  };
}

/**
 * An instant in the timezone of the company: the year is left out in the current year.
 * "table" is for tables and metadata ("11/12 09:00"), "sentence" for data lists and phrases ("11/12 às 09:00"); another
 * year shows "11/12/2025 09:00". `now` is injectable so that tests do not depend on the clock.
 */
export function formatDateTime(
  value: string | Date | null | undefined,
  timeZone: string,
  style: DateTimeStyle = "table",
  now: Date = new Date(),
): string {
  if (!value) return "-";
  const date = value instanceof Date ? value : new Date(value);
  if (Number.isNaN(date.getTime())) return "-";

  const at = zoned(date, timeZone);
  const sameYear = at.year === zoned(now, timeZone).year;
  const day = sameYear
    ? `${at.day}/${at.month}`
    : `${at.day}/${at.month}/${at.year}`;
  const time = `${at.hour}:${at.minute}`;

  return style === "sentence" ? `${day} às ${time}` : `${day} ${time}`;
}

/** Only the date ("11/12", "11/12/2025"), with the same year rule. */
export function formatDate(
  value: string | Date | null | undefined,
  timeZone: string,
  now: Date = new Date(),
): string {
  if (!value) return "-";
  const date = value instanceof Date ? value : new Date(value);
  if (Number.isNaN(date.getTime())) return "-";

  const at = zoned(date, timeZone);
  return at.year === zoned(now, timeZone).year
    ? `${at.day}/${at.month}`
    : `${at.day}/${at.month}/${at.year}`;
}
