import { z } from "zod";

import { m } from "@/shared/i18n";
import { emailField } from "@/shared/lib/validation";

import { documentProblem } from "./document";

export const STATES = [
  "AC", "AL", "AP", "AM", "BA", "CE", "DF", "ES", "GO", "MA", "MT", "MS", "MG", "PA",
  "PB", "PR", "PE", "PI", "RJ", "RN", "RS", "RO", "RR", "SC", "SP", "SE", "TO",
] as const; // prettier-ignore

/** 8 to 15 digits with the usual separators, as the server reads a phone (BR-CUS-06). */
export function phoneLooksValid(value: string): boolean {
  if (!/^\+?[\d\s().-]+$/.test(value.trim())) return false;
  const digits = value.replace(/\D/g, "").length;
  return digits >= 8 && digits <= 15;
}

const optionalEmail = z
  .string()
  .trim()
  .max(254, m.validation.emailInvalid)
  .refine(
    (value) => value === "" || emailField.safeParse(value).success,
    m.validation.emailInvalid,
  );

const optionalPhone = z
  .string()
  .trim()
  .max(25, m.customers.phoneInvalid)
  .refine(
    (value) => value === "" || phoneLooksValid(value),
    m.customers.phoneInvalid,
  );

export const POSTAL_CODE = /^\d{5}-?\d{3}$/;

/** The address fields of the creation form and of the address dialog (BR-CUS-08). */
const addressShape = {
  postal_code: z.string().trim(),
  street: z.string().trim().max(200),
  number: z.string().trim().max(20),
  complement: z.string().trim().max(100),
  district: z.string().trim().max(100),
  city: z.string().trim().max(100),
  state: z.string().trim(),
  country: z.string().trim().toUpperCase(),
  access_notes: z.string().trim().max(1000),
};

function addressRules(
  value: z.infer<z.ZodObject<typeof addressShape>>,
  ctx: z.RefinementCtx,
  prefix: (string | number)[],
) {
  if (!POSTAL_CODE.test(value.postal_code))
    ctx.addIssue({
      code: "custom",
      path: [...prefix, "postal_code"],
      message: m.customers.postalCodeInvalid,
    });
  if (value.street === "")
    ctx.addIssue({
      code: "custom",
      path: [...prefix, "street"],
      message: m.customers.streetRequired,
    });
  if (value.city === "")
    ctx.addIssue({
      code: "custom",
      path: [...prefix, "city"],
      message: m.customers.cityRequired,
    });
  if (!(STATES as readonly string[]).includes(value.state))
    ctx.addIssue({
      code: "custom",
      path: [...prefix, "state"],
      message: m.customers.stateInvalid,
    });
  if (!/^[A-Z]{2}$/.test(value.country))
    ctx.addIssue({
      code: "custom",
      path: [...prefix, "country"],
      message: m.customers.stateInvalid,
    });
}

/** True when the person typed anything in the optional address of the form. */
export function addressTouched(
  address: z.infer<z.ZodObject<typeof addressShape>>,
): boolean {
  return (
    Object.entries(address).some(
      ([key, value]) => key !== "country" && String(value).trim() !== "",
    ) || false
  );
}

export const customerSchema = z
  .object({
    type: z.enum(["individual", "company"]),
    name: z.string().trim().max(200, m.customers.nameTooLong),
    trade_name: z.string().trim().max(200, m.customers.tradeNameTooLong),
    document: z.string().trim(),
    email: optionalEmail,
    phone: optionalPhone,
    internal_notes: z.string().max(5000, m.customers.notesTooLong),
    address: z.object(addressShape),
  })
  .superRefine((value, ctx) => {
    if (value.name === "")
      ctx.addIssue({
        code: "custom",
        path: ["name"],
        message:
          value.type === "company"
            ? m.customers.nameRequiredCompany
            : m.customers.nameRequiredPerson,
      });
    if (value.email === "" && value.phone === "")
      ctx.addIssue({
        code: "custom",
        path: ["email"],
        message: m.customers.contactRequired,
      });
    if (value.document !== "") {
      const problem = documentProblem(value.type, value.document);
      if (problem === "document_invalid")
        ctx.addIssue({
          code: "custom",
          path: ["document"],
          message: m.customers.documentInvalid,
        });
      if (problem === "document_type_mismatch")
        ctx.addIssue({
          code: "custom",
          path: ["document"],
          message:
            value.type === "company"
              ? m.customers.documentMismatchCompany
              : m.customers.documentMismatchPerson,
        });
    }
    if (addressTouched(value.address))
      addressRules(value.address, ctx, ["address"]);
  });

export type CustomerValues = z.infer<typeof customerSchema>;

export const contactSchema = z
  .object({
    name: z.string().trim().min(1, m.validation.nameRequired).max(150),
    role_title: z.string().trim().max(100),
    email: optionalEmail,
    phone: optionalPhone,
    is_primary: z.boolean(),
  })
  .superRefine((value, ctx) => {
    if (value.email === "" && value.phone === "")
      ctx.addIssue({
        code: "custom",
        path: ["email"],
        message: m.customers.contactRequired,
      });
  });
export type ContactValues = z.infer<typeof contactSchema>;

export const addressSchema = z
  .object({
    label: z.string().trim().min(1, m.customers.labelRequired).max(60),
    ...addressShape,
    is_primary: z.boolean(),
  })
  .superRefine((value, ctx) => addressRules(value, ctx, []));
export type AddressValues = z.infer<typeof addressSchema>;

export const assetSchema = z.object({
  asset_type: z.string().trim().min(1, m.customers.assetTypeRequired).max(100),
  brand: z.string().trim().max(100),
  model: z.string().trim().max(100),
  serial_number: z.string().trim().max(100),
  notes: z.string().trim().max(2000),
  installed_on: z
    .string()
    .trim()
    .refine(
      (value) => value === "" || /^\d{4}-\d{2}-\d{2}$/.test(value),
      m.customers.dateInvalid,
    ),
  installation_address_id: z.string(),
});
export type AssetValues = z.infer<typeof assetSchema>;
