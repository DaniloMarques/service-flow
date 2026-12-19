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
import { PasswordInput } from "@/shared/ui/password-input";

import { registerCompany } from "./api";
import { AuthCard } from "./auth-card";
import { signupSchema, type SignupValues } from "./schemas";
import { hardNavigate } from "@/shared/lib/navigate";

/** SCR-02 (FLW-01): creates the company and the Owner, starts the session and goes to the onboarding (UX-02). */
export function SignupForm() {
  const form = useForm<SignupValues>({
    resolver: zodResolver(signupSchema),
    defaultValues: { company_name: "", name: "", email: "", password: "" },
    mode: "onBlur",
    reValidateMode: "onChange",
  });
  const feedback = useFormFeedback(form, {
    company_name: m.signup.company,
    name: m.signup.name,
    email: m.signup.email,
    password: m.signup.password,
  });
  const blocked = useBlocked(feedback.problem);
  const [redirecting, setRedirecting] = React.useState(false);
  const mutation = useMutation({ mutationFn: registerCompany });
  const errors = form.formState.errors;

  const onSubmit = form.handleSubmit(async (values) => {
    feedback.setProblem(null);
    try {
      await mutation.mutateAsync(values);
      setRedirecting(true);
      hardNavigate("/onboarding");
    } catch (error) {
      feedback.applyApiError(error);
    }
  }, feedback.requestFocus);

  const busy = mutation.isPending || redirecting;

  return (
    <AuthCard title={m.signup.title}>
      <FormProblemAlert problem={feedback.problem} id={feedback.problemId} />
      <FormErrorSummary
        id={feedback.summaryId}
        items={feedback.items}
        onFocusField={feedback.focusField}
      />
      <form onSubmit={onSubmit} noValidate className="flex flex-col gap-4">
        <p className="type-body-sm text-text-secondary">
          {m.common.allRequired}
        </p>
        <FormField
          label={m.signup.company}
          error={errors.company_name?.message}
        >
          {(control) => (
            <Input
              autoComplete="organization"
              {...control}
              {...form.register("company_name")}
            />
          )}
        </FormField>
        <FormField label={m.signup.name} error={errors.name?.message}>
          {(control) => (
            <Input
              autoComplete="name"
              {...control}
              {...form.register("name")}
            />
          )}
        </FormField>
        <FormField label={m.signup.email} error={errors.email?.message}>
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
        <FormField
          label={m.signup.password}
          hint={m.signup.passwordHint}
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
        <Button
          type="submit"
          variant="primary"
          size="lg"
          loading={busy}
          disabled={busy || blocked}
        >
          {busy ? m.signup.submitting : m.signup.submit}
        </Button>
      </form>
      <p className="border-t border-border-default pt-4 text-center type-body-md text-text-secondary">
        {m.signup.haveAccount}{" "}
        <Link
          href="/login"
          className="type-button text-text-link hover:text-text-link-hover hover:underline"
        >
          {m.signup.login}
        </Link>
      </p>
    </AuthCard>
  );
}
