"use client";

import { zodResolver } from "@hookform/resolvers/zod";
import { useMutation } from "@tanstack/react-query";
import { useForm } from "react-hook-form";

import { m } from "@/shared/i18n";
import {
  FormProblemAlert,
  useBlocked,
  useFormFeedback,
} from "@/shared/patterns";
import { Button } from "@/shared/ui/button";
import { FormErrorSummary } from "@/shared/ui/form-error-summary";
import { FormField } from "@/shared/ui/form-field";
import { PasswordInput } from "@/shared/ui/password-input";
import { useToast } from "@/shared/ui/toast";

import { changePassword } from "./api";
import { changePasswordSchema, type ChangePasswordValues } from "./schemas";

/** "Senha" of SCR-22 (PUT /auth/me/password). The other sessions end; this one stays (BR-USR-07). */
export function PasswordForm() {
  const toast = useToast();
  const form = useForm<ChangePasswordValues>({
    resolver: zodResolver(changePasswordSchema),
    defaultValues: { current_password: "", password: "" },
    mode: "onBlur",
    reValidateMode: "onChange",
  });
  const feedback = useFormFeedback(form, {
    current_password: m.account.currentPassword,
    password: m.account.newPassword,
  });
  const blocked = useBlocked(feedback.problem);
  const mutation = useMutation({ mutationFn: changePassword });
  const errors = form.formState.errors;

  const onSubmit = form.handleSubmit(async (values) => {
    feedback.setProblem(null);
    try {
      await mutation.mutateAsync(values);
      form.reset({ current_password: "", password: "" });
      toast.show(m.account.passwordChanged);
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
        label={m.account.currentPassword}
        error={errors.current_password?.message}
      >
        {(control) => (
          <PasswordInput
            autoComplete="current-password"
            {...control}
            {...form.register("current_password")}
          />
        )}
      </FormField>
      <FormField
        label={m.account.newPassword}
        hint={m.account.newPasswordHint}
        error={errors.password?.message}
      >
        {(control) => (
          <PasswordInput
            autoComplete="new-password"
            {...control}
            {...form.register("password")}
          />
        )}
      </FormField>
      <p className="type-body-sm text-text-secondary">
        {m.account.otherSessions}
      </p>
      <div className="flex justify-end">
        <Button
          type="submit"
          loading={mutation.isPending}
          disabled={mutation.isPending || blocked}
        >
          {mutation.isPending ? m.account.changing : m.account.changePassword}
        </Button>
      </div>
    </form>
  );
}
