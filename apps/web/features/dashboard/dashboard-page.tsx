"use client";

import * as React from "react";
import Link from "next/link";
import { keepPreviousData, useQuery } from "@tanstack/react-query";

import { ForbiddenPage } from "@/features/shell";
import { m } from "@/shared/i18n";
import {
  errorMessage,
  LoadingRegion,
  useDelayedFlag,
  PageHeader,
  useListState,
  type ListConfig,
} from "@/shared/patterns";
import { useSession } from "@/shared/session";
import { Alert } from "@/shared/ui/alert";
import { Button } from "@/shared/ui/button";
import { Skeleton } from "@/shared/ui/skeleton";

import { getDashboard, isEmpty, type DashboardQuery } from "./api";
import { DashboardFilters } from "./filters";
import { IndicatorCard } from "./indicator-card";
import type { SharedFilters } from "./links";
import { OverdueCard } from "./overdue-card";
import { isValidPeriod, periodFor, todayIn, type PeriodKey } from "./period";
import { StatusBars } from "./status-bars";

export const DASHBOARD_CONFIG: ListConfig = {
  filters: ["period", "from", "to", "technician_id", "service_id", "priority"],
  sorts: [],
  defaultSort: "",
};

function Loading() {
  return (
    <LoadingRegion label={m.dashboard.loading} className="flex flex-col gap-4">
      <Skeleton className="h-32 w-full" />
      <div className="grid grid-cols-2 gap-4 max-md:grid-cols-1">
        <Skeleton className="h-52 w-full" />
        <Skeleton className="h-52 w-full" />
      </div>
    </LoadingRegion>
  );
}

function updatedTime(generatedAt: string, timeZone: string): string {
  return new Date(generatedAt).toLocaleTimeString("pt-BR", {
    hour: "2-digit",
    minute: "2-digit",
    timeZone,
  });
}

function DashboardScreen() {
  const { me, can } = useSession();
  const technician = me.membership.role_key === "technician";
  const timeZone = me.company.timezone;
  const list = useListState(DASHBOARD_CONFIG);
  const chosen = list.state.filters;
  const key = (chosen.period as PeriodKey | undefined) ?? "this_month";

  const today = todayIn(timeZone);
  const period = periodFor(key, today, { from: chosen.from, to: chosen.to });
  const validPeriod = isValidPeriod(period);

  // The Technician has no technician filter: a stray one in the URL is not sent (the API answers 403 to it)
  const shared: SharedFilters = {
    technician_id: technician ? undefined : chosen.technician_id,
    service_id: chosen.service_id,
    priority: chosen.priority,
  };
  const request: DashboardQuery = {
    from: period.from,
    to: period.to,
    ...Object.fromEntries(
      Object.entries(shared).filter(([, value]) => Boolean(value)),
    ),
  };

  const query = useQuery({
    queryKey: ["dashboard", request],
    queryFn: () => getDashboard(request),
    enabled: validPeriod,
    placeholderData: keepPreviousData,
    // The panel is read on arrival and by the button; a refetch on every focus would also be the first to meet an expired session
    refetchOnWindowFocus: false,
    staleTime: 30_000,
  });
  const data = query.data;
  // A fast answer never flashes a skeleton, and the page the server renders has none
  const showLoading = useDelayedFlag(query.isPending && validPeriod);

  return (
    <>
      <PageHeader
        title={technician ? m.dashboard.titleTechnician : m.dashboard.title}
      >
        {data ? (
          <span className="type-body-sm text-text-secondary">
            {m.dashboard.updatedAt(updatedTime(data.generated_at, timeZone))}
          </span>
        ) : null}
      </PageHeader>

      <DashboardFilters
        list={list}
        withTechnician={!technician}
        customPeriodInvalid={!validPeriod}
      />
      {!validPeriod ? (
        <Alert tone="warning" role="alert" className="mb-4">
          {m.dashboard.periodError}
        </Alert>
      ) : null}

      {query.error ? (
        <Alert
          tone="critical"
          role="alert"
          title={m.dashboard.error}
          className="mb-4"
        >
          {errorMessage(query.error)}
          <div className="mt-2">
            <Button size="sm" onClick={() => void query.refetch()}>
              {m.dashboard.retry}
            </Button>
          </div>
        </Alert>
      ) : null}

      {query.isPending && validPeriod ? (
        showLoading ? (
          <Loading />
        ) : null
      ) : data ? (
        isEmpty(data) && data.overdue.without_due_date_total === 0 ? (
          <div className="px-6 py-12 text-center">
            <h2 className="type-heading-md">
              {technician
                ? m.dashboard.emptyTechnicianTitle
                : m.dashboard.emptyTitle}
            </h2>
            <p className="mt-1 type-body-md text-text-secondary">
              {technician
                ? m.dashboard.emptyTechnicianBody
                : m.dashboard.emptyBody}
            </p>
            {!technician && can("work_orders.create") ? (
              <Button asChild variant="primary" className="mt-4">
                <Link href="/work-orders/new">{m.dashboard.newOrder}</Link>
              </Button>
            ) : null}
          </div>
        ) : (
          <div className="flex flex-col gap-4">
            <IndicatorCard data={data} filters={shared} links={!technician} />
            <div className="grid grid-cols-2 gap-4 max-md:grid-cols-1">
              <OverdueCard
                data={data}
                filters={shared}
                listLink={!technician}
              />
              <StatusBars data={data} filters={shared} links={!technician} />
            </div>
          </div>
        )
      ) : null}
    </>
  );
}

/** SCR-07 (US-DSH-01 to 05): the panel of the office and the summary of the Technician, in one call of `GET /dashboard`. The Customer has no access. */
export function DashboardPage() {
  const { can } = useSession();
  return can("dashboard.view") ? <DashboardScreen /> : <ForbiddenPage />;
}
