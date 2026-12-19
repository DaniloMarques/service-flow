import { z } from "zod";

import { m } from "@/shared/i18n";
import { newPasswordField, personNameField } from "@/shared/lib/validation";

export const changePasswordSchema = z.object({
  current_password: z
    .string()
    .min(1, m.validation.currentPasswordRequired)
    .max(1024),
  password: newPasswordField,
});

export const profileSchema = z.object({ name: personNameField });

export type ChangePasswordValues = z.infer<typeof changePasswordSchema>;
export type ProfileValues = z.infer<typeof profileSchema>;
