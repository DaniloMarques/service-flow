"use client";

import * as React from "react";
import { useQuery } from "@tanstack/react-query";
import { ListFilter } from "lucide-react";

import { fetchPage } from "@/shared/api-client";
import { m } from "@/shared/i18n";
import { FilterMenu, type useListState } from "@/shared/patterns";
import { Button } from "@/shared/ui/button";
import { Input } from "@/shared/ui/input";
import { Select } from "@/shared/ui/select";

import { PERIODS, type PeriodKey } from "./period";

type List = ReturnType<typeof useListState>;

const PRIORITIES = ["low", "normal", "high", "urgent"] as const;

const csv = (value: string | undefined): string[] =>
  value ? value.split(",").filter(Boolean) : [];

const PERIOD_LABELS: Record<PeriodKey, string> = {
  this_month: m.dashboard.periodThisMonth,
  last_month: m.dashboard.periodLastMonth,
  last_7: m.dashboard.periodLast7,
  last_30: m.dashboard.periodLast30,
  custom: m.dashboard.periodCustom,
};

/** The filters the panel has in the URL: the period, the technician (office only), the service and the priorities. */
export const FILTER_NAMES = [
  "period",
  "from",
  "to",
  "technician_id",
  "service_id",
  "priority",
] as const;

export function activeFilterCount(list: List): number {
  const filters = list.state.filters;
  return (
    (filters.period && filters.period !== "this_month" ? 1 : 0) +
    (filters.technician_id ? 1 : 0) +
    (filters.service_id ? 1 : 0) +
    csv(filters.priority).length
  );
}

/**
 * SCR-07 filters: the period, the technician, the service and the priority. The Technician has no technician filter (the API answers 403
 * to it). Below 768 the row is behind "Filtros (n)". Everything is in the URL, so the panel can be shared and the back button works.
 */
export function DashboardFilters({
  list,
  withTechnician,
  customPeriodInvalid,
}: {
  list: List;
  withTechnician: boolean;
  customPeriodInvalid: boolean;
}) {
  const filters = list.state.filters;
  const [open, setOpen] = React.useState(false);
  const period = (filters.period as PeriodKey | undefined) ?? "this_month";
  const count = activeFilterCount(list);

  const technicians = useQuery({
    queryKey: ["dashboard", "technicians"],
    queryFn: async () =>
      (
        await fetchPage("/technicians", {
          query: { per_page: 100, sort: "name" },
        })
      ).items,
    enabled: withTechnician,
    staleTime: 5 * 60_000,
  });
  const services = useQuery({
    queryKey: ["dashboard", "services"],
    queryFn: async () =>
      (await fetchPage("/services", { query: { per_page: 100, sort: "name" } }))
        .items,
    staleTime: 5 * 60_000,
  });

  const set = (patch: Record<string, string | null>) =>
    list.update({ filters: patch });

  return (
    <section aria-label={m.dashboard.filtersLabel} className="mb-4">
      <div className="md:hidden">
        <Button
          variant="secondary"
          aria-expanded={open}
          aria-controls="dashboard-filters"
          onClick={() => setOpen((value) => !value)}
        >
          <ListFilter aria-hidden="true" />
          {m.dashboard.filtersToggle(count)}
        </Button>
      </div>
      <div
        id="dashboard-filters"
        className={`${open ? "flex" : "hidden"} flex-wrap items-end gap-2 max-md:mt-2 max-md:flex-col max-md:items-stretch md:flex`}
      >
        <label className="flex flex-col gap-1 type-body-sm text-text-secondary max-md:w-full md:w-44">
          {m.dashboard.period}
          <Select
            value={period}
            className="h-(--size-control-sm) max-md:h-(--size-control-lg)"
            onChange={(event) =>
              set({
                period:
                  event.target.value === "this_month"
                    ? null
                    : event.target.value,
                from: null,
                to: null,
              })
            }
          >
            {PERIODS.map((key) => (
              <option key={key} value={key}>
                {PERIOD_LABELS[key]}
              </option>
            ))}
          </Select>
        </label>
        {period === "custom" ? (
          <>
            <label className="flex flex-col gap-1 type-body-sm text-text-secondary">
              {m.dashboard.periodFrom}
              <Input
                type="date"
                value={filters.from ?? ""}
                aria-invalid={customPeriodInvalid || undefined}
                className="h-(--size-control-sm) max-md:h-(--size-control-lg)"
                onChange={(event) => set({ from: event.target.value || null })}
              />
            </label>
            <label className="flex flex-col gap-1 type-body-sm text-text-secondary">
              {m.dashboard.periodTo}
              <Input
                type="date"
                value={filters.to ?? ""}
                aria-invalid={customPeriodInvalid || undefined}
                className="h-(--size-control-sm) max-md:h-(--size-control-lg)"
                onChange={(event) => set({ to: event.target.value || null })}
              />
            </label>
          </>
        ) : null}
        {withTechnician ? (
          <label className="flex flex-col gap-1 type-body-sm text-text-secondary max-md:w-full md:w-48">
            {m.dashboard.technicianLabel}
            <Select
              value={filters.technician_id ?? ""}
              className="h-(--size-control-sm) max-md:h-(--size-control-lg)"
              onChange={(event) =>
                set({ technician_id: event.target.value || null })
              }
            >
              <option value="">{m.dashboard.technicianAll}</option>
              {technicians.data?.map((technician) => (
                <option key={technician.id} value={technician.id}>
                  {technician.name}
                </option>
              ))}
            </Select>
          </label>
        ) : null}
        <label className="flex flex-col gap-1 type-body-sm text-text-secondary max-md:w-full md:w-52">
          {m.dashboard.serviceLabel}
          <Select
            value={filters.service_id ?? ""}
            className="h-(--size-control-sm) max-md:h-(--size-control-lg)"
            onChange={(event) =>
              set({ service_id: event.target.value || null })
            }
          >
            <option value="">{m.dashboard.serviceAll}</option>
            {services.data?.map((service) => (
              <option key={service.id} value={service.id}>
                {service.name}
              </option>
            ))}
          </Select>
        </label>
        <FilterMenu
          label={m.dashboard.priorityLabel}
          options={PRIORITIES.map((priority) => ({
            value: priority,
            label: m.priority[priority],
          }))}
          selected={csv(filters.priority)}
          onChange={(selected) => set({ priority: selected.join(",") || null })}
        />
        {count > 0 ? (
          <Button
            variant="tertiary"
            size="sm"
            onClick={() =>
              set(Object.fromEntries(FILTER_NAMES.map((name) => [name, null])))
            }
          >
            {m.dashboard.clearFilters}
          </Button>
        ) : null}
      </div>
    </section>
  );
}
