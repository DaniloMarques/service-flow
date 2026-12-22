import { z } from "zod";

import { m } from "@/shared/i18n";

/** Up to ten digits and two decimals, comma or point (BR-SVC-02); empty means no price. */
export const PRICE_PATTERN = /^\d{1,10}([.,]\d{1,2})?$/;

/** "180,5" and "180.50" go to the API as "180.5" and "180.50": a point, never a comma. */
export function priceToApi(value: string): string | null {
  const text = value.trim();
  return text === "" ? null : text.replace(",", ".");
}

/** The price of the API ("180.00") as the field shows it ("180,00"). */
export function priceToField(value: string | null | undefined): string {
  return value ? value.replace(".", ",") : "";
}

export const categorySchema = z.object({
  name: z
    .string()
    .trim()
    .min(1, m.catalog.nameRequired)
    .max(100, m.catalog.nameTooLong(100)),
  sort_order: z
    .string()
    .trim()
    .refine(
      (value) =>
        value === "" || (/^\d{1,6}$/.test(value) && Number(value) <= 100000),
      m.catalog.orderRange,
    ),
  is_active: z.boolean(),
});
export type CategoryValues = z.infer<typeof categorySchema>;

export const serviceSchema = z.object({
  category_id: z.string().min(1, m.catalog.categoryChoose),
  name: z
    .string()
    .trim()
    .min(1, m.catalog.nameRequired)
    .max(150, m.catalog.nameTooLong(150)),
  description: z.string().trim().max(2000, m.catalog.descriptionTooLong),
  estimated_duration_minutes: z
    .string()
    .trim()
    .refine(
      (value) =>
        /^\d{1,4}$/.test(value) && Number(value) >= 5 && Number(value) <= 1440,
      m.catalog.durationRange,
    ),
  reference_price: z
    .string()
    .trim()
    .refine(
      (value) => value === "" || PRICE_PATTERN.test(value),
      m.catalog.priceInvalid,
    ),
  instructions: z.string().trim().max(5000, m.catalog.instructionsTooLong),
});
export type ServiceValues = z.infer<typeof serviceSchema>;
