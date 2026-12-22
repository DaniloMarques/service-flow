"use client";

import * as React from "react";
import { zodResolver } from "@hookform/resolvers/zod";
import { useMutation, useQueryClient } from "@tanstack/react-query";
import { useForm } from "react-hook-form";
import { z } from "zod";

import { ApiError } from "@/shared/api-client";
import { m } from "@/shared/i18n";
import { emailField } from "@/shared/lib/validation";
import { FormDialog, FormFeedback, useFormFeedback } from "@/shared/patterns";
import { FormField } from "@/shared/ui/form-field";
import { Input } from "@/shared/ui/input";
import { Select } from "@/shared/ui/select";
import { useToast } from "@/shared/ui/toast";

import { createInvitation, type InvitableRole } from "./api";

const inviteSchema = z.object({
  email: emailField,
  role_key: z.enum(["administrator", "dispatcher", "technician"]),
});
type InviteValues = z.infer<typeof inviteSchema>;

/**
 * DLG-09: e-mail and role of a new invitation. The roles offered are the ones the actor may give (the Administrator does not
 * see "Administrador"). The answer of the API is neutral, so the only conflict told is the own company's: an e-mail that is
 * already an active member shows under the field.
 */
export function InviteDialog({
  open,
  onOpenChange,
  roles,
}: {
  open: boolean;
  onOpenChange: (open: boolean) => void;
  roles: readonly InvitableRole[];
}) {
  const toast = useToast();
  const queryClient = useQueryClient();
  const form = useForm<InviteValues>({
    resolver: zodResolver(inviteSchema),
    defaultValues: { email: "", role_key: roles.at(-1) ?? "technician" },
    mode: "onBlur",
    reValidateMode: "onChange",
  });
  const feedback = useFormFeedback(form, {
    email: m.users.inviteEmail,
    role_key: m.users.inviteRole,
  });
  const mutation = useMutation({ mutationFn: createInvitation });

  const close = (next: boolean) => {
    if (!next) {
      form.reset();
      feedback.setProblem(null);
    }
    onOpenChange(next);
  };

  const onSubmit = form.handleSubmit(async (values) => {
    feedback.setProblem(null);
    try {
      await mutation.mutateAsync(values);
      void queryClient.invalidateQueries({ queryKey: ["invitations"] });
      void queryClient.invalidateQueries({ queryKey: ["onboarding"] });
      toast.show(m.users.inviteSent);
      close(false);
    } catch (error) {
      if (error instanceof ApiError && error.code === "user_already_member") {
        form.setError("email", {
          type: "server",
          message: m.users.inviteAlreadyMember,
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
      onOpenChange={close}
      title={m.users.inviteTitle}
      description={m.users.inviteIntro}
      submitLabel={m.users.inviteSend}
      submittingLabel={m.users.inviteSending}
      submitting={mutation.isPending}
      dirty={form.formState.isDirty}
      onSubmit={onSubmit}
    >
      <FormFeedback feedback={feedback} />
      <FormField
        label={m.users.inviteEmail}
        error={form.formState.errors.email?.message}
      >
        {(control) => (
          <Input
            type="email"
            autoComplete="off"
            inputMode="email"
            autoCapitalize="none"
            spellCheck={false}
            {...control}
            {...form.register("email")}
          />
        )}
      </FormField>
      <FormField
        label={m.users.inviteRole}
        error={form.formState.errors.role_key?.message}
      >
        {(control) => (
          <Select {...control} {...form.register("role_key")}>
            {roles.map((role) => (
              <option key={role} value={role}>
                {m.roles[role]}
              </option>
            ))}
          </Select>
        )}
      </FormField>
    </FormDialog>
  );
}
