import { z } from "zod";

import { m } from "@/shared/i18n";

/** 8 to 15 digits with the usual separators, as the server reads a phone (BR-CUS-06, BR-TEC-02). */
export function phoneLooksValid(value: string): boolean {
  if (!/^\+?[\d\s().-]+$/.test(value.trim())) return false;
  const digits = value.replace(/\D/g, "").length;
  return digits >= 8 && digits <= 15;
}

export const MAX_SPECIALTIES = 20;
export const MAX_SPECIALTY_LENGTH = 60;

const phone = z
  .string()
  .trim()
  .max(25, m.workforce.phoneInvalid)
  .refine(
    (value) => value === "" || phoneLooksValid(value),
    m.workforce.phoneInvalid,
  );

/** The specialties: a plain list of up to 20 names of up to 60 characters, not repeated whatever the case (BR-TEC-02). */
const specialties = z
  .array(z.string().trim().min(1).max(MAX_SPECIALTY_LENGTH))
  .max(MAX_SPECIALTIES, m.workforce.specialtyLimit)
  .refine(
    (list) =>
      new Set(list.map((name) => name.toLowerCase())).size === list.length,
    m.workforce.specialtyDuplicate,
  );

export const createSchema = z.object({
  user_id: z.string().min(1, m.workforce.userRequired),
  phone,
  specialties,
});
export type CreateValues = z.infer<typeof createSchema>;

export const editSchema = z.object({ phone, specialties });
export type EditValues = z.infer<typeof editSchema>;

/** Why a typed specialty cannot be added, or null when it can. */
export function specialtyProblem(
  name: string,
  current: readonly string[],
): string | null {
  const text = name.trim();
  if (text.length > MAX_SPECIALTY_LENGTH) return m.workforce.specialtyTooLong;
  if (current.some((item) => item.toLowerCase() === text.toLowerCase()))
    return m.workforce.specialtyDuplicate;
  if (current.length >= MAX_SPECIALTIES) return m.workforce.specialtyLimit;
  return null;
}
