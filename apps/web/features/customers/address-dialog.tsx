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

import { AddressFields } from "./address-fields";
import { saveAddress, type CustomerAddress } from "./api";
import { addressSchema, type AddressValues } from "./schemas";

function valuesOf(
  address: CustomerAddress | null,
  first: boolean,
): AddressValues {
  return {
    label: address?.label ?? "",
    postal_code: address?.postal_code ?? "",
    street: address?.street ?? "",
    number: address?.number ?? "",
    complement: address?.complement ?? "",
    district: address?.district ?? "",
    city: address?.city ?? "",
    state: address?.state ?? "",
    country: address?.country ?? "BR",
    access_notes: address?.access_notes ?? "",
    is_primary: address?.is_primary ?? first,
  };
}

/** Add or edit an address (US-CUS-06, BR-CUS-08). Marking it primary unmarks the other one (done by the API in one transaction). */
export function AddressDialog({
  customerId,
  address,
  first,
  open,
  onOpenChange,
}: {
  customerId: string;
  address: CustomerAddress | null;
  /** The customer has no address yet: it starts marked as the primary one */
  first: boolean;
  open: boolean;
  onOpenChange: (open: boolean) => void;
}) {
  const toast = useToast();
  const queryClient = useQueryClient();
  const form = useForm<AddressValues>({
    resolver: zodResolver(addressSchema),
    defaultValues: valuesOf(address, first),
    mode: "onBlur",
    reValidateMode: "onChange",
  });
  const feedback = useFormFeedback(form, {
    label: m.customers.addressLabel,
    postal_code: m.customers.postalCode,
    street: m.customers.street,
    number: m.customers.number,
    complement: m.customers.complement,
    district: m.customers.district,
    city: m.customers.city,
    state: m.customers.state,
    country: m.customers.country,
    access_notes: m.customers.addressAccess,
  });
  const mutation = useMutation({
    mutationFn: (values: AddressValues) =>
      saveAddress(customerId, address?.id ?? null, {
        label: values.label,
        postal_code: values.postal_code,
        street: values.street,
        number: values.number || null,
        complement: values.complement || null,
        district: values.district || null,
        city: values.city,
        state: values.state,
        country: values.country,
        access_notes: values.access_notes || null,
        is_primary: values.is_primary,
      }),
  });

  React.useEffect(() => {
    if (open) {
      form.reset(valuesOf(address, first));
      feedback.setProblem(null);
    }
    // eslint-disable-next-line react-hooks/exhaustive-deps -- reset only when the dialog opens or the address changes
  }, [open, address, first]);

  const onSubmit = form.handleSubmit(async (values) => {
    feedback.setProblem(null);
    try {
      await mutation.mutateAsync(values);
      await queryClient.invalidateQueries({
        queryKey: ["customer", customerId],
      });
      void queryClient.invalidateQueries({ queryKey: ["customers"] });
      toast.show(m.customers.addressSaved);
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

  return (
    <FormDialog
      open={open}
      onOpenChange={onOpenChange}
      title={address ? m.customers.editAddress : m.customers.addAddress}
      submitting={mutation.isPending}
      dirty={form.formState.isDirty}
      onSubmit={onSubmit}
    >
      <FormFeedback feedback={feedback} />
      <FormField
        label={m.customers.addressLabel}
        hint={m.customers.addressLabelHint}
        error={form.formState.errors.label?.message}
      >
        {(control) => <Input {...control} {...form.register("label")} />}
      </FormField>
      <AddressFields register={form.register} errors={form.formState.errors} />
      <label className="flex items-center gap-2 type-body-md max-md:min-h-11">
        <input
          type="checkbox"
          className="size-4"
          {...form.register("is_primary")}
        />
        {m.customers.addressPrimary}
      </label>
    </FormDialog>
  );
}
