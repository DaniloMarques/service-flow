"use client";

import * as React from "react";
import Link from "next/link";
import { zodResolver } from "@hookform/resolvers/zod";
import { useMutation, useQueryClient } from "@tanstack/react-query";
import { Controller, useForm } from "react-hook-form";

import { ApiError } from "@/shared/api-client";
import { m } from "@/shared/i18n";
import { FormDialog, FormFeedback, useFormFeedback } from "@/shared/patterns";
import { Alert } from "@/shared/ui/alert";
import { FormField } from "@/shared/ui/form-field";
import { Input } from "@/shared/ui/input";
import { Select } from "@/shared/ui/select";
import { useToast } from "@/shared/ui/toast";

import { createTechnician, updateTechnician, type Technician } from "./api";
import { SpecialtiesField } from "./specialties-field";
import { createSchema, type CreateValues } from "./schemas";

export type EligibleUser = { id: string; name: string };

function valuesOf(technician: Technician | null, userId: string): CreateValues {
  return {
    user_id: technician?.user_id ?? userId,
    phone: technician?.phone ?? "",
    specialties: technician?.specialties ?? [],
  };
}

/**
 * The new technician (US-TEC-01, DLG of SCR-18) and the edit of the profile (US-TEC-02, SCR-19). A technician is a user with the role
 * Technician plus this profile, so the user is chosen from the ones that have the role and no profile; when there is none the
 * dialog says whom to invite. In the edit the user is not shown: the name is the user's and does not change here.
 */
export function TechnicianDialog({
  technician,
  eligible,
  defaultUserId = "",
  open,
  onOpenChange,
}: {
  /** The profile being edited, or null to create one */
  technician: Technician | null;
  eligible: readonly EligibleUser[];
  defaultUserId?: string;
  open: boolean;
  onOpenChange: (open: boolean) => void;
}) {
  const toast = useToast();
  const queryClient = useQueryClient();
  const form = useForm<CreateValues>({
    resolver: zodResolver(createSchema),
    defaultValues: valuesOf(technician, defaultUserId),
    mode: "onBlur",
    reValidateMode: "onChange",
  });
  const feedback = useFormFeedback(form, {
    user_id: m.workforce.user,
    phone: m.workforce.phone,
    specialties: m.workforce.specialties,
  });
  const mutation = useMutation({
    mutationFn: (values: CreateValues) => {
      const phone = values.phone === "" ? null : values.phone;
      return technician
        ? updateTechnician(technician.id, {
            phone,
            specialties: values.specialties,
          })
        : createTechnician({
            user_id: values.user_id,
            phone,
            specialties: values.specialties,
          });
    },
  });

  React.useEffect(() => {
    if (open) {
      form.reset(valuesOf(technician, defaultUserId));
      feedback.setProblem(null);
    }
    // eslint-disable-next-line react-hooks/exhaustive-deps -- reset only when the dialog opens or the profile changes
  }, [open, technician]);

  const onSubmit = form.handleSubmit(async (values) => {
    feedback.setProblem(null);
    try {
      await mutation.mutateAsync(values);
      await queryClient.invalidateQueries({ queryKey: ["technicians"] });
      await queryClient.invalidateQueries({ queryKey: ["technician"] });
      toast.show(technician ? m.workforce.saved : m.workforce.created);
      onOpenChange(false);
    } catch (error) {
      const code = error instanceof ApiError ? error.code : null;
      if (code === "technician_profile_exists") {
        form.setError("user_id", {
          type: "server",
          message: m.workforce.profileExists,
        });
        feedback.requestFocus();
      } else if (code === "technician_archived") {
        feedback.setProblem({
          kind: "custom",
          title: m.workforce.archivedConflict,
        });
        feedback.requestFocus();
      } else {
        feedback.applyApiError(error);
      }
    }
  }, feedback.requestFocus);

  const creating = technician === null;
  const noUser = creating && eligible.length === 0;

  return (
    <FormDialog
      open={open}
      onOpenChange={onOpenChange}
      title={creating ? m.workforce.dialogNew : m.workforce.dialogEdit}
      submitting={mutation.isPending}
      dirty={form.formState.isDirty}
      onSubmit={onSubmit}
    >
      <FormFeedback feedback={feedback} showRequiredNote={false} />
      {creating ? (
        noUser ? (
          <Alert tone="info" title={m.workforce.userNone}>
            {m.workforce.userNoneBody}{" "}
            <Link
              href="/settings/users"
              className="text-text-link hover:underline"
            >
              {m.workforce.goToUsers}
            </Link>
          </Alert>
        ) : (
          <FormField
            label={m.workforce.user}
            error={form.formState.errors.user_id?.message}
          >
            {(control) => (
              <Select {...control} {...form.register("user_id")}>
                <option value="">{m.workforce.userChoose}</option>
                {eligible.map((user) => (
                  <option key={user.id} value={user.id}>
                    {user.name}
                  </option>
                ))}
              </Select>
            )}
          </FormField>
        )
      ) : null}
      <FormField
        label={m.workforce.phone}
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
      <Controller
        control={form.control}
        name="specialties"
        render={({ field, fieldState }) => (
          <SpecialtiesField
            value={field.value}
            onChange={field.onChange}
            error={
              typeof fieldState.error?.message === "string"
                ? fieldState.error.message
                : undefined
            }
          />
        )}
      />
    </FormDialog>
  );
}
