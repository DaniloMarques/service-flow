"use client";

import * as React from "react";

import { formatDateTime, type DateTimeStyle } from "@/shared/lib/format";
import { useSession } from "@/shared/session";

/**
 * An instant in the timezone of the company of the session. The `<time>`
 * element keeps the exact instant for assistive technology and for copy; `timeZone` overrides the session for the
 * screens that show another zone on purpose.
 */
export function DateTime({
  value,
  style = "table",
  timeZone,
  className,
}: {
  value: string | null | undefined;
  style?: DateTimeStyle;
  timeZone?: string;
  className?: string;
}) {
  const { me } = useSession();
  if (!value) return <span className={className}>-</span>;

  return (
    <time dateTime={value} className={className}>
      {formatDateTime(value, timeZone ?? me.company.timezone, style)}
    </time>
  );
}
