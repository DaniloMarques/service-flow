"use client";

import * as React from "react";
import Link from "next/link";
import { keepPreviousData, useQuery } from "@tanstack/react-query";

import { m } from "@/shared/i18n";
import {
  DataTable,
  Pagination,
  StatusBadge,
  type Column,
} from "@/shared/patterns";
import { useSession } from "@/shared/session";
import { Button } from "@/shared/ui/button";
import { Card, CardTitle } from "@/shared/ui/card";
import { Select } from "@/shared/ui/select";

import {
  listCustomerOrders,
  listTechnicianOrders,
  type TechnicianWorkOrderItem,
  type WorkOrderSummary,
} from "./api";
import {
  CustomerAndService,
  DueCell,
  NumberLink,
  ScheduledCell,
} from "./order-cells";

const PAGE_SIZES = [5, 10, 25] as const;

function useLocalPage() {
  const [page, setPage] = React.useState(1);
  const [perPage, setPerPage] = React.useState<number>(PAGE_SIZES[1]);
  return { page, perPage, setPage, setPerPage };
}

/**
 * The card "Ordens" of SCR-15 (BR-CUS-15, US-CUS-08): the orders of the customer, the newest first, with a way to the whole list. It is the
 * history of the customer, so an archived customer shows it too. The Technician never gets here (customers are not his).
 */
export function CustomerOrdersCard({ customerId }: { customerId: string }) {
  const paging = useLocalPage();
  const query = useQuery({
    queryKey: [
      "work-orders",
      "of-customer",
      customerId,
      paging.page,
      paging.perPage,
    ],
    queryFn: () =>
      listCustomerOrders(customerId, {
        page: paging.page,
        per_page: paging.perPage,
        sort: "-number",
      }),
    placeholderData: keepPreviousData,
  });

  const columns: Column<WorkOrderSummary>[] = [
    {
      key: "number",
      header: m.workOrders.colNumber,
      cell: (order) => <NumberLink order={order} />,
    },
    {
      key: "service",
      header: m.workOrders.service,
      cell: (order) => order.service.name,
    },
    {
      key: "status",
      header: m.workOrders.colStatus,
      cell: (order) => <StatusBadge status={order.status} />,
    },
    {
      key: "scheduled",
      header: m.workOrders.colScheduled,
      cell: (order) => <ScheduledCell order={order} />,
    },
    {
      key: "due",
      header: m.workOrders.colDue,
      cell: (order) => <DueCell order={order} />,
    },
  ];

  return (
    <Card
      className="flex flex-col gap-3 overflow-hidden"
      role="region"
      aria-labelledby="customer-orders-title"
    >
      <div className="flex items-center justify-between gap-2">
        <CardTitle id="customer-orders-title">
          {m.workOrders.customerCardTitle}
        </CardTitle>
        {query.data && query.data.meta.total > 0 ? (
          <Button asChild variant="plain">
            <Link href={`/work-orders?customer_id=${customerId}`}>
              {m.workOrders.seeAll}
            </Link>
          </Button>
        ) : null}
      </div>
      <div className="-mx-(--spacing-card-padding)">
        <DataTable
          caption={m.workOrders.customerCardTitle}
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
          empty={{
            title: m.workOrders.customerCardEmptyTitle,
            body: m.workOrders.customerCardEmptyBody,
          }}
          skeletonRows={3}
          mobileItem={(order) => (
            <div className="flex flex-col gap-1">
              <div className="flex items-center justify-between gap-2">
                <NumberLink order={order} />
                <StatusBadge status={order.status} />
              </div>
              <CustomerAndService
                order={{
                  ...order,
                  customer: { ...order.customer, name: order.service.name },
                }}
              />
            </div>
          )}
        />
        {query.data ? (
          <Pagination
            meta={query.data.meta}
            perPageOptions={PAGE_SIZES}
            onPageChange={paging.setPage}
            onPerPageChange={(perPage) => {
              paging.setPerPage(perPage);
              paging.setPage(1);
            }}
          />
        ) : null}
      </div>
    </Card>
  );
}

/**
 * The card "Histórico de ordens" of SCR-19 (BR-TEC-04, US-TEC-05): the orders the technician has now and those he had and lost, with the
 * `Vínculo` of each. The Technician reading his own profile sees only the current ones (the access ends with the assignment), so the filter is not offered to him.
 */
export function TechnicianOrdersCard({
  technicianId,
}: {
  technicianId: string;
}) {
  const { me } = useSession();
  const own = me.membership.role_key === "technician";
  const paging = useLocalPage();
  const [relation, setRelation] = React.useState("any");
  const query = useQuery({
    queryKey: [
      "work-orders",
      "of-technician",
      technicianId,
      relation,
      paging.page,
      paging.perPage,
    ],
    queryFn: () =>
      listTechnicianOrders(technicianId, {
        relation,
        page: paging.page,
        per_page: paging.perPage,
        sort: "-number",
      }),
    placeholderData: keepPreviousData,
  });

  const columns: Column<TechnicianWorkOrderItem>[] = [
    {
      key: "number",
      header: m.workOrders.colNumber,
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
      key: "relation",
      header: m.workOrders.colRelation,
      cell: (order) =>
        m.workOrders.relationLabel[order.relation] ?? order.relation,
    },
    {
      key: "scheduled",
      header: m.workOrders.colScheduled,
      cell: (order) => <ScheduledCell order={order} />,
    },
  ];

  return (
    <Card
      className="flex flex-col gap-3 overflow-hidden max-lg:order-2 lg:col-span-2"
      role="region"
      aria-labelledby="technician-orders-title"
    >
      <div className="flex flex-wrap items-center justify-between gap-2">
        <CardTitle id="technician-orders-title">
          {m.workOrders.technicianCardTitle}
        </CardTitle>
        {own ? null : (
          <div className="w-52 max-md:w-full">
            <Select
              aria-label={m.workOrders.relationFilter}
              value={relation}
              className="h-(--size-control-sm) max-md:h-(--size-control-lg)"
              onChange={(event) => {
                setRelation(event.target.value);
                paging.setPage(1);
              }}
            >
              <option value="any">{m.workOrders.relationAny}</option>
              <option value="current">{m.workOrders.relationCurrent}</option>
              <option value="previous">{m.workOrders.relationPrevious}</option>
            </Select>
          </div>
        )}
      </div>
      <div className="-mx-(--spacing-card-padding)">
        <DataTable
          caption={m.workOrders.technicianCardTitle}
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
          filtersActive={relation !== "any"}
          onClearFilters={() => setRelation("any")}
          empty={{
            title: m.workOrders.technicianCardEmptyTitle,
            body: m.workOrders.technicianCardEmptyBody,
          }}
          skeletonRows={3}
          mobileItem={(order) => (
            <div className="flex flex-col gap-1">
              <div className="flex items-center justify-between gap-2">
                <NumberLink order={order} />
                <StatusBadge status={order.status} />
              </div>
              <p className="type-body-md">{order.customer.name}</p>
              <p className="type-body-sm text-text-secondary">
                {m.workOrders.colRelation}:{" "}
                {m.workOrders.relationLabel[order.relation]}
              </p>
            </div>
          )}
        />
        {query.data ? (
          <Pagination
            meta={query.data.meta}
            perPageOptions={PAGE_SIZES}
            onPageChange={paging.setPage}
            onPerPageChange={(perPage) => {
              paging.setPerPage(perPage);
              paging.setPage(1);
            }}
          />
        ) : null}
      </div>
    </Card>
  );
}
