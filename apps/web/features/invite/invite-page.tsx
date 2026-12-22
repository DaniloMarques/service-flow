"use client";

import * as React from "react";
import Link from "next/link";
import { zodResolver } from "@hookform/resolvers/zod";
import { useMutation, useQuery } from "@tanstack/react-query";
import { useForm } from "react-hook-form";

import { AuthCard } from "@/features/auth";
import { ApiError, type Schemas } from "@/shared/api-client";
import { m } from "@/shared/i18n";
import { hardNavigate } from "@/shared/lib/navigate";
import { homeFor } from "@/shared/lib/routes";
import {
  errorMessage,
  FormProblemAlert,
  LoadingRegion,
  useBlocked,
  useFormFeedback,
} from "@/shared/patterns";
import { Alert } from "@/shared/ui/alert";
import { Button } from "@/shared/ui/button";
import { FormErrorSummary } from "@/shared/ui/form-error-summary";
import { FormField } from "@/shared/ui/form-field";
import { Input } from "@/shared/ui/input";
import { PasswordInput } from "@/shared/ui/password-input";
import { Skeleton } from "@/shared/ui/skeleton";

import { acceptInvitation, previewInvitation } from "./api";
import {
  existingAccountSchema,
  newAccountSchema,
  type ExistingAccountValues,
  type NewAccountValues,
} from "./schemas";

type Preview = Schemas["InvitationPreview"];

function GoToLogin() {
  return (
    <Button asChild variant="primary" size="lg">
      <Link href="/login">{m.invite.goToLogin}</Link>
    </Button>
  );
}

/** "Link inválido" of SCR-05: expired, used, replaced, revoked, altered and unknown links all say the same thing. */
function InvalidCard() {
  return (
    <AuthCard title={m.invite.invalidTitle}>
      <p className="type-body-md text-text-secondary">{m.invite.invalidBody}</p>
      <GoToLogin />
    </AuthCard>
  );
}

/** "Conflito" of SCR-05: told only to the person who proved the password of the account (BR-USR-11). */
function ConflictCard() {
  return (
    <AuthCard title={m.invite.conflictTitle}>
      <p className="type-body-md text-text-secondary">
        {m.invite.conflictBody}
      </p>
      <GoToLogin />
    </AuthCard>
  );
}

function Summary({ preview }: { preview: Preview }) {
  return (
    <ul className="flex flex-col gap-1 type-body-md text-text-secondary">
      <li>{m.invite.company(preview.company_name)}</li>
      <li>{m.invite.role(m.roles[preview.role_key] ?? preview.role_key)}</li>
      {preview.account_exists ? (
        <li>{m.invite.emailLine(preview.email_masked)}</li>
      ) : null}
    </ul>
  );
}

type Outcome = "gone" | "conflict" | null;

function useAccept(
  token: string,
  onOutcome: (outcome: Exclude<Outcome, null>) => void,
) {
  const [redirecting, setRedirecting] = React.useState(false);
  const mutation = useMutation({
    mutationFn: (body: Schemas["AcceptInvitationRequest"]) =>
      acceptInvitation(token, body),
  });

  async function submit(
    body: Schemas["AcceptInvitationRequest"],
    onError: (error: unknown) => void,
  ) {
    try {
      const me = await mutation.mutateAsync(body);
      setRedirecting(true);
      hardNavigate(homeFor(me.membership.role_key));
    } catch (error) {
      if (error instanceof ApiError && error.status === 410) onOutcome("gone");
      else if (
        error instanceof ApiError &&
        error.code === "invitation_account_conflict"
      )
        onOutcome("conflict");
      else onError(error);
    }
  }

  return { submit, busy: mutation.isPending || redirecting };
}

/** A new account: name and password (SCR-05, "Conta nova"). */
function NewAccountForm({
  token,
  preview,
  onOutcome,
}: {
  token: string;
  preview: Preview;
  onOutcome: (outcome: Exclude<Outcome, null>) => void;
}) {
  const form = useForm<NewAccountValues>({
    resolver: zodResolver(newAccountSchema),
    defaultValues: { name: "", password: "" },
    mode: "onBlur",
    reValidateMode: "onChange",
  });
  const feedback = useFormFeedback(form, {
    name: m.invite.name,
    password: m.invite.password,
  });
  const blocked = useBlocked(feedback.problem);
  const { submit, busy } = useAccept(token, onOutcome);

  const { setFocus } = form;
  React.useEffect(() => {
    setFocus("name");
  }, [setFocus]);

  const onSubmit = form.handleSubmit(async (values) => {
    feedback.setProblem(null);
    await submit(
      { name: values.name, password: values.password },
      feedback.applyApiError,
    );
  }, feedback.requestFocus);

  return (
    <AuthCard title={m.invite.newTitle(preview.company_name)}>
      <Summary preview={preview} />
      <FormProblemAlert problem={feedback.problem} id={feedback.problemId} />
      <FormErrorSummary
        id={feedback.summaryId}
        items={feedback.items}
        onFocusField={feedback.focusField}
      />
      <form onSubmit={onSubmit} noValidate className="flex flex-col gap-4">
        <FormField
          label={m.invite.name}
          error={form.formState.errors.name?.message}
        >
          {(control) => (
            <Input
              autoComplete="name"
              {...control}
              {...form.register("name")}
            />
          )}
        </FormField>
        <FormField
          label={m.invite.password}
          hint={m.invite.passwordHint}
          error={form.formState.errors.password?.message}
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
          {busy ? m.invite.accepting : m.invite.acceptNew}
        </Button>
      </form>
    </AuthCard>
  );
}

/** An existing account: the current password only (SCR-05, "Conta existente"). */
function ExistingAccountForm({
  token,
  preview,
  onOutcome,
}: {
  token: string;
  preview: Preview;
  onOutcome: (outcome: Exclude<Outcome, null>) => void;
}) {
  const form = useForm<ExistingAccountValues>({
    resolver: zodResolver(existingAccountSchema),
    defaultValues: { password: "" },
    mode: "onBlur",
    reValidateMode: "onChange",
  });
  const feedback = useFormFeedback(form, {
    password: m.invite.currentPassword,
  });
  const blocked = useBlocked(feedback.problem);
  const { submit, busy } = useAccept(token, onOutcome);

  const { setFocus } = form;
  React.useEffect(() => {
    setFocus("password");
  }, [setFocus]);

  const onSubmit = form.handleSubmit(async (values) => {
    feedback.setProblem(null);
    await submit({ password: values.password }, feedback.applyApiError);
  }, feedback.requestFocus);

  return (
    <AuthCard title={m.invite.existingTitle}>
      <Summary preview={preview} />
      <FormProblemAlert problem={feedback.problem} id={feedback.problemId} />
      <FormErrorSummary
        id={feedback.summaryId}
        items={feedback.items}
        onFocusField={feedback.focusField}
      />
      <form onSubmit={onSubmit} noValidate className="flex flex-col gap-4">
        <FormField
          label={m.invite.currentPassword}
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
        <Button
          type="submit"
          variant="primary"
          size="lg"
          loading={busy}
          disabled={busy || blocked}
        >
          {busy ? m.invite.accepting : m.invite.acceptExisting}
        </Button>
      </form>
    </AuthCard>
  );
}

/**
 * SCR-05: the page of the invitation link (US-TEN-07). It asks the API what the token opens, then shows the layout of a new
 * account (name and password) or of an existing one (the current password). Role and company are text: the invited person
 * chooses neither. A 410 (any invalid link) and the 409 of the one company rule have their own cards.
 */
export function InvitePage({ token }: { token: string }) {
  const [outcome, setOutcome] = React.useState<Outcome>(null);
  const preview = useQuery({
    queryKey: ["invitation", token],
    queryFn: () => previewInvitation(token),
    retry: false,
    staleTime: Number.POSITIVE_INFINITY,
    refetchOnWindowFocus: false,
  });

  if (outcome === "gone") return <InvalidCard />;
  if (outcome === "conflict") return <ConflictCard />;

  if (preview.isPending) {
    return (
      <AuthCard title={m.invite.checking}>
        <LoadingRegion label={m.invite.checking}>
          <div className="flex flex-col gap-3">
            <Skeleton className="h-4 w-48" />
            <Skeleton className="h-8 w-full" />
            <Skeleton className="h-8 w-full" />
          </div>
        </LoadingRegion>
      </AuthCard>
    );
  }

  if (preview.isError) {
    const error = preview.error;
    if (error instanceof ApiError && error.status === 410)
      return <InvalidCard />;

    return (
      <AuthCard title={m.invite.loadFailedTitle}>
        <Alert tone="critical" role="alert">
          {errorMessage(error)}
        </Alert>
        <Button variant="primary" onClick={() => void preview.refetch()}>
          {m.common.retry}
        </Button>
      </AuthCard>
    );
  }

  return preview.data.account_exists ? (
    <ExistingAccountForm
      token={token}
      preview={preview.data}
      onOutcome={setOutcome}
    />
  ) : (
    <NewAccountForm
      token={token}
      preview={preview.data}
      onOutcome={setOutcome}
    />
  );
}
