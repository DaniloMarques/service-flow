import { z } from "zod";

import { m } from "@/shared/i18n";
import { newPasswordField, personNameField } from "@/shared/lib/validation";

/** A new account chooses a name and a password that follows the policy (BR-USR-07). */
export const newAccountSchema = z.object({
  name: personNameField,
  password: newPasswordField,
});

/** An existing account proves itself with the password it already has: the policy is not applied to it. */
export const existingAccountSchema = z.object({
  password: z.string().min(1, m.validation.passwordRequired).max(1024),
});

export type NewAccountValues = z.infer<typeof newAccountSchema>;
export type ExistingAccountValues = z.infer<typeof existingAccountSchema>;
