"use client";

import * as React from "react";

import { useLogout } from "@/features/auth";
import { m } from "@/shared/i18n";
import { PageHeader } from "@/shared/patterns";
import { Button } from "@/shared/ui/button";
import { Card } from "@/shared/ui/card";

import { PasswordForm } from "./password-form";
import { ProfileForm } from "./profile-form";

/** Annotated layout of settings and account: title on the left, card on the right. */
function Section({
  title,
  children,
}: {
  title: string;
  children: React.ReactNode;
}) {
  return (
    <section
      aria-labelledby={`${title}-heading`}
      className="flex flex-col gap-4 md:flex-row"
    >
      <h2
        id={`${title}-heading`}
        className="type-heading-md md:w-(--size-layout-annotation) md:shrink-0"
      >
        {title}
      </h2>
      <Card className="md:max-w-(--size-layout-annotated-content) md:flex-1">
        {children}
      </Card>
    </section>
  );
}

/** SCR-22: name, password and sign out. */
export function AccountPage() {
  const { logout, pending } = useLogout();

  return (
    <>
      <PageHeader title={m.account.title} />
      <div className="flex flex-col gap-8">
        <Section title={m.account.dataTitle}>
          <ProfileForm />
        </Section>
        <Section title={m.account.passwordTitle}>
          <PasswordForm />
        </Section>
        <div>
          <Button onClick={logout} loading={pending} disabled={pending}>
            {pending ? m.shell.loggingOut : m.account.logout}
          </Button>
        </div>
      </div>
    </>
  );
}
