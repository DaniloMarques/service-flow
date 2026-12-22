"use client";

import * as React from "react";
import Link from "next/link";
import { useSearchParams } from "next/navigation";
import { useQuery } from "@tanstack/react-query";

import { ForbiddenPage } from "@/features/shell";
import { m } from "@/shared/i18n";
import {
  errorMessage,
  LoadingRegion,
  PageHeader,
  PriorityLabel,
  StatusBadge,
} from "@/shared/patterns";
import { cn } from "@/shared/lib/utils";
import { useSession } from "@/shared/session";
import { Alert } from "@/shared/ui/alert";
import { Button } from "@/shared/ui/button";
import { Skeleton } from "@/shared/ui/skeleton";

import { listWorkOrders, type WorkOrderSummary } from "./api";
import { dayOf, elapsedText, instantToZoned } from "./zoned";

type Group = { key: string; title: string; orders: WorkOrderSummary[] };

/**
 * The active orders in the groups of SCR-12 [UX-09]: the one in progress on top, then today, the next days, the ones that wait, and the ones
 * without a date. An order scheduled before today and not started is in "Hoje": it is the one that needs the attention first.
 */
export function groupOrders(
  orders: readonly WorkOrderSummary[],
  timeZone: string,
  now: Date = new Date(),
): Group[] {
  const today = dayOf(now.toISOString(), timeZone);
  const groups: Group[] = [
    { key: "in_progress", title: m.workOrders.groupInProgress, orders: [] },
    { key: "today", title: m.workOrders.groupToday, orders: [] },
    { key: "next", title: m.workOrders.groupNext, orders: [] },
    { key: "waiting", title: m.workOrders.groupWaiting, orders: [] },
    { key: "no_date", title: m.workOrders.groupNoDate, orders: [] },
  ];
  const into = (key: string) =>
    groups.find((group) => group.key === key)!.orders;

  for (const order of orders) {
    if (order.status === "in_progress") into("in_progress").push(order);
    else if (order.status === "waiting") into("waiting").push(order);
    else if (!order.scheduled_at) into("no_date").push(order);
    else if (dayOf(order.scheduled_at, timeZone) <= today)
      into("today").push(order);
    else into("next").push(order);
  }
  return groups.filter((group) => group.orders.length > 0);
}

function OrderCard({
  order,
  today,
  timeZone,
}: {
  order: WorkOrderSummary;
  today: string;
  timeZone: string;
}) {
  const when = order.scheduled_at
    ? instantToZoned(order.scheduled_at, timeZone)
    : null;
  const time = when
    ? when.date === today
      ? when.time
      : `${when.date.slice(8, 10)}/${when.date.slice(5, 7)} ${when.time}`
    : null;
  const street = [order.address.street, order.address.number]
    .filter(Boolean)
    .join(", ");

  return (
    <li>
      <Link
        href={`/work-orders/${order.id}`}
        className="flex min-h-11 flex-col gap-1 rounded-card border border-border-default bg-bg-surface-default p-4 shadow-card hover:bg-bg-surface-hover"
      >
        <span className="flex items-center justify-between gap-2">
          <span className="flex flex-wrap items-center gap-2">
            <StatusBadge status={order.status} />
            {order.priority === "high" || order.priority === "urgent" ? (
              <PriorityLabel priority={order.priority} />
            ) : null}
          </span>
          {time ? (
            <span className="type-body-md font-medium">{time}</span>
          ) : null}
        </span>
        <span className="type-heading-sm">{order.customer.name}</span>
        <span className="type-body-md">{street}</span>
        <span className="type-body-sm text-text-secondary">
          {order.service.name} · {order.number}
        </span>
        {order.is_overdue && order.due_at ? (
          <span className="type-body-sm font-medium text-text-critical">
            {m.workOrders.overdueFor(elapsedText(order.due_at))}
          </span>
        ) : null}
      </Link>
    </li>
  );
}

function Cards({ groups, timeZone }: { groups: Group[]; timeZone: string }) {
  const today = dayOf(new Date().toISOString(), timeZone);
  return (
    <div className="flex flex-col gap-6">
      {groups.map((group) => (
        <section
          key={group.key}
          aria-labelledby={`group-${group.key}`}
          className="flex flex-col gap-2"
        >
          <h2 id={`group-${group.key}`} className="type-heading-sm">
            {group.title}
          </h2>
          <ul className="flex flex-col gap-2">
            {group.orders.map((order) => (
              <OrderCard
                key={order.id}
                order={order}
                today={today}
                timeZone={timeZone}
              />
            ))}
          </ul>
        </section>
      ))}
    </div>
  );
}

function Skeletons() {
  return (
    <LoadingRegion label={m.list.loading(m.workOrders.nounPlural)}>
      <div className="flex flex-col gap-2">
        {[0, 1, 2].map((item) => (
          <Skeleton key={item} className="h-28 w-full" />
        ))}
      </div>
    </LoadingRegion>
  );
}

function MyWorkScreen() {
  const { me } = useSession();
  const timeZone = me.company.timezone;
  const completed = useSearchParams().get("tab") === "completed";
  const query = useQuery({
    queryKey: ["work-orders", "mine", completed ? "completed" : "active"],
    queryFn: () =>
      listWorkOrders({
        view: completed ? "completed" : "active",
        per_page: 100,
        sort: completed ? "-status_changed_at" : "scheduled_at",
      }),
    refetchOnWindowFocus: true,
  });

  const orders = query.data?.items;
  const groups = React.useMemo(
    () =>
      orders
        ? completed
          ? orders.length > 0
            ? [
                {
                  key: "done",
                  title: m.workOrders.tabCompleted,
                  orders: [...orders],
                },
              ]
            : []
          : groupOrders(orders, timeZone)
        : [],
    [orders, completed, timeZone],
  );
  const updatedAt = query.dataUpdatedAt
    ? new Date(query.dataUpdatedAt).toLocaleTimeString("pt-BR", {
        hour: "2-digit",
        minute: "2-digit",
        timeZone,
      })
    : null;

  return (
    <>
      <PageHeader title={m.workOrders.myWorkTitle} />
      <nav
        aria-label={m.workOrders.tabsLabel}
        className="mb-4 border-b border-border-default"
      >
        <ul className="flex gap-4">
          {[
            {
              href: "/my-work",
              label: m.workOrders.tabActive,
              current: !completed,
            },
            {
              href: "/my-work?tab=completed",
              label: m.workOrders.tabCompleted,
              current: completed,
            },
          ].map((tab) => (
            <li key={tab.href}>
              <Link
                href={tab.href}
                aria-current={tab.current ? "page" : undefined}
                className={cn(
                  "-mb-px flex h-11 items-center border-b-2 px-1 type-button",
                  tab.current
                    ? "border-border-selected text-text-default"
                    : "border-transparent text-text-secondary hover:text-text-default",
                )}
              >
                {tab.label}
              </Link>
            </li>
          ))}
        </ul>
      </nav>

      {query.error ? (
        <Alert
          tone="critical"
          role="alert"
          title={m.workOrders.myError}
          className="mb-4"
        >
          {errorMessage(query.error)}
          <div className="mt-2">
            <Button size="sm" onClick={() => void query.refetch()}>
              {m.workOrders.myRetry}
            </Button>
          </div>
          {updatedAt ? (
            <p className="mt-2 type-body-sm">
              {m.workOrders.myUpdatedAt(updatedAt)}
            </p>
          ) : null}
        </Alert>
      ) : null}

      {query.isPending ? (
        <Skeletons />
      ) : groups.length === 0 ? (
        query.error ? null : (
          <div className="px-6 py-12 text-center">
            <h2 className="type-heading-md">
              {completed
                ? m.workOrders.myEmptyDoneTitle
                : m.workOrders.myEmptyTitle}
            </h2>
            <p className="mt-1 type-body-md text-text-secondary">
              {completed
                ? m.workOrders.myEmptyDoneBody
                : m.workOrders.myEmptyBody}
            </p>
          </div>
        )
      ) : (
        <Cards groups={groups} timeZone={timeZone} />
      )}

      {!query.isPending ? (
        <div className="mt-6">
          <Button
            variant="secondary"
            loading={query.isFetching}
            onClick={() => void query.refetch()}
          >
            {m.workOrders.myRefresh}
          </Button>
        </div>
      ) : null}
    </>
  );
}

/** SCR-12 (US-WO-05, US-SEC-06): the orders of the Technician, mobile first. The API lists only the ones that are his now; the office has the list SCR-08 instead. */
export function MyWorkPage() {
  const { me } = useSession();
  return me.membership.role_key === "technician" ? (
    <MyWorkScreen />
  ) : (
    <ForbiddenPage />
  );
}
