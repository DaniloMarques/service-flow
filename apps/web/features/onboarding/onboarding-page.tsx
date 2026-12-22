"use client";

import * as React from "react";
import Link from "next/link";
import { useQuery } from "@tanstack/react-query";
import { Check } from "lucide-react";

import { ForbiddenPage } from "@/features/shell";
import { m } from "@/shared/i18n";
import { errorMessage, LoadingRegion, PageHeader } from "@/shared/patterns";
import { useSession } from "@/shared/session";
import { Alert } from "@/shared/ui/alert";
import { Badge } from "@/shared/ui/badge";
import { Button } from "@/shared/ui/button";
import { Card } from "@/shared/ui/card";
import { Skeleton } from "@/shared/ui/skeleton";

import { getOnboarding } from "./api";

type StepKey = "company_profile" | "team" | "services" | "first_customer";

// The screen where each step is done (SCR-21, SCR-20 with the invitation, SCR-17, SCR-14). The wireframe puts the forms inside
// the steps; here each step opens the screen that owns it, and the checklist is derived from what exists (UX-02, LAC-02).
const DESTINATIONS: Record<StepKey, string> = {
  company_profile: "/settings/company",
  team: "/settings/users",
  services: "/services",
  first_customer: "/customers",
};

const TEXTS: Record<StepKey, { title: string; body: string; action: string }> =
  {
    company_profile: {
      title: m.onboarding.company_profile,
      body: m.onboarding.company_profileBody,
      action: m.onboarding.company_profileAction,
    },
    team: {
      title: m.onboarding.team,
      body: m.onboarding.teamBody,
      action: m.onboarding.teamAction,
    },
    services: {
      title: m.onboarding.services,
      body: m.onboarding.servicesBody,
      action: m.onboarding.servicesAction,
    },
    first_customer: {
      title: m.onboarding.first_customer,
      body: m.onboarding.first_customerBody,
      action: m.onboarding.first_customerAction,
    },
  };

/**
 * SCR-06 (UX-02): the setup checklist of the company. The four steps and whether each is done come from the API, derived from
 * the data that exists, so a step done on its own screen is done here too. "Fazer depois" leaves for the dashboard and nothing is
 * stored. Owner and Administrator only.
 */
function OnboardingScreen() {
  const { me } = useSession();
  const query = useQuery({
    queryKey: ["onboarding"],
    queryFn: getOnboarding,
    staleTime: 0,
  });

  return (
    <>
      <PageHeader title={m.onboarding.title(me.company.name)}>
        <Button asChild variant="tertiary">
          <Link href="/dashboard">{m.onboarding.later}</Link>
        </Button>
      </PageHeader>

      <p className="mb-4 type-body-md text-text-secondary">
        {m.onboarding.intro}
      </p>

      {query.isPending ? (
        <LoadingRegion
          label={m.onboarding.stepsLabel}
          className="flex flex-col gap-3"
        >
          {[0, 1, 2, 3].map((index) => (
            <Skeleton key={index} className="h-16 w-full" />
          ))}
        </LoadingRegion>
      ) : query.isError ? (
        <Alert tone="critical" role="alert" title={m.onboarding.loadFailed}>
          {errorMessage(query.error)}
          <div className="mt-2">
            <Button size="sm" onClick={() => void query.refetch()}>
              {m.common.retry}
            </Button>
          </div>
        </Alert>
      ) : (
        <div className="flex flex-col gap-4">
          {query.data.completed ? (
            <Alert tone="success" title={m.onboarding.completedTitle}>
              {m.onboarding.completedBody}
              <div className="mt-2">
                <Button asChild variant="primary" size="sm">
                  <Link href="/dashboard">{m.onboarding.goToDashboard}</Link>
                </Button>
              </div>
            </Alert>
          ) : null}
          <ol
            aria-label={m.onboarding.stepsLabel}
            className="flex flex-col gap-3"
          >
            {query.data.steps.map((step, index) => {
              const key = step.key as StepKey;
              const text = TEXTS[key];
              // The first step that is not done is the one the person is on
              const current =
                !step.done &&
                query.data.steps.findIndex((candidate) => !candidate.done) ===
                  index;
              return (
                <li key={step.key} aria-current={current ? "step" : undefined}>
                  <Card className="flex flex-wrap items-center justify-between gap-3">
                    <div className="flex min-w-0 items-start gap-3">
                      <span
                        aria-hidden="true"
                        className="mt-0.5 flex size-6 shrink-0 items-center justify-center rounded-full border border-border-secondary type-label"
                      >
                        {step.done ? (
                          <Check className="text-icon-success size-4" />
                        ) : (
                          index + 1
                        )}
                      </span>
                      <div className="min-w-0">
                        <h2 className="type-heading-sm">{text.title}</h2>
                        <p className="type-body-md text-text-secondary">
                          {text.body}
                        </p>
                        <p className="sr-only">
                          {m.onboarding.stepOf(
                            index + 1,
                            query.data.steps.length,
                          )}
                        </p>
                      </div>
                    </div>
                    <div className="flex items-center gap-3">
                      <Badge tone={step.done ? "success" : "neutral"}>
                        {step.done ? m.onboarding.done : m.onboarding.todo}
                      </Badge>
                      <Button
                        asChild
                        variant={current ? "primary" : "secondary"}
                      >
                        <Link href={DESTINATIONS[key]}>{text.action}</Link>
                      </Button>
                    </div>
                  </Card>
                </li>
              );
            })}
          </ol>
        </div>
      )}
    </>
  );
}

/** The route is for company.settings (Owner, and Administrator who resumes it); the others see SCR-24. */
export function OnboardingPage() {
  const { can } = useSession();
  return can("company.settings") ? <OnboardingScreen /> : <ForbiddenPage />;
}
