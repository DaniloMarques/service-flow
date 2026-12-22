"use client";

import * as React from "react";
import { zodResolver } from "@hookform/resolvers/zod";
import { useMutation, useQueryClient } from "@tanstack/react-query";
import { useForm } from "react-hook-form";

import { m } from "@/shared/i18n";
import {
  FormProblemAlert,
  useBlocked,
  useFormFeedback,
} from "@/shared/patterns";
import { SESSION_QUERY_KEY, useSession } from "@/shared/session";
import { Button } from "@/shared/ui/button";
import { FormErrorSummary } from "@/shared/ui/form-error-summary";
import { FormField } from "@/shared/ui/form-field";
import { Input } from "@/shared/ui/input";
import { useToast } from "@/shared/ui/toast";

import { updateProfile } from "./api";
import { profileSchema, type ProfileValues } from "./schemas";

function ReadOnly({ label, value }: { label: string; value: string }) {
  return (
    <div className="flex flex-col gap-1">
      <dt className="type-label">{label}</dt>
      <dd className="type-body-md [overflow-wrap:anywhere]">{value}</dd>
    </div>
  );
}

/** "Dados" of SCR-22: only the name is editable; e-mail and role are text (UX-22). */
export function ProfileForm() {
  const { me } = useSession();
  const queryClient = useQueryClient();
  const toast = useToast();
  const form = useForm<ProfileValues>({
    resolver: zodResolver(profileSchema),
    defaultValues: { name: me.user.name },
    mode: "onBlur",
    reValidateMode: "onChange",
  });
  const feedback = useFormFeedback(form, { name: m.account.name });
  const blocked = useBlocked(feedback.problem);
  const mutation = useMutation({ mutationFn: updateProfile });

  const onSubmit = form.handleSubmit(async (values) => {
    feedback.setProblem(null);
    try {
      const next = await mutation.mutateAsync({ name: values.name });
      queryClient.setQueryData(SESSION_QUERY_KEY, next);
      form.reset({ name: next.user.name });
      toast.show(m.account.saved);
    } catch (error) {
      feedback.applyApiError(error);
    }
  }, feedback.requestFocus);

  return (
    <form onSubmit={onSubmit} noValidate className="flex flex-col gap-4">
      <FormProblemAlert problem={feedback.problem} id={feedback.problemId} />
      <FormErrorSummary
        id={feedback.summaryId}
        items={feedback.items}
        onFocusField={feedback.focusField}
      />
      <FormField
        label={m.account.name}
        error={form.formState.errors.name?.message}
      >
        {(control) => (
          <Input autoComplete="name" {...control} {...form.register("name")} />
        )}
      </FormField>
      <dl className="flex flex-col gap-4">
        <ReadOnly label={m.account.email} value={me.user.email} />
        <ReadOnly
          label={m.account.role}
          value={m.roles[me.membership.role_key] ?? me.membership.role_name}
        />
      </dl>
      <div className="flex justify-end">
        <Button
          type="submit"
          variant="primary"
          loading={mutation.isPending}
          disabled={mutation.isPending || blocked}
        >
          {mutation.isPending ? m.account.saving : m.account.save}
        </Button>
      </div>
    </form>
  );
}
