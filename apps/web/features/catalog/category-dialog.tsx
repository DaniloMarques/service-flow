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

import { createCategory, updateCategory, type ServiceCategory } from "./api";
import { categorySchema, type CategoryValues } from "./schemas";

function valuesOf(category: ServiceCategory | null): CategoryValues {
  return {
    name: category?.name ?? "",
    sort_order: category ? String(category.sort_order) : "",
    is_active: category?.is_active ?? true,
  };
}

/** Add or edit a category (US-SVC-01, BR-SVC-01): the name is unique among the categories that are not archived, whatever the case. */
export function CategoryDialog({
  category,
  open,
  onOpenChange,
}: {
  /** The category being edited, or null to add one */
  category: ServiceCategory | null;
  open: boolean;
  onOpenChange: (open: boolean) => void;
}) {
  const toast = useToast();
  const queryClient = useQueryClient();
  const form = useForm<CategoryValues>({
    resolver: zodResolver(categorySchema),
    defaultValues: valuesOf(category),
    mode: "onBlur",
    reValidateMode: "onChange",
  });
  const feedback = useFormFeedback(form, {
    name: m.catalog.categoryName,
    sort_order: m.catalog.categoryOrder,
    is_active: m.catalog.categoryActive,
  });
  const mutation = useMutation({
    mutationFn: (values: CategoryValues) => {
      const body = {
        name: values.name,
        ...(values.sort_order === ""
          ? {}
          : { sort_order: Number(values.sort_order) }),
        is_active: values.is_active,
      };
      return category
        ? updateCategory(category.id, body)
        : createCategory(body);
    },
  });

  React.useEffect(() => {
    if (open) {
      form.reset(valuesOf(category));
      feedback.setProblem(null);
    }
    // eslint-disable-next-line react-hooks/exhaustive-deps -- reset only when the dialog opens or the category changes
  }, [open, category]);

  const onSubmit = form.handleSubmit(async (values) => {
    feedback.setProblem(null);
    try {
      await mutation.mutateAsync(values);
      await queryClient.invalidateQueries({ queryKey: ["catalog"] });
      toast.show(m.catalog.categorySaved);
      onOpenChange(false);
    } catch (error) {
      if (
        error instanceof ApiError &&
        error.code === "service_category_name_taken"
      ) {
        form.setError("name", {
          type: "server",
          message: m.catalog.categoryNameTaken,
        });
        feedback.requestFocus();
      } else if (
        error instanceof ApiError &&
        error.code === "service_category_archived"
      ) {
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

  return (
    <FormDialog
      open={open}
      onOpenChange={onOpenChange}
      title={category ? m.catalog.categoryEdit : m.catalog.categoryNew}
      submitting={mutation.isPending}
      dirty={form.formState.isDirty}
      onSubmit={onSubmit}
    >
      <FormFeedback feedback={feedback} showRequiredNote={false} />
      <FormField
        label={m.catalog.categoryName}
        error={form.formState.errors.name?.message}
      >
        {(control) => (
          <Input autoComplete="off" {...control} {...form.register("name")} />
        )}
      </FormField>
      <FormField
        label={m.catalog.categoryOrder}
        optional
        hint={m.catalog.categoryOrderHint}
        error={form.formState.errors.sort_order?.message}
      >
        {(control) => (
          <Input
            inputMode="numeric"
            autoComplete="off"
            {...control}
            {...form.register("sort_order")}
          />
        )}
      </FormField>
      <label className="flex items-center gap-2 type-body-md max-md:min-h-11">
        <input
          type="checkbox"
          className="size-4"
          {...form.register("is_active")}
        />
        {m.catalog.categoryActive}
      </label>
    </FormDialog>
  );
}
