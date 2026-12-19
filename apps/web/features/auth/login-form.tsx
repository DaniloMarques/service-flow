"use client";

import * as React from "react";
import Link from "next/link";
import { zodResolver } from "@hookform/resolvers/zod";
import { useMutation } from "@tanstack/react-query";
import { Controller, useForm } from "react-hook-form";

import { ApiError } from "@/shared/api-client";
import { m } from "@/shared/i18n";
import { homeFor } from "@/shared/lib/routes";
import {
  FormProblemAlert,
  useBlocked,
  useFormFeedback,
} from "@/shared/patterns";
import { Alert } from "@/shared/ui/alert";
import { Button } from "@/shared/ui/button";
import { Checkbox } from "@/shared/ui/checkbox";
import { FormErrorSummary } from "@/shared/ui/form-error-summary";
import { FormField } from "@/shared/ui/form-field";
import { Input } from "@/shared/ui/input";
import { PasswordInput } from "@/shared/ui/password-input";

import { login } from "./api";
import { AuthCard } from "./auth-card";
import { loginSchema, type LoginValues } from "./schemas";
import { hardNavigate } from "@/shared/lib/navigate";

export type LoginNotice = {
  tone: "info" | "success" | "warning";
  title: string;
  body: string;
};

/**
 * SCR-01. The same form serves /login, /session-expired and /session-revoked: only the notice differs (FLW-14). `next`
 * is the already validated way back; without it the user goes to the home of the role (FLW-02).
 */
export function LoginForm({
  next,
  notice,
}: {
  next: string | null;
  notice?: LoginNotice;
}) {
  const form = useForm<LoginValues>({
    resolver: zodResolver(loginSchema),
    defaultValues: { email: "", password: "", remember: false },
    mode: "onBlur",
    reValidateMode: "onChange",
  });
  const feedback = useFormFeedback(form, {
    email: m.login.email,
    password: m.login.password,
  });
  const blocked = useBlocked(feedback.problem);
  const [redirecting, setRedirecting] = React.useState(false);
  const mutation = useMutation({ mutationFn: login });

  // The first focus goes to the e-mail field (wireframe SCR-01)
  const { setFocus } = form;
  React.useEffect(() => {
    setFocus("email");
  }, [setFocus]);

  const onSubmit = form.handleSubmit(async (values) => {
    feedback.setProblem(null);
    try {
      const me = await mutation.mutateAsync({
        email: values.email,
        password: values.password,
        remember: values.remember,
      });
      setRedirecting(true);
      hardNavigate(next ?? homeFor(me.membership.role_key));
    } catch (error) {
      if (error instanceof ApiError && error.code === "invalid_credentials") {
        feedback.setProblem({
          kind: "custom",
          title: m.login.invalidTitle,
          body: m.login.invalidBody,
        });
        feedback.requestFocus();
      } else {
        feedback.applyApiError(error);
      }
    }
  }, feedback.requestFocus);

  const busy = mutation.isPending || redirecting;

  return (
    <AuthCard title={m.login.title}>
      {notice ? (
        <Alert tone={notice.tone} title={notice.title}>
          {notice.body}
        </Alert>
      ) : null}
      <FormProblemAlert problem={feedback.problem} id={feedback.problemId} />
      <FormErrorSummary
        id={feedback.summaryId}
        items={feedback.items}
        onFocusField={feedback.focusField}
      />
      <form onSubmit={onSubmit} noValidate className="flex flex-col gap-4">
        <FormField
          label={m.login.email}
          error={form.formState.errors.email?.message}
        >
          {(control) => (
            <Input
              type="email"
              autoComplete="username"
              inputMode="email"
              autoCapitalize="none"
              spellCheck={false}
              {...control}
              {...form.register("email")}
            />
          )}
        </FormField>
        <FormField
          label={m.login.password}
          error={form.formState.errors.password?.message}
        >
          {(control) => (
            <PasswordInput
              autoComplete="current-password"
              {...control}
              {...form.register("password")}
            />
          )}
        </FormField>
        <div className="flex items-center gap-2">
          <Controller
            control={form.control}
            name="remember"
            render={({ field }) => (
              <Checkbox
                id="login-remember"
                checked={field.value}
                onCheckedChange={(checked) => field.onChange(checked === true)}
                onBlur={field.onBlur}
                ref={field.ref}
              />
            )}
          />
          <label
            htmlFor="login-remember"
            className="py-1 type-body-md text-text-secondary"
          >
            {m.login.remember}
          </label>
        </div>
        <Button
          type="submit"
          variant="primary"
          size="lg"
          loading={busy}
          disabled={busy || blocked}
        >
          {busy ? m.login.submitting : m.login.submit}
        </Button>
      </form>
      <div className="text-center">
        <Link
          href="/forgot-password"
          className="type-button text-text-link hover:text-text-link-hover hover:underline"
        >
          {m.login.forgot}
        </Link>
      </div>
      <p className="border-t border-border-default pt-4 text-center type-body-md text-text-secondary">
        {m.login.noAccount}{" "}
        <Link
          href="/signup"
          className="type-button text-text-link hover:text-text-link-hover hover:underline"
        >
          {m.login.signup}
        </Link>
      </p>
    </AuthCard>
  );
}
