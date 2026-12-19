"use client";

import * as React from "react";
import Link from "next/link";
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
import { Input } from "@/shared/ui/input";

import { requestPasswordReset } from "./api";
import { AuthCard } from "./auth-card";
import { forgotPasswordSchema, type ForgotPasswordValues } from "./schemas";

/** SCR-03 (FLW-02): the answer is the same for an e-mail with or without an account (BR-USR-08). */
export function ForgotPasswordForm() {
  const form = useForm<ForgotPasswordValues>({
    resolver: zodResolver(forgotPasswordSchema),
    defaultValues: { email: "" },
    mode: "onBlur",
    reValidateMode: "onChange",
  });
  const feedback = useFormFeedback(form, { email: m.forgot.email });
  const blocked = useBlocked(feedback.problem);
  const [sent, setSent] = React.useState(false);
  const mutation = useMutation({ mutationFn: requestPasswordReset });

  const onSubmit = form.handleSubmit(async (values) => {
    feedback.setProblem(null);
    try {
      await mutation.mutateAsync(values);
      setSent(true);
    } catch (error) {
      feedback.applyApiError(error);
    }
  }, feedback.requestFocus);

  if (sent) {
    return (
      <AuthCard title={m.forgot.doneTitle}>
        <p role="status" className="type-body-md text-text-secondary">
          {m.forgot.doneBody}
        </p>
        <Link
          href="/login"
          className="type-button text-text-link hover:text-text-link-hover hover:underline"
        >
          {m.common.backToLogin}
        </Link>
      </AuthCard>
    );
  }

  return (
    <AuthCard title={m.forgot.title}>
      <p className="type-body-md text-text-secondary">{m.forgot.intro}</p>
      <FormProblemAlert problem={feedback.problem} id={feedback.problemId} />
      <FormErrorSummary
        id={feedback.summaryId}
        items={feedback.items}
        onFocusField={feedback.focusField}
      />
      <form onSubmit={onSubmit} noValidate className="flex flex-col gap-4">
        <FormField
          label={m.forgot.email}
          error={form.formState.errors.email?.message}
        >
          {(control) => (
            <Input
              type="email"
              autoComplete="email"
              inputMode="email"
              autoCapitalize="none"
              spellCheck={false}
              {...control}
              {...form.register("email")}
            />
          )}
        </FormField>
        <Button
          type="submit"
          variant="primary"
          size="lg"
          loading={mutation.isPending}
          disabled={mutation.isPending || blocked}
        >
          {mutation.isPending ? m.forgot.submitting : m.forgot.submit}
        </Button>
      </form>
      <div className="text-center">
        <Link
          href="/login"
          className="type-button text-text-link hover:text-text-link-hover hover:underline"
        >
          {m.common.backToLogin}
        </Link>
      </div>
    </AuthCard>
  );
}
