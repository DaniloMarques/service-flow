"use client";

import * as React from "react";
import { zodResolver } from "@hookform/resolvers/zod";
import { useMutation, useQueryClient } from "@tanstack/react-query";
import { useForm } from "react-hook-form";

import { ApiError } from "@/shared/api-client";
import { m } from "@/shared/i18n";
import { FormDialog, FormFeedback, useFormFeedback } from "@/shared/patterns";
import { FormField } from "@/shared/ui/form-field";
import { Input } from "@/shared/ui/input";
import { useToast } from "@/shared/ui/toast";

import { saveContact, type CustomerContact } from "./api";
import { contactSchema, type ContactValues } from "./schemas";

function valuesOf(
  contact: CustomerContact | null,
  first: boolean,
): ContactValues {
  return {
    name: contact?.name ?? "",
    role_title: contact?.role_title ?? "",
    email: contact?.email ?? "",
    phone: contact?.phone ?? "",
    is_primary: contact?.is_primary ?? first,
  };
}

/**
 * Add or edit a contact (US-CUS-05, BR-CUS-07). The first contact of a customer is the primary one and the primary contact cannot
 * be unmarked here: to change who is primary, mark another one (the API says `primary_required` otherwise).
 */
export function ContactDialog({
  customerId,
  contact,
  first,
  open,
  onOpenChange,
}: {
  customerId: string;
  /** The contact being edited, or null to add one */
  contact: CustomerContact | null;
  /** The customer has no contact yet: this one will be the primary */
  first: boolean;
  open: boolean;
  onOpenChange: (open: boolean) => void;
}) {
  const toast = useToast();
  const queryClient = useQueryClient();
  const form = useForm<ContactValues>({
    resolver: zodResolver(contactSchema),
    defaultValues: valuesOf(contact, first),
    mode: "onBlur",
    reValidateMode: "onChange",
  });
  const feedback = useFormFeedback(form, {
    name: m.customers.contactName,
    role_title: m.customers.contactRole,
    email: m.customers.email,
    phone: m.customers.phone,
    is_primary: m.customers.contactPrimary,
  });
  const mutation = useMutation({
    mutationFn: (values: ContactValues) =>
      saveContact(customerId, contact?.id ?? null, {
        name: values.name,
        role_title: values.role_title === "" ? null : values.role_title,
        email: values.email === "" ? null : values.email,
        phone: values.phone === "" ? null : values.phone,
        // Unmarking the primary one is refused by the API: only a change to "primary" is sent
        ...(values.is_primary && !contact?.is_primary
          ? { is_primary: true }
          : {}),
      }),
  });

  React.useEffect(() => {
    if (open) {
      form.reset(valuesOf(contact, first));
      feedback.setProblem(null);
    }
    // eslint-disable-next-line react-hooks/exhaustive-deps -- reset only when the dialog opens or the contact changes
  }, [open, contact, first]);

  const onSubmit = form.handleSubmit(async (values) => {
    feedback.setProblem(null);
    try {
      await mutation.mutateAsync(values);
      await queryClient.invalidateQueries({
        queryKey: ["customer", customerId],
      });
      toast.show(m.customers.contactSaved);
      onOpenChange(false);
    } catch (error) {
      if (error instanceof ApiError && error.code === "customer_archived") {
        feedback.setProblem({
          kind: "custom",
          title: m.customers.archivedConflict,
        });
        feedback.requestFocus();
      } else {
        feedback.applyApiError(error);
      }
    }
  }, feedback.requestFocus);

  const locked = first || contact?.is_primary === true;

  return (
    <FormDialog
      open={open}
      onOpenChange={onOpenChange}
      title={contact ? m.customers.editContact : m.customers.addContact}
      description={m.customers.contactReach}
      submitting={mutation.isPending}
      dirty={form.formState.isDirty}
      onSubmit={onSubmit}
    >
      <FormFeedback feedback={feedback} showRequiredNote={false} />
      <FormField
        label={m.customers.contactName}
        error={form.formState.errors.name?.message}
      >
        {(control) => (
          <Input autoComplete="off" {...control} {...form.register("name")} />
        )}
      </FormField>
      <FormField
        label={m.customers.contactRole}
        optional
        error={form.formState.errors.role_title?.message}
      >
        {(control) => <Input {...control} {...form.register("role_title")} />}
      </FormField>
      <FormField
        label={m.customers.email}
        optional
        error={form.formState.errors.email?.message}
      >
        {(control) => (
          <Input
            type="email"
            inputMode="email"
            autoComplete="off"
            autoCapitalize="none"
            spellCheck={false}
            {...control}
            {...form.register("email")}
          />
        )}
      </FormField>
      <FormField
        label={m.customers.phone}
        optional
        error={form.formState.errors.phone?.message}
      >
        {(control) => (
          <Input
            type="tel"
            inputMode="tel"
            autoComplete="off"
            {...control}
            {...form.register("phone")}
          />
        )}
      </FormField>
      <label className="flex items-center gap-2 type-body-md max-md:min-h-11">
        <input
          type="checkbox"
          className="size-4"
          disabled={locked}
          {...form.register("is_primary")}
        />
        {m.customers.contactPrimary}
      </label>
    </FormDialog>
  );
}
