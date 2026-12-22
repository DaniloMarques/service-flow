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
import { Select } from "@/shared/ui/select";
import { Textarea } from "@/shared/ui/textarea";
import { useToast } from "@/shared/ui/toast";

import { saveAsset, type CustomerAddress, type CustomerAsset } from "./api";
import { assetSchema, type AssetValues } from "./schemas";

function valuesOf(asset: CustomerAsset | null): AssetValues {
  return {
    asset_type: asset?.asset_type ?? "",
    brand: asset?.brand ?? "",
    model: asset?.model ?? "",
    serial_number: asset?.serial_number ?? "",
    notes: asset?.notes ?? "",
    installed_on: asset?.installed_on ?? "",
    installation_address_id: asset?.installation_address_id ?? "",
  };
}

/**
 * Add or edit a piece of equipment (US-CUS-07, BR-CUS-10). The serial number is unique per customer (409 under the field) and the
 * installation address is chosen among the addresses of this customer, so the other-customer reference cannot be typed.
 */
export function AssetDialog({
  customerId,
  asset,
  addresses,
  open,
  onOpenChange,
}: {
  customerId: string;
  asset: CustomerAsset | null;
  addresses: readonly CustomerAddress[];
  open: boolean;
  onOpenChange: (open: boolean) => void;
}) {
  const toast = useToast();
  const queryClient = useQueryClient();
  const form = useForm<AssetValues>({
    resolver: zodResolver(assetSchema),
    defaultValues: valuesOf(asset),
    mode: "onBlur",
    reValidateMode: "onChange",
  });
  const feedback = useFormFeedback(form, {
    asset_type: m.customers.assetType,
    brand: m.customers.brand,
    model: m.customers.model,
    serial_number: m.customers.serialNumber,
    notes: m.customers.assetNotes,
    installed_on: m.customers.installedOnLabel,
    installation_address_id: m.customers.installationAddress,
  });
  const mutation = useMutation({
    mutationFn: (values: AssetValues) =>
      saveAsset(customerId, asset?.id ?? null, {
        asset_type: values.asset_type,
        brand: values.brand || null,
        model: values.model || null,
        serial_number: values.serial_number || null,
        notes: values.notes || null,
        installed_on: values.installed_on || null,
        installation_address_id: values.installation_address_id || null,
      }),
  });

  React.useEffect(() => {
    if (open) {
      form.reset(valuesOf(asset));
      feedback.setProblem(null);
    }
    // eslint-disable-next-line react-hooks/exhaustive-deps -- reset only when the dialog opens or the equipment changes
  }, [open, asset]);

  const onSubmit = form.handleSubmit(async (values) => {
    feedback.setProblem(null);
    try {
      await mutation.mutateAsync(values);
      await queryClient.invalidateQueries({
        queryKey: ["customer", customerId],
      });
      toast.show(m.customers.assetSaved);
      onOpenChange(false);
    } catch (error) {
      if (
        error instanceof ApiError &&
        error.code === "asset_serial_duplicate"
      ) {
        form.setError("serial_number", {
          type: "server",
          message: m.customers.serialDuplicate,
        });
        feedback.requestFocus();
      } else if (
        error instanceof ApiError &&
        error.code === "customer_archived"
      ) {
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
      title={asset ? m.customers.editAsset : m.customers.addAsset}
      submitting={mutation.isPending}
      dirty={form.formState.isDirty}
      onSubmit={onSubmit}
    >
      <FormFeedback feedback={feedback} />
      <FormField
        label={m.customers.assetType}
        hint={m.customers.assetTypeHint}
        error={form.formState.errors.asset_type?.message}
      >
        {(control) => <Input {...control} {...form.register("asset_type")} />}
      </FormField>
      <div className="grid grid-cols-1 gap-4 md:grid-cols-2">
        <FormField
          label={m.customers.brand}
          optional
          error={form.formState.errors.brand?.message}
        >
          {(control) => <Input {...control} {...form.register("brand")} />}
        </FormField>
        <FormField
          label={m.customers.model}
          optional
          error={form.formState.errors.model?.message}
        >
          {(control) => <Input {...control} {...form.register("model")} />}
        </FormField>
      </div>
      <div className="grid grid-cols-1 gap-4 md:grid-cols-2">
        <FormField
          label={m.customers.serialNumber}
          optional
          error={form.formState.errors.serial_number?.message}
        >
          {(control) => (
            <Input
              autoComplete="off"
              {...control}
              {...form.register("serial_number")}
            />
          )}
        </FormField>
        <FormField
          label={m.customers.installedOnLabel}
          optional
          error={form.formState.errors.installed_on?.message}
        >
          {(control) => (
            <Input
              type="date"
              {...control}
              {...form.register("installed_on")}
            />
          )}
        </FormField>
      </div>
      <FormField
        label={m.customers.installationAddress}
        optional
        error={form.formState.errors.installation_address_id?.message}
      >
        {(control) => (
          <Select {...control} {...form.register("installation_address_id")}>
            <option value="">{m.customers.noInstallationAddress}</option>
            {addresses.map((address) => (
              <option key={address.id} value={address.id}>
                {address.label}
              </option>
            ))}
          </Select>
        )}
      </FormField>
      <FormField
        label={m.customers.assetNotes}
        optional
        error={form.formState.errors.notes?.message}
      >
        {(control) => <Textarea {...control} {...form.register("notes")} />}
      </FormField>
    </FormDialog>
  );
}
