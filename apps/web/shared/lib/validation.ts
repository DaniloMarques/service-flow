import { z } from "zod";

import { m } from "@/shared/i18n";

// Field rules shared by the forms. Client validation is a convenience: the server decides (conventions.md section 6).

export const emailField = z
  .string()
  .trim()
  .min(1, m.validation.emailRequired)
  .max(254, m.validation.emailInvalid)
  .pipe(z.email(m.validation.emailInvalid));

/** BR-USR-07: at least 12 characters, no composition rules. Common and leaked passwords are refused by the server. */
export const newPasswordField = z
  .string()
  .min(1, m.validation.passwordRequired)
  .min(12, m.validation.passwordTooShort)
  .max(128, m.validation.passwordTooLong);

/** Text of 2 to 150 characters; the empty case says "required", not "too short" (one message per field). */
function nameLike(required: string) {
  return z
    .string()
    .trim()
    .min(1, required)
    .pipe(
      z
        .string()
        .min(2, m.validation.nameTooShort)
        .max(150, m.validation.nameTooLong),
    );
}

export const personNameField = nameLike(m.validation.nameRequired);
export const companyNameField = nameLike(m.validation.companyRequired);
