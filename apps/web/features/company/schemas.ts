import { z } from "zod";

import { m } from "@/shared/i18n";
import { companyNameField } from "@/shared/lib/validation";

export const companySchema = z.object({
  name: companyNameField,
  phone: z.string().trim().max(30, m.company.phoneTooLong),
  address: z.string().trim().max(500, m.company.addressTooLong),
  locale: z.enum(["pt-BR", "en"]),
  currency_code: z.string().regex(/^[A-Z]{3}$/),
  timezone: z.string().min(1),
});

export type CompanyValues = z.infer<typeof companySchema>;
