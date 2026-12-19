"use client";

import * as React from "react";
import Link from "next/link";
import { zodResolver } from "@hookform/resolvers/zod";
import { useMutation } from "@tanstack/react-query";
import { useForm } from "react-hook-form";

import { ApiError } from "@/shared/api-client";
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

import { resetPassword } from "./api";
import { AuthCard } from "./auth-card";
import { resetPasswordSchema, type ResetPasswordValues } from "./schemas";
import { hardNavigate } from "@/shared/lib/navigate";

function InvalidLink({ title, body }: { title: string; body: string }) {
  return (
    <AuthCard title={title}>
      <p className="type-body-md text-text-secondary">{body}</p>
      <Button asChild variant="primary" size="lg">
        <Link href="/forgot-password">{m.reset.requestNew}</Link>
      </Button>
    </AuthCard>
  );
}

/**
 * SCR-04. The link of the e-mail is /reset-password/<token>?email=<address>; the API needs both (US-TEN-03). An expired
 * or used token (`reset_token_invalid`) shows the explanation with "Pedir novo link". Success goes to the login with a
 * notice that the other sessions ended.
 */
export function ResetPasswordForm({
  token,
  email,
}: {
  token: string;
  email: string | null;
}) {
  const form = useForm<ResetPasswordValues>({
    resolver: zodResolver(resetPasswordSchema),
    defaultValues: { password: "", confirm: "" },
    mode: "onBlur",
    reValidateMode: "onChange",
  });
  const feedback = useFormFeedback(form, {
    password: m.reset.password,
    confirm: m.reset.confirm,
  });
  const blocked = useBlocked(feedback.problem);
  const [tokenInvalid, setTokenInvalid] = React.useState(false);
  const [redirecting, setRedirecting] = React.useState(false);
  const mutation = useMutation({ mutationFn: resetPassword });

  if (!email) {
    return (
      <InvalidLink
        title={m.reset.missingEmailTitle}
        body={m.reset.missingEmailBody}
      />
    );
  }
  if (tokenInvalid) {
    return (
      <InvalidLink title={m.reset.invalidTitle} body={m.reset.invalidBody} />
    );
  }

  const errors = form.formState.errors;

  const onSubmit = form.handleSubmit(async (values) => {
    feedback.setProblem(null);
    try {
      await mutation.mutateAsync({ token, email, password: values.password });
      setRedirecting(true);
      hardNavigate("/login?reset=done");
    } catch (error) {
      if (error instanceof ApiError && error.code === "reset_token_invalid") {
        setTokenInvalid(true);
      } else {
        feedback.applyApiError(error);
      }
    }
  }, feedback.requestFocus);

  const busy = mutation.isPending || redirecting;

  return (
    <AuthCard title={m.reset.title}>
      <FormProblemAlert problem={feedback.problem} id={feedback.problemId} />
      <FormErrorSummary
        id={feedback.summaryId}
        items={feedback.items}
        onFocusField={feedback.focusField}
      />
      <form onSubmit={onSubmit} noValidate className="flex flex-col gap-4">
        <FormField
          label={m.reset.password}
          hint={m.reset.passwordHint}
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
        <FormField label={m.reset.confirm} error={errors.confirm?.message}>
          {(control) => (
            <PasswordInput
              autoComplete="new-password"
              {...control}
              {...form.register("confirm")}
            />
          )}
        </FormField>
        <Button
          type="submit"
          variant="primary"
          size="lg"
          loading={busy}
          disabled={busy || blocked}
        >
          {busy ? m.reset.submitting : m.reset.submit}
        </Button>
      </form>
    </AuthCard>
  );
}
