"use client";

import * as React from "react";
import Link from "next/link";
import { useRouter, useSearchParams } from "next/navigation";
import { keepPreviousData, useQuery } from "@tanstack/react-query";

import { ForbiddenPage } from "@/features/shell";
import { m } from "@/shared/i18n";
import {
  DataTable,
  ListCard,
  PageHeader,
  Pagination,
  PriorityLabel,
  StatusBadge,
  useListState,
  type Column,
  type ListConfig,
} from "@/shared/patterns";
import { cn } from "@/shared/lib/utils";
import { useSession } from "@/shared/session";
import { Button } from "@/shared/ui/button";
import { Select } from "@/shared/ui/select";

import { listWorkOrders, type WorkOrderSummary } from "./api";
import { BoardScreen } from "./board";
import { appliedFilterNames, FilterBar } from "./filter-bar";
import {
  CustomerAndService,
  DueCell,
  NumberLink,
  ScheduledCell,
  StatusAndPriority,
  TechnicianName,
} from "./order-cells";
import { elapsedText } from "./zoned";

export const LIST_CONFIG: ListConfig = {
  filters: [
    "search",
    "status",
    "priority",
    "technician_id",
    "customer_id",
    "service_id",
    "completed_from",
    "completed_to",
    "view",
  ],
  sorts: ["number", "priority", "scheduled_at", "due_at"],
  defaultSort: "-number",
};

const VIEWS = [
  { value: "all", label: m.workOrders.viewAll },
  { value: "overdue", label: m.workOrders.viewOverdue },
  { value: "no_due_date", label: m.workOrders.viewNoDue },
] as const;

const SORT_CHOICES = [
  { value: "-number", label: m.workOrders.sortNewest },
  { value: "number", label: m.workOrders.sortOldest },
  { value: "-priority", label: m.workOrders.sortPriority },
  { value: "scheduled_at", label: m.workOrders.sortScheduled },
  { value: "due_at", label: m.workOrders.sortDue },
] as const;

/** The tabs of SCR-08 [UX-14]: links, so each view has an address of its own and the back button works. */
function ViewTabs({ current }: { current: string }) {
  return (
    <nav
      aria-label={m.workOrders.viewsLabel}
      className="border-b border-border-default px-3"
    >
      <ul className="flex gap-4 overflow-x-auto">
        {VIEWS.map((view) => {
          const active = current === view.value;
          return (
            <li key={view.value}>
              <Link
                href={
                  view.value === "all"
                    ? "/work-orders"
                    : `/work-orders?view=${view.value}`
                }
                aria-current={active ? "page" : undefined}
                className={cn(
                  "-mb-px flex h-10 items-center border-b-2 px-1 type-button whitespace-nowrap max-md:h-11",
                  active
                    ? "border-border-selected text-text-default"
                    : "border-transparent text-text-secondary hover:text-text-default",
                )}
              >
                {view.label}
              </Link>
            </li>
          );
        })}
      </ul>
    </nav>
  );
}

function OrdersScreen() {
  const { can } = useSession();
  const list = useListState(LIST_CONFIG);
  const view = list.state.filters.view ?? "all";

  const query = useQuery({
    queryKey: ["work-orders", "list", list.apiQuery],
    queryFn: () => listWorkOrders(list.apiQuery),
    placeholderData: keepPreviousData,
  });

  const clearFilters = () =>
    list.update({
      filters: Object.fromEntries(
        appliedFilterNames(list).map((name) => [name, null]),
      ),
    });

  const columns: Column<WorkOrderSummary>[] = [
    {
      key: "number",
      header: m.workOrders.colNumber,
      sortField: "number",
      cell: (order) => <NumberLink order={order} />,
    },
    {
      key: "customer",
      header: m.workOrders.colCustomer,
      cell: (order) => <CustomerAndService order={order} />,
    },
    {
      key: "status",
      header: m.workOrders.colStatus,
      cell: (order) => <StatusBadge status={order.status} />,
    },
    {
      key: "priority",
      header: m.workOrders.colPriority,
      sortField: "priority",
      cell: (order) => <PriorityLabel priority={order.priority} />,
    },
    {
      key: "technician",
      header: m.workOrders.colTechnician,
      cell: (order) => <TechnicianName order={order} />,
    },
    {
      key: "scheduled",
      header: m.workOrders.colScheduled,
      sortField: "scheduled_at",
      cell: (order) => <ScheduledCell order={order} />,
    },
    {
      key: "due",
      header: m.workOrders.colDue,
      sortField: "due_at",
      cell: (order) => <DueCell order={order} />,
    },
  ];

  const empty =
    view === "overdue"
      ? {
          title: m.workOrders.emptyOverdueTitle,
          body: m.workOrders.emptyOverdueBody,
        }
      : view === "no_due_date"
        ? {
            title: m.workOrders.emptyNoDueTitle,
            body: m.workOrders.emptyNoDueBody,
          }
        : { title: m.workOrders.emptyTitle, body: m.workOrders.emptyBody };
  const newOrder = can("work_orders.create") ? (
    <Button asChild variant="primary">
      <Link href="/work-orders/new">{m.workOrders.newOrder}</Link>
    </Button>
  ) : null;

  return (
    <>
      <PageHeader title={m.workOrders.title}>{newOrder}</PageHeader>

      <ListCard>
        <ViewTabs current={view} />
        <FilterBar list={list} withStatus>
          <div className="ml-auto w-56 max-md:ml-0 max-md:w-full">
            <Select
              aria-label={m.workOrders.sortLabel}
              value={
                SORT_CHOICES.some((choice) => choice.value === list.state.sort)
                  ? list.state.sort
                  : ""
              }
              className="h-(--size-control-sm) max-md:h-(--size-control-lg)"
              onChange={(event) => list.update({ sort: event.target.value })}
            >
              {SORT_CHOICES.some(
                (choice) => choice.value === list.state.sort,
              ) ? null : (
                <option value="">{m.workOrders.sortLabel}</option>
              )}
              {SORT_CHOICES.map((choice) => (
                <option key={choice.value} value={choice.value}>
                  {choice.label}
                </option>
              ))}
            </Select>
          </div>
        </FilterBar>
        {query.data ? (
          <p
            className="border-t border-border-default px-3 py-2 type-body-sm text-text-secondary"
            aria-live="polite"
          >
            {m.workOrders.total(query.data.meta.total)}
          </p>
        ) : null}
        <DataTable
          caption={m.workOrders.title}
          noun={m.workOrders.noun}
          nounPlural={m.workOrders.nounPlural}
          nounGender="f"
          columns={columns}
          rows={query.data?.items}
          rowKey={(order) => order.id}
          loading={query.isPending}
          refreshing={query.isFetching && !query.isPending}
          error={query.error}
          onRetry={() => void query.refetch()}
          sort={list.state.sort}
          onSortChange={(sort) => list.update({ sort })}
          filtersActive={appliedFilterNames(list).length > 0}
          onClearFilters={clearFilters}
          empty={{ ...empty, action: newOrder ?? undefined }}
          mobileItem={(order) => <MobileOrder order={order} />}
        />
        {query.data ? (
          <Pagination
            meta={query.data.meta}
            onPageChange={(page) => list.update({ page })}
            onPerPageChange={(perPage) => list.update({ perPage })}
          />
        ) : null}
      </ListCard>
    </>
  );
}

/** One order as the item of a narrow list: number, customer and service, status, visit, technician and deadline. */
function MobileOrder({ order }: { order: WorkOrderSummary }) {
  return (
    <div className="flex flex-col gap-1">
      <div className="flex items-start justify-between gap-2">
        <NumberLink order={order} />
        <PriorityLabel priority={order.priority} />
      </div>
      <p className="type-body-md">
        {order.customer.name} · {order.service.name}
      </p>
      <p className="flex flex-wrap items-center gap-2">
        <StatusBadge status={order.status} />
        {order.is_overdue && order.due_at ? (
          <span className="type-body-sm font-medium text-text-critical">
            {m.workOrders.overdueFor(elapsedText(order.due_at))}
          </span>
        ) : null}
      </p>
      <p className="type-body-sm text-text-secondary">
        <TechnicianName order={order} />
      </p>
      <div className="type-body-sm text-text-secondary">
        <ScheduledCell order={order} />
      </div>
      <div className="type-body-sm text-text-secondary">
        <DueCell order={order} />
      </div>
      <span className="sr-only">
        <StatusAndPriority order={order} />
      </span>
    </div>
  );
}

/**
 * SCR-08 and SCR-09 (US-WO-03, US-WO-35, US-SCH-01): `/work-orders` is the list, `/work-orders?view=board` the read only board. The route is
 * for the office (`work_orders.view` with scope `all`); the Technician is taken to his own list (SCR-12, [UX-09]), and the API refuses him
 * the board anyway.
 */
export function WorkOrdersPage() {
  const { can, me } = useSession();
  const router = useRouter();
  const params = useSearchParams();
  const technician = me.membership.role_key === "technician";

  React.useEffect(() => {
    if (technician) router.replace("/my-work");
  }, [technician, router]);

  if (technician) return null;
  if (!can("work_orders.view")) return <ForbiddenPage />;
  return params.get("view") === "board" ? <BoardScreen /> : <OrdersScreen />;
}
