"use client";

import * as React from "react";
import { useQuery } from "@tanstack/react-query";

import { m } from "@/shared/i18n";
import {
  FilterChips,
  FilterMenu,
  SearchField,
  type FilterChip,
  type useListState,
} from "@/shared/patterns";
import { Select } from "@/shared/ui/select";

import {
  getCustomerName,
  listActiveServices,
  listActiveTechnicians,
  ORDER_STATUSES,
  PRIORITIES,
} from "./api";
import { CustomerCombobox, type ChosenCustomer } from "./customer-combobox";

type List = ReturnType<typeof useListState>;

/** "2026-12-01" as "01/12/2026". */
const formatDay = (date: string): string => date.split("-").reverse().join("/");

const csv = (value: string | undefined): string[] =>
  value ? value.split(",").filter(Boolean) : [];

/** What the list shows besides the view: the filters that are in the URL, so "Limpar filtros" keeps the tab and the board. */
export function appliedFilterNames(list: List): string[] {
  return Object.keys(list.state.filters).filter((name) => name !== "view");
}

/**
 * The toolbar of SCR-08 and SCR-09: the search, the status (the list only: the board has a column for each),
 * the priority, the technician and the customer, and the chips of what is applied. `children` goes at the end of the row (the order of the
 * list, the "closed and cancelled" box of the board). Every filter lives in the URL.
 */
export function FilterBar({
  list,
  withStatus,
  children,
}: {
  list: List;
  withStatus: boolean;
  children?: React.ReactNode;
}) {
  const filters = list.state.filters;
  const statuses = csv(filters.status);
  const priorities = csv(filters.priority);

  const technicians = useQuery({
    queryKey: ["work-orders", "technicians"],
    queryFn: listActiveTechnicians,
    staleTime: 5 * 60_000,
  });
  const name = useQuery({
    queryKey: ["customer-name", filters.customer_id],
    queryFn: () => getCustomerName(filters.customer_id as string),
    enabled: Boolean(filters.customer_id),
    staleTime: 5 * 60_000,
  });
  // The service and the period of completion come from the cells of the dashboard (SCR-07): they are chips, not controls of the bar
  const services = useQuery({
    queryKey: ["work-orders", "services"],
    queryFn: listActiveServices,
    enabled: Boolean(filters.service_id),
    staleTime: 5 * 60_000,
  });
  const serviceName = services.data?.find(
    (item) => item.id === filters.service_id,
  )?.name;
  const [picked, setPicked] = React.useState<ChosenCustomer | null>(null);
  const customer: ChosenCustomer | null = filters.customer_id
    ? {
        id: filters.customer_id,
        name:
          picked?.id === filters.customer_id ? picked.name : (name.data ?? ""),
      }
    : null;
  const technicianName = technicians.data?.find(
    (item) => item.id === filters.technician_id,
  )?.name;

  const clear = () =>
    list.update({
      filters: Object.fromEntries(
        appliedFilterNames(list).map((filter) => [filter, null]),
      ),
    });

  const chips: FilterChip[] = [
    ...(filters.search
      ? [{ key: "search", label: m.workOrders.chipSearch(filters.search) }]
      : []),
    ...statuses.map((status) => ({
      key: `status:${status}`,
      label: m.workOrders.chipStatus(
        m.status[status as keyof typeof m.status] ?? status,
      ),
    })),
    ...priorities.map((priority) => ({
      key: `priority:${priority}`,
      label: m.workOrders.chipPriority(
        m.priority[priority as keyof typeof m.priority] ?? priority,
      ),
    })),
    ...(filters.technician_id
      ? [
          {
            key: "technician_id",
            label: m.workOrders.chipTechnician(technicianName ?? "..."),
          },
        ]
      : []),
    ...(filters.service_id
      ? [
          {
            key: "service_id",
            label: m.workOrders.chipService(serviceName ?? "..."),
          },
        ]
      : []),
    ...(filters.completed_from || filters.completed_to
      ? [
          {
            key: "completed",
            label: m.workOrders.chipCompleted(
              filters.completed_from
                ? formatDay(filters.completed_from)
                : "...",
              filters.completed_to ? formatDay(filters.completed_to) : "...",
            ),
          },
        ]
      : []),
    ...(filters.customer_id
      ? [
          {
            key: "customer_id",
            label: m.workOrders.chipCustomer(name.data ?? "..."),
          },
        ]
      : []),
  ];

  const removeChip = (key: string) => {
    const [filter, value] = key.split(":");
    if (filter === "status" || filter === "priority") {
      const rest = csv(filters[filter]).filter((item) => item !== value);
      list.update({
        filters: { [filter]: rest.length ? rest.join(",") : null },
      });
    } else if (filter === "completed") {
      list.update({ filters: { completed_from: null, completed_to: null } });
    } else {
      list.update({ filters: { [filter as string]: null } });
    }
  };

  return (
    <>
      <div className="flex flex-wrap items-center gap-2 p-3">
        <SearchField
          label={m.workOrders.searchLabel}
          placeholder={m.workOrders.search}
          value={filters.search ?? ""}
          onSearch={(value) => list.update({ filters: { search: value } })}
        />
        {withStatus ? (
          <FilterMenu
            label={m.workOrders.filterStatus}
            options={ORDER_STATUSES.map((status) => ({
              value: status,
              label: m.status[status],
            }))}
            selected={statuses}
            onChange={(selected) =>
              list.update({ filters: { status: selected.join(",") || null } })
            }
          />
        ) : null}
        <FilterMenu
          label={m.workOrders.filterPriority}
          options={PRIORITIES.map((priority) => ({
            value: priority,
            label: m.priority[priority],
          }))}
          selected={priorities}
          onChange={(selected) =>
            list.update({ filters: { priority: selected.join(",") || null } })
          }
        />
        <div className="w-44 max-md:w-full">
          <Select
            aria-label={m.workOrders.filterTechnician}
            value={filters.technician_id ?? ""}
            className="h-(--size-control-sm) max-md:h-(--size-control-lg)"
            onChange={(event) =>
              list.update({ filters: { technician_id: event.target.value } })
            }
          >
            <option value="">{m.workOrders.technicianAll}</option>
            {technicians.data?.map((technician) => (
              <option key={technician.id} value={technician.id}>
                {technician.name}
              </option>
            ))}
          </Select>
        </div>
        <div className="w-52 max-md:w-full">
          <CustomerCombobox
            label={m.workOrders.customerFilterLabel}
            placeholder={m.workOrders.customerFilterPlaceholder}
            value={customer}
            className="[&_input]:h-(--size-control-sm) max-md:[&_input]:h-(--size-control-lg)"
            onChange={(chosen) => {
              setPicked(chosen);
              list.update({ filters: { customer_id: chosen?.id ?? null } });
            }}
          />
        </div>
        {children}
      </div>
      <FilterChips chips={chips} onRemove={removeChip} onClear={clear} />
    </>
  );
}
