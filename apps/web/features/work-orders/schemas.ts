import { z } from "zod";

import { m } from "@/shared/i18n";

import { PRIORITIES } from "./api";
import { zonedToInstant } from "./zoned";

export const DESCRIPTION_MIN = 10;
export const DESCRIPTION_MAX = 5000;
export const DURATION_MIN = 5;
export const DURATION_MAX = 1440;

/**
 * The fields of SCR-11, as strings the way an input holds them (the names are the ones of the API, so a 422 lands on its field). The
 * deadline is a date and a time in the timezone of the company; `due_at` is only the place where the error of the server about
 * the instant is shown. The checks are the ones of the contract (BR-WO-01, BR-WO-16, BR-SVC-05): the server repeats them.
 */
export const orderSchema = z
  .object({
    customer_id: z.string(),
    address_id: z.string(),
    contact_id: z.string(),
    asset_id: z.string(),
    service_id: z.string(),
    description: z.string().trim(),
    priority: z.enum(PRIORITIES),
    due_date: z.string().trim(),
    due_time: z.string().trim(),
    due_at: z.string(),
    estimated_duration_minutes: z.string().trim(),
  })
  .superRefine((value, ctx) => {
    if (value.customer_id === "")
      ctx.addIssue({
        code: "custom",
        path: ["customer_id"],
        message: m.workOrders.customerRequired,
      });
    if (value.address_id === "")
      ctx.addIssue({
        code: "custom",
        path: ["address_id"],
        message: m.workOrders.addressRequired,
      });
    if (value.service_id === "")
      ctx.addIssue({
        code: "custom",
        path: ["service_id"],
        message: m.workOrders.serviceRequired,
      });

    if (value.description.length < DESCRIPTION_MIN)
      ctx.addIssue({
        code: "custom",
        path: ["description"],
        message: m.workOrders.descriptionShort,
      });
    if (value.description.length > DESCRIPTION_MAX)
      ctx.addIssue({
        code: "custom",
        path: ["description"],
        message: m.workOrders.descriptionLong,
      });

    if (value.estimated_duration_minutes !== "") {
      const minutes = Number(value.estimated_duration_minutes);
      if (
        !/^\d+$/.test(value.estimated_duration_minutes) ||
        minutes < DURATION_MIN ||
        minutes > DURATION_MAX
      )
        ctx.addIssue({
          code: "custom",
          path: ["estimated_duration_minutes"],
          message: m.workOrders.durationInvalid,
        });
    }

    const hasDate = value.due_date !== "";
    const hasTime = value.due_time !== "";
    if (hasDate !== hasTime)
      ctx.addIssue({
        code: "custom",
        path: [hasDate ? "due_time" : "due_date"],
        message: m.workOrders.dueBoth,
      });
  });

export type OrderValues = z.infer<typeof orderSchema>;

/** The deadline of the form as the API takes it: the UTC instant, `null` for none; `undefined` when the date or the time is not a real one. */
export function dueInstant(
  values: Pick<OrderValues, "due_date" | "due_time">,
  timeZone: string,
): string | null | undefined {
  if (values.due_date === "" && values.due_time === "") return null;
  return (
    zonedToInstant(values.due_date, values.due_time, timeZone) ?? undefined
  );
}
