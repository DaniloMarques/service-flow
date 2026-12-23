/** The period choices of SCR-07 and the dates they mean, in calendar days of the company (BR-DASH-00 b). */
export const PERIODS = [
  "this_month",
  "last_month",
  "last_7",
  "last_30",
  "custom",
] as const;
export type PeriodKey = (typeof PERIODS)[number];

export const MAX_PERIOD_DAYS = 366;

export type Period = { from: string; to: string };

const pad = (value: number) => String(value).padStart(2, "0");
const iso = (year: number, month: number, day: number) =>
  `${year}-${pad(month)}-${pad(day)}`;

/** Today as a calendar date in the time zone of the company, not in the one of the browser. */
export function todayIn(timeZone: string, now: Date = new Date()): string {
  const parts = new Intl.DateTimeFormat("en-CA", {
    timeZone,
    year: "numeric",
    month: "2-digit",
    day: "2-digit",
  }).format(now);
  return parts;
}

/** Adds days to a calendar date (UTC arithmetic on the date alone: no time zone, no daylight saving). */
export function addDays(date: string, days: number): string {
  const [year, month, day] = date.split("-").map(Number) as [
    number,
    number,
    number,
  ];
  const moved = new Date(Date.UTC(year, month - 1, day + days));
  return iso(
    moved.getUTCFullYear(),
    moved.getUTCMonth() + 1,
    moved.getUTCDate(),
  );
}

/** Calendar days from `from` to `to`, both counted. */
export function daysBetween(from: string, to: string): number {
  const at = (date: string) => {
    const [year, month, day] = date.split("-").map(Number) as [
      number,
      number,
      number,
    ];
    return Date.UTC(year, month - 1, day);
  };
  return Math.round((at(to) - at(from)) / 86_400_000) + 1;
}

/** The dates of a preset; `custom` takes the dates the user typed. */
export function periodFor(
  key: PeriodKey,
  today: string,
  custom?: Partial<Period>,
): Period {
  const [year, month] = today.split("-").map(Number) as [number, number];
  switch (key) {
    case "this_month":
      return { from: iso(year, month, 1), to: today };
    case "last_month": {
      const previous = month === 1 ? [year - 1, 12] : [year, month - 1];
      const last = addDays(iso(year, month, 1), -1);
      return { from: iso(previous[0]!, previous[1]!, 1), to: last };
    }
    case "last_7":
      return { from: addDays(today, -6), to: today };
    case "last_30":
      return { from: addDays(today, -29), to: today };
    case "custom":
      return {
        from: custom?.from ?? iso(year, month, 1),
        to: custom?.to ?? today,
      };
  }
}

/** A period the API accepts: both dates real, the start not after the end, at most 366 days. */
export function isValidPeriod(period: Period): boolean {
  const real = (date: string) =>
    /^\d{4}-\d{2}-\d{2}$/.test(date) && addDays(date, 0) === date;
  return (
    real(period.from) &&
    real(period.to) &&
    period.from <= period.to &&
    daysBetween(period.from, period.to) <= MAX_PERIOD_DAYS
  );
}

/** "2026-12-01" as "01/12/2026". */
export function formatDate(date: string): string {
  const [year, month, day] = date.split("-");
  return `${day}/${month}/${year}`;
}
