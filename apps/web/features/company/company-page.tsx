"use client";

import * as React from "react";
import { zodResolver } from "@hookform/resolvers/zod";
import { useMutation, useQuery, useQueryClient } from "@tanstack/react-query";
import { useForm, useWatch } from "react-hook-form";

import { ForbiddenPage } from "@/features/shell";
import { ApiError } from "@/shared/api-client";
import { m } from "@/shared/i18n";
import {
  errorMessage,
  FormFeedback,
  LoadingRegion,
  PageHeader,
  useBlocked,
  useFormFeedback,
} from "@/shared/patterns";
import { useSession } from "@/shared/session";
import { Alert } from "@/shared/ui/alert";
import { Button } from "@/shared/ui/button";
import { Card } from "@/shared/ui/card";
import { FormField } from "@/shared/ui/form-field";
import { Input } from "@/shared/ui/input";
import { Select } from "@/shared/ui/select";
import { Skeleton } from "@/shared/ui/skeleton";
import { useToast } from "@/shared/ui/toast";

import { getCompany, updateCompany, type Company } from "./api";
import { LogoCard } from "./logo-card";
import { CURRENCIES, TIMEZONES } from "./options";
import { companySchema, type CompanyValues } from "./schemas";

const QUERY_KEY = ["company"] as const;

/** Annotated layout of settings: the title on the left, the card on the right. */
function Section({
  title,
  hint,
  children,
}: {
  title: string;
  hint?: string;
  children: React.ReactNode;
}) {
  const id = React.useId();
  return (
    <section aria-labelledby={id} className="flex flex-col gap-4 md:flex-row">
      <div className="md:w-(--size-layout-annotation) md:shrink-0">
        <h2 id={id} className="type-heading-md">
          {title}
        </h2>
        {hint ? (
          <p className="type-body-sm text-text-secondary">{hint}</p>
        ) : null}
      </div>
      <Card className="flex flex-col gap-4 md:max-w-(--size-layout-annotated-content) md:flex-1">
        {children}
      </Card>
    </section>
  );
}

function toValues(company: Company): CompanyValues {
  return {
    name: company.name,
    phone: company.phone ?? "",
    address: company.address ?? "",
    locale: company.locale as CompanyValues["locale"],
    currency_code: company.currency_code,
    timezone: company.timezone,
  };
}

function CompanyForm({
  company,
  onSaved,
}: {
  company: Company;
  onSaved: (company: Company) => void;
}) {
  const { can } = useSession();
  const canEdit = can("company.settings");
  const toast = useToast();
  const queryClient = useQueryClient();
  const form = useForm<CompanyValues>({
    resolver: zodResolver(companySchema),
    defaultValues: toValues(company),
    mode: "onBlur",
    reValidateMode: "onChange",
  });
  const feedback = useFormFeedback(form, {
    name: m.company.name,
    phone: m.company.phone,
    address: m.company.address,
    locale: m.company.locale,
    currency_code: m.company.currency,
    timezone: m.company.timezone,
  });
  const blocked = useBlocked(feedback.problem);
  const mutation = useMutation({ mutationFn: updateCompany });

  const onSubmit = form.handleSubmit(async (values) => {
    feedback.setProblem(null);
    try {
      const next = await mutation.mutateAsync({
        name: values.name,
        phone: values.phone === "" ? null : values.phone,
        address: values.address === "" ? null : values.address,
        locale: values.locale,
        currency_code: values.currency_code,
        timezone: values.timezone,
      });
      onSaved(next);
      form.reset(toValues(next));
      // The shell and every date read the company of the session: it is read again once, now that it changed
      void queryClient.invalidateQueries({ queryKey: ["session", "me"] });
      toast.show(m.company.saved);
    } catch (error) {
      if (error instanceof ApiError && error.code === "currency_locked") {
        feedback.setProblem({
          kind: "custom",
          title: m.company.currencyLocked,
        });
        feedback.requestFocus();
      } else {
        feedback.applyApiError(error);
      }
    }
  }, feedback.requestFocus);

  const timezones = TIMEZONES.some((zone) => zone.id === company.timezone)
    ? TIMEZONES
    : [...TIMEZONES, { id: company.timezone, label: company.timezone }];
  const currencies = CURRENCIES.some((c) => c.code === company.currency_code)
    ? CURRENCIES
    : [
        ...CURRENCIES,
        { code: company.currency_code, label: company.currency_code },
      ];
  const timezoneChanged =
    useWatch({ control: form.control, name: "timezone" }) !== company.timezone;

  return (
    <form onSubmit={onSubmit} noValidate className="flex flex-col gap-8">
      <FormFeedback
        feedback={feedback}
        onReload={() => window.location.reload()}
      />

      <Section title={m.company.identity}>
        <FormField
          label={m.company.name}
          error={form.formState.errors.name?.message}
        >
          {(control) => (
            <Input
              autoComplete="organization"
              disabled={!canEdit}
              {...control}
              {...form.register("name")}
            />
          )}
        </FormField>
        <LogoCard company={company} canEdit={canEdit} onChanged={onSaved} />
      </Section>

      <Section title={m.company.contact}>
        <FormField
          label={m.company.phone}
          optional
          error={form.formState.errors.phone?.message}
        >
          {(control) => (
            <Input
              type="tel"
              autoComplete="tel"
              disabled={!canEdit}
              {...control}
              {...form.register("phone")}
            />
          )}
        </FormField>
        <FormField
          label={m.company.address}
          optional
          error={form.formState.errors.address?.message}
        >
          {(control) => (
            <Input
              autoComplete="street-address"
              disabled={!canEdit}
              {...control}
              {...form.register("address")}
            />
          )}
        </FormField>
      </Section>

      <Section title={m.company.regional} hint={m.company.regionalHint}>
        <FormField
          label={m.company.locale}
          error={form.formState.errors.locale?.message}
        >
          {(control) => (
            <Select
              disabled={!canEdit}
              {...control}
              {...form.register("locale")}
            >
              {Object.entries(m.company.locales).map(([value, label]) => (
                <option key={value} value={value}>
                  {label}
                </option>
              ))}
            </Select>
          )}
        </FormField>
        <FormField
          label={m.company.currency}
          hint={company.currency_locked ? m.company.currencyLocked : undefined}
          error={form.formState.errors.currency_code?.message}
        >
          {(control) => (
            <Select
              disabled={!canEdit || company.currency_locked}
              {...control}
              {...form.register("currency_code")}
            >
              {currencies.map((currency) => (
                <option key={currency.code} value={currency.code}>
                  {currency.label}
                </option>
              ))}
            </Select>
          )}
        </FormField>
        <FormField
          label={m.company.timezone}
          hint={timezoneChanged ? m.company.timezoneHint : undefined}
          error={form.formState.errors.timezone?.message}
        >
          {(control) => (
            <Select
              disabled={!canEdit}
              {...control}
              {...form.register("timezone")}
            >
              {timezones.map((zone) => (
                <option key={zone.id} value={zone.id}>
                  {zone.label}
                </option>
              ))}
            </Select>
          )}
        </FormField>
      </Section>

      {canEdit ? (
        <div className="flex justify-end">
          <Button
            type="submit"
            variant="primary"
            loading={mutation.isPending}
            disabled={mutation.isPending || blocked}
          >
            {mutation.isPending ? m.company.saving : m.company.save}
          </Button>
        </div>
      ) : null}
    </form>
  );
}

/**
 * SCR-21 (US-TEN-04, US-NOT-02): identity, contact and regional data of the company, the logo, and the warning when e-mail is a
 * demonstration. Owner and Administrator edit; the API refuses everybody else, and the route is closed to them by the page.
 */
function CompanyScreen() {
  const queryClient = useQueryClient();
  const company = useQuery({ queryKey: QUERY_KEY, queryFn: getCompany });

  const setCompany = React.useCallback(
    (next: Company) => queryClient.setQueryData(QUERY_KEY, next),
    [queryClient],
  );

  return (
    <>
      <PageHeader title={m.company.title} />

      {company.isPending ? (
        <LoadingRegion label={m.company.title} className="flex flex-col gap-4">
          <Skeleton className="h-24 w-full" />
          <Skeleton className="h-40 w-full" />
        </LoadingRegion>
      ) : company.isError ? (
        <Alert tone="critical" role="alert" title={m.company.loadFailed}>
          {errorMessage(company.error)}
          <div className="mt-2">
            <Button size="sm" onClick={() => void company.refetch()}>
              {m.common.retry}
            </Button>
          </div>
        </Alert>
      ) : (
        <div className="flex flex-col gap-6">
          {company.data.email_delivery_mode === "demo" ? (
            <Alert tone="warning" title={m.company.demoTitle}>
              {m.company.demoBody}
            </Alert>
          ) : null}
          <CompanyForm company={company.data} onSaved={setCompany} />
        </div>
      )}
    </>
  );
}

/** The route is for company.settings (Owner and Administrator); anyone else sees SCR-24. The API refuses them anyway. */
export function CompanyPage() {
  const { can } = useSession();
  return can("company.settings") ? <CompanyScreen /> : <ForbiddenPage />;
}
