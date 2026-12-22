"use client";

import * as React from "react";
import { zodResolver } from "@hookform/resolvers/zod";
import { useMutation, useQueryClient } from "@tanstack/react-query";
import { useForm } from "react-hook-form";

import { ApiError } from "@/shared/api-client";
import { m } from "@/shared/i18n";
import { FormDialog, FormFeedback, useFormFeedback } from "@/shared/patterns";
import { Alert } from "@/shared/ui/alert";
import { FormField } from "@/shared/ui/form-field";
import { Input } from "@/shared/ui/input";
import { Select } from "@/shared/ui/select";
import { Textarea } from "@/shared/ui/textarea";
import { useToast } from "@/shared/ui/toast";

import {
  createService,
  updateService,
  type Service,
  type ServiceCategory,
} from "./api";
import {
  priceToApi,
  priceToField,
  serviceSchema,
  type ServiceValues,
} from "./schemas";

function valuesOf(service: Service | null, categoryId: string): ServiceValues {
  return {
    category_id: service?.category.id ?? categoryId,
    name: service?.name ?? "",
    description: service?.description ?? "",
    estimated_duration_minutes: String(
      service?.estimated_duration_minutes ?? 60,
    ),
    reference_price: priceToField(service?.reference_price),
    instructions: service?.instructions ?? "",
  };
}

/**
 * Add or edit a service (US-SVC-02, DLG of SCR-17). The price field exists only for `finance.view` (BR-SVC-07). Duration and price are
 * suggestions the order copies (BR-SVC-05): the dialog says so and changes no order.
 */
export function ServiceDialog({
  service,
  categories,
  defaultCategoryId,
  canSeePrice,
  open,
  onOpenChange,
}: {
  /** The service being edited, or null to add one */
  service: Service | null;
  /** The categories a service may be put in: not archived (inactive ones included) */
  categories: readonly ServiceCategory[];
  defaultCategoryId: string;
  canSeePrice: boolean;
  open: boolean;
  onOpenChange: (open: boolean) => void;
}) {
  const toast = useToast();
  const queryClient = useQueryClient();
  const form = useForm<ServiceValues>({
    resolver: zodResolver(serviceSchema),
    defaultValues: valuesOf(service, defaultCategoryId),
    mode: "onBlur",
    reValidateMode: "onChange",
  });
  const feedback = useFormFeedback(form, {
    category_id: m.catalog.category,
    name: m.catalog.name,
    description: m.catalog.description,
    estimated_duration_minutes: m.catalog.duration,
    reference_price: m.catalog.price,
    instructions: m.catalog.instructions,
  });
  const mutation = useMutation({
    mutationFn: (values: ServiceValues) => {
      const text = (value: string) => (value === "" ? null : value);
      const body = {
        category_id: values.category_id,
        name: values.name,
        description: text(values.description),
        estimated_duration_minutes: Number(values.estimated_duration_minutes),
        instructions: text(values.instructions),
        ...(canSeePrice
          ? { reference_price: priceToApi(values.reference_price) }
          : {}),
      };
      return service ? updateService(service.id, body) : createService(body);
    },
  });

  React.useEffect(() => {
    if (open) {
      form.reset(valuesOf(service, defaultCategoryId));
      feedback.setProblem(null);
    }
    // eslint-disable-next-line react-hooks/exhaustive-deps -- reset only when the dialog opens or the service changes
  }, [open, service]);

  const onSubmit = form.handleSubmit(async (values) => {
    feedback.setProblem(null);
    try {
      await mutation.mutateAsync(values);
      await queryClient.invalidateQueries({ queryKey: ["catalog"] });
      toast.show(m.catalog.saved);
      onOpenChange(false);
    } catch (error) {
      const code = error instanceof ApiError ? error.code : null;
      if (code === "service_name_taken") {
        form.setError("name", {
          type: "server",
          message: m.catalog.serviceNameTaken,
        });
        feedback.requestFocus();
      } else if (code === "service_archived") {
        feedback.setProblem({
          kind: "custom",
          title: m.catalog.serviceArchivedConflict,
        });
        feedback.requestFocus();
      } else if (code === "service_category_archived") {
        feedback.setProblem({
          kind: "custom",
          title: m.catalog.categoryArchivedConflict,
        });
        feedback.requestFocus();
      } else {
        feedback.applyApiError(error);
      }
    }
  }, feedback.requestFocus);

  const noCategory = categories.length === 0;

  return (
    <FormDialog
      open={open}
      onOpenChange={onOpenChange}
      title={service ? m.catalog.dialogEdit : m.catalog.dialogNew}
      submitting={mutation.isPending}
      dirty={form.formState.isDirty}
      onSubmit={onSubmit}
    >
      <FormFeedback feedback={feedback} showRequiredNote={false} />
      {noCategory ? <Alert tone="info">{m.catalog.noCategoryYet}</Alert> : null}
      <FormField
        label={m.catalog.category}
        error={form.formState.errors.category_id?.message}
      >
        {(control) => (
          <Select {...control} {...form.register("category_id")}>
            <option value="">{m.catalog.categoryChoose}</option>
            {categories.map((category) => (
              <option key={category.id} value={category.id}>
                {category.name}
              </option>
            ))}
          </Select>
        )}
      </FormField>
      <FormField
        label={m.catalog.name}
        error={form.formState.errors.name?.message}
      >
        {(control) => (
          <Input autoComplete="off" {...control} {...form.register("name")} />
        )}
      </FormField>
      <FormField
        label={m.catalog.description}
        optional
        error={form.formState.errors.description?.message}
      >
        {(control) => (
          <Textarea {...control} {...form.register("description")} />
        )}
      </FormField>
      <div className="grid grid-cols-1 gap-3 sm:grid-cols-2">
        <FormField
          label={m.catalog.duration}
          hint={m.catalog.durationHint}
          error={form.formState.errors.estimated_duration_minutes?.message}
        >
          {(control) => (
            <Input
              inputMode="numeric"
              autoComplete="off"
              {...control}
              {...form.register("estimated_duration_minutes")}
            />
          )}
        </FormField>
        {canSeePrice ? (
          <FormField
            label={m.catalog.price}
            optional
            hint={m.catalog.priceHint}
            error={form.formState.errors.reference_price?.message}
          >
            {(control) => (
              <Input
                inputMode="decimal"
                autoComplete="off"
                {...control}
                {...form.register("reference_price")}
              />
            )}
          </FormField>
        ) : null}
      </div>
      <FormField
        label={m.catalog.instructions}
        optional
        error={form.formState.errors.instructions?.message}
      >
        {(control) => (
          <Textarea {...control} {...form.register("instructions")} />
        )}
      </FormField>
    </FormDialog>
  );
}
