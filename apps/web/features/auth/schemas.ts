import { z } from "zod";

import { m } from "@/shared/i18n";
import {
  companyNameField,
  emailField,
  newPasswordField,
  personNameField,
} from "@/shared/lib/validation";

export const loginSchema = z.object({
  email: emailField,
  password: z.string().min(1, m.validation.passwordRequired).max(1024),
  remember: z.boolean(),
});

export const signupSchema = z.object({
  company_name: companyNameField,
  name: personNameField,
  email: emailField,
  password: newPasswordField,
});

export const forgotPasswordSchema = z.object({ email: emailField });

export const resetPasswordSchema = z
  .object({
    password: newPasswordField,
    confirm: z.string().min(1, m.validation.passwordRequired),
  })
  .refine((value) => value.password === value.confirm, {
    path: ["confirm"],
    message: m.validation.passwordMismatch,
  });

export type LoginValues = z.infer<typeof loginSchema>;
export type SignupValues = z.infer<typeof signupSchema>;
export type ForgotPasswordValues = z.infer<typeof forgotPasswordSchema>;
export type ResetPasswordValues = z.infer<typeof resetPasswordSchema>;
