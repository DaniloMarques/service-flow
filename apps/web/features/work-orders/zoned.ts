// Date and time as the person types them (the timezone of the company) and the instant the API keeps (UTC, conventions.md 3.1).
// Pure functions with the timezone as an argument: no state, nothing read from the clock.

type Parts = {
  year: number;
  month: number;
  day: number;
  hour: number;
  minute: number;
};

function partsOf(date: Date, timeZone: string): Parts {
  const found = Object.fromEntries(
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
      .map((part) => [part.type, Number(part.value)]),
  );
  return {
    year: found.year as number,
    month: found.month as number,
    day: found.day as number,
    hour: found.hour as number,
    minute: found.minute as number,
  };
}

/** The offset of the timezone at an instant, in milliseconds (east of UTC is positive). */
function offsetAt(instant: number, timeZone: string): number {
  const at = partsOf(new Date(instant), timeZone);
  const asUtc = Date.UTC(at.year, at.month - 1, at.day, at.hour, at.minute);
  return asUtc - Math.floor(instant / 60_000) * 60_000;
}

/** "2026-12-16" and "18:00" in the timezone to the UTC instant `2026-12-16T21:00:00Z`; null when they are not a real date and time. */
export function zonedToInstant(
  date: string,
  time: string,
  timeZone: string,
): string | null {
  const day = /^(\d{4})-(\d{2})-(\d{2})$/.exec(date);
  const clock = /^(\d{2}):(\d{2})$/.exec(time);
  if (!day || !clock) return null;

  const [year, month, dayOfMonth] = [
    Number(day[1]),
    Number(day[2]),
    Number(day[3]),
  ];
  const [hour, minute] = [Number(clock[1]), Number(clock[2])];
  const wall = Date.UTC(year, month - 1, dayOfMonth, hour, minute);
  const check = new Date(wall);
  if (
    check.getUTCFullYear() !== year ||
    check.getUTCMonth() !== month - 1 ||
    check.getUTCDate() !== dayOfMonth ||
    hour > 23 ||
    minute > 59
  )
    return null;

  // The offset depends on the instant, which depends on the offset: two passes settle it, also across a change of the clock
  let instant = wall - offsetAt(wall, timeZone);
  instant = wall - offsetAt(instant, timeZone);
  return new Date(instant).toISOString().replace(/\.\d{3}Z$/, "Z");
}

/** The UTC instant to the date ("2026-12-16") and the time ("18:00") that the person sees in the timezone. */
export function instantToZoned(
  instant: string | null | undefined,
  timeZone: string,
): { date: string; time: string } {
  if (!instant) return { date: "", time: "" };
  const value = new Date(instant);
  if (Number.isNaN(value.getTime())) return { date: "", time: "" };

  const at = partsOf(value, timeZone);
  const two = (n: number) => String(n).padStart(2, "0");
  return {
    date: `${at.year}-${two(at.month)}-${two(at.day)}`,
    time: `${two(at.hour)}:${two(at.minute)}`,
  };
}

/** The day of the instant in the timezone, "2026-12-16": to tell "hoje" from "próximas". */
export function dayOf(instant: string, timeZone: string): string {
  return instantToZoned(instant, timeZone).date;
}

/** "3 dias", "2 horas", "15 min": how long ago an instant was, for "Atrasada há 3 dias". Less than a minute is "1 min". */
export function elapsedText(from: string, now: Date = new Date()): string {
  const minutes = Math.max(
    1,
    Math.floor((now.getTime() - new Date(from).getTime()) / 60_000),
  );
  if (minutes >= 2 * 24 * 60) return `${Math.floor(minutes / (24 * 60))} dias`;
  if (minutes >= 24 * 60) return "1 dia";
  if (minutes >= 2 * 60) return `${Math.floor(minutes / 60)} horas`;
  if (minutes >= 60) return "1 hora";
  return `${minutes} min`;
}

/** Whether an instant is more than a minute before `now` (the minute is the slack of the clock of the device against the server's). */
export function isPast(instant: string, now: Date = new Date()): boolean {
  return new Date(instant).getTime() < now.getTime() - 60_000;
}
