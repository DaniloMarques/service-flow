"use client";

import type {
  FieldErrors,
  FieldValues,
  Path,
  UseFormRegister,
} from "react-hook-form";

import { m } from "@/shared/i18n";
import { FormField } from "@/shared/ui/form-field";
import { Input } from "@/shared/ui/input";
import { Select } from "@/shared/ui/select";
import { Textarea } from "@/shared/ui/textarea";

import { STATES } from "./schemas";

/** The error message of a field that may be nested ("address.street"). */
function messageAt(errors: FieldErrors, path: string): string | undefined {
  let node: unknown = errors;
  for (const part of path.split(".")) {
    node = (node as Record<string, unknown> | undefined)?.[part];
  }
  const message = (node as { message?: unknown } | undefined)?.message;
  return typeof message === "string" ? message : undefined;
}

/**
 * The address fields of SCR-16 and of the address dialog (BR-CUS-08): CEP, logradouro, número, complemento, bairro, cidade, UF,
 * país and the access notes. No lookup of the CEP: the wireframe has none and the product calls no external service.
 * `prefix` is "address." in the customer form and "" in the dialog.
 */
export function AddressFields<T extends FieldValues>({
  register,
  errors,
  prefix = "",
}: {
  register: UseFormRegister<T>;
  errors: FieldErrors;
  prefix?: string;
}) {
  const name = (field: string) => `${prefix}${field}` as Path<T>;
  const error = (field: string) => messageAt(errors, `${prefix}${field}`);

  return (
    <div className="grid grid-cols-1 gap-4 md:grid-cols-6">
      <div className="md:col-span-2">
        <FormField label={m.customers.postalCode} error={error("postal_code")}>
          {(control) => (
            <Input
              inputMode="numeric"
              autoComplete="postal-code"
              maxLength={9}
              {...control}
              {...register(name("postal_code"))}
            />
          )}
        </FormField>
      </div>
      <div className="md:col-span-4">
        <FormField label={m.customers.street} error={error("street")}>
          {(control) => (
            <Input
              autoComplete="address-line1"
              {...control}
              {...register(name("street"))}
            />
          )}
        </FormField>
      </div>
      <div className="md:col-span-2">
        <FormField label={m.customers.number} optional error={error("number")}>
          {(control) => <Input {...control} {...register(name("number"))} />}
        </FormField>
      </div>
      <div className="md:col-span-4">
        <FormField
          label={m.customers.complement}
          optional
          error={error("complement")}
        >
          {(control) => (
            <Input
              autoComplete="address-line2"
              {...control}
              {...register(name("complement"))}
            />
          )}
        </FormField>
      </div>
      <div className="md:col-span-2">
        <FormField
          label={m.customers.district}
          optional
          error={error("district")}
        >
          {(control) => <Input {...control} {...register(name("district"))} />}
        </FormField>
      </div>
      <div className="md:col-span-2">
        <FormField label={m.customers.city} error={error("city")}>
          {(control) => (
            <Input
              autoComplete="address-level2"
              {...control}
              {...register(name("city"))}
            />
          )}
        </FormField>
      </div>
      <div className="md:col-span-1">
        <FormField label={m.customers.state} error={error("state")}>
          {(control) => (
            <Select {...control} {...register(name("state"))}>
              <option value="">{m.customers.stateChoose}</option>
              {STATES.map((state) => (
                <option key={state} value={state}>
                  {state}
                </option>
              ))}
            </Select>
          )}
        </FormField>
      </div>
      <div className="md:col-span-1">
        <FormField label={m.customers.country} error={error("country")}>
          {(control) => (
            <Input
              maxLength={2}
              autoComplete="country"
              {...control}
              {...register(name("country"))}
            />
          )}
        </FormField>
      </div>
      <div className="md:col-span-6">
        <FormField
          label={m.customers.addressAccess}
          optional
          error={error("access_notes")}
        >
          {(control) => (
            <Textarea {...control} {...register(name("access_notes"))} />
          )}
        </FormField>
      </div>
    </div>
  );
}
