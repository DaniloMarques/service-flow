"use client";

import * as React from "react";
import Link from "next/link";
import { useMutation, useQuery, useQueryClient } from "@tanstack/react-query";

import { m } from "@/shared/i18n";
import {
  DateTime,
  errorMessage,
  ListCard,
  LoadingRegion,
  PageHeader,
  PriorityLabel,
  useListState,
  type ListConfig,
} from "@/shared/patterns";
import { cn } from "@/shared/lib/utils";
import { useSession } from "@/shared/session";
import { Alert } from "@/shared/ui/alert";
import { Button } from "@/shared/ui/button";
import { Select } from "@/shared/ui/select";
import { Skeleton } from "@/shared/ui/skeleton";

import {
  getBoard,
  getBoardColumn,
  getWorkOrder,
  type BoardColumn,
  type Query,
  type WorkOrder,
  type WorkOrderSummary,
} from "./api";
import { planOffice } from "./actions";
import { appliedFilterNames, FilterBar } from "./filter-bar";
import {
  ActionFailure,
  useOrderWorkflow,
  WorkflowDialogs,
} from "./order-actions";
import type { ActionName } from "./workflow-api";
import { elapsedText } from "./zoned";

const BOARD_CONFIG: ListConfig = {
  filters: [
    "search",
    "priority",
    "technician_id",
    "customer_id",
    "view",
    "include_closed",
  ],
  sorts: ["number"],
  defaultSort: "number",
};

const LIMIT = 25;

/**
 * A card of the board: white, with no color of the column and no side stripe. The priority shows only when it is High
 * (bold text) or Urgent (the one badge), the visit when there is one, and "Atrasada" in words. The content is one link to the order, and
 * below it the next action the person may take (SCR-09); there is no drag and drop.
 */
function Card({ order }: { order: WorkOrderSummary }) {
  return (
    <li className="rounded-card border border-border-default bg-bg-surface-default p-3 shadow-card">
      <Link
        href={`/work-orders/${order.id}`}
        aria-label={m.workOrders.openOrder(order.number)}
        className="flex flex-col gap-1 rounded-control outline-offset-2"
      >
        <span className="flex items-start justify-between gap-2">
          <span className="font-medium text-text-link">{order.number}</span>
          {order.priority === "high" || order.priority === "urgent" ? (
            <PriorityLabel priority={order.priority} />
          ) : null}
        </span>
        <span className="type-body-md">{order.customer.name}</span>
        <span className="type-body-sm text-text-secondary">
          {order.service.name}
        </span>
        {order.scheduled_at ? (
          <span className="type-body-sm text-text-secondary">
            <DateTime value={order.scheduled_at} />
            {" · "}
            {m.workOrders.minutes(order.estimated_duration_minutes)}
          </span>
        ) : null}
        {order.technician ? (
          <span className="type-body-sm text-text-secondary">
            {order.technician.name}
          </span>
        ) : null}
        {order.is_overdue && order.due_at ? (
          <span className="type-body-sm font-medium text-text-critical">
            {m.workOrders.overdueFor(elapsedText(order.due_at))}
          </span>
        ) : null}
      </Link>
      <CardAction order={order} />
    </li>
  );
}

/**
 * The one button of the card: the primary action of the order (none while it is being executed), opening the same dialog of the detail.
 * The dialogs need the whole order, which is read when the button is pressed.
 */
function CardAction({ order }: { order: WorkOrderSummary }) {
  const queryClient = useQueryClient();
  const [attempt, setAttempt] = React.useState(0);
  const load = useMutation({
    mutationFn: () =>
      queryClient.fetchQuery({
        queryKey: ["work-orders", "detail", order.id],
        queryFn: () => getWorkOrder(order.id),
        staleTime: 0,
      }),
    onSuccess: () => setAttempt((count) => count + 1),
  });
  const action =
    order.status === "in_progress"
      ? null
      : planOffice(order.status, order.allowed_actions).primary;
  if (!action) return null;

  return (
    <div className="mt-2 flex flex-col gap-2">
      <Button
        size="sm"
        className="w-full max-md:h-11"
        loading={load.isPending}
        disabled={load.isPending}
        aria-label={m.workOrders.cardAction(
          m.workflow.action[action] ?? action,
          order.number,
        )}
        onClick={() => load.mutate()}
      >
        {m.workflow.action[action]}
      </Button>
      {load.error ? (
        <Alert tone="critical" role="alert">
          {errorMessage(load.error)}
        </Alert>
      ) : null}
      {load.data && attempt > 0 ? (
        <CardWorkflow key={attempt} order={load.data} action={action} />
      ) : null}
    </div>
  );
}

function CardWorkflow({
  order,
  action,
}: {
  order: WorkOrder;
  action: ActionName;
}) {
  const workflow = useOrderWorkflow(order);
  const chosen = React.useRef(false);
  const { choose } = workflow;

  React.useEffect(() => {
    if (chosen.current) return;
    chosen.current = true;
    choose(action);
  }, [action, choose]);

  return (
    <>
      <ActionFailure workflow={workflow} />
      <WorkflowDialogs workflow={workflow} />
    </>
  );
}

/** One column: the cards the board brought, and "Carregar mais" for the next ones of the same status by cursor (the filters repeated). */
function Column({
  column,
  query,
  hiddenOnMobile,
}: {
  column: BoardColumn;
  query: Query;
  hiddenOnMobile: boolean;
}) {
  const [loaded, setMore] = React.useState<{
    of: BoardColumn;
    items: WorkOrderSummary[];
    cursor: string | null;
  } | null>(null);
  // Pages loaded before the board was read again (after an action) are dropped: a card may have changed column
  const more = loaded?.of === column ? loaded : null;
  const items = [...column.items, ...(more?.items ?? [])];
  const cursor = more ? more.cursor : column.next_cursor;
  const label = m.status[column.status];

  const load = useMutation({
    mutationFn: () =>
      getBoardColumn(column.status, {
        ...query,
        limit: LIMIT,
        cursor: cursor as string,
      }),
    onSuccess: (page) =>
      setMore({
        of: column,
        items: [...(more?.items ?? []), ...page.items],
        cursor: page.nextCursor,
      }),
  });
  const headingId = React.useId();

  return (
    <section
      aria-labelledby={headingId}
      className={cn(
        "flex w-64 shrink-0 flex-col gap-2 max-md:w-full",
        hiddenOnMobile && "max-md:hidden",
      )}
    >
      <h2 id={headingId} className="type-heading-sm">
        {m.workOrders.columnTitle(label, column.total)}
      </h2>
      {items.length === 0 ? (
        <p className="rounded-card border border-dashed border-border-default p-3 type-body-sm text-text-secondary">
          {m.workOrders.columnEmpty}
        </p>
      ) : (
        <ul className="flex flex-col gap-2">
          {items.map((order) => (
            <Card key={order.id} order={order} />
          ))}
        </ul>
      )}
      {load.error ? (
        <Alert tone="critical" role="alert">
          {m.workOrders.columnError} {errorMessage(load.error)}
        </Alert>
      ) : null}
      {cursor ? (
        <Button
          size="sm"
          loading={load.isPending}
          disabled={load.isPending}
          aria-label={m.workOrders.loadMoreOf(label)}
          onClick={() => load.mutate()}
        >
          {load.isPending ? m.list.loadingMore : m.list.loadMore}
        </Button>
      ) : null}
    </section>
  );
}

function BoardSkeleton() {
  return (
    <LoadingRegion label={m.workOrders.loadingBoard}>
      <div className="flex gap-4 overflow-x-auto">
        {Array.from({ length: 6 }, (_, index) => (
          <div
            key={index}
            className="flex w-64 shrink-0 flex-col gap-2 max-md:w-full"
          >
            <Skeleton className="h-5 w-32" />
            <Skeleton className="h-24 w-full" />
            <Skeleton className="h-24 w-full" />
          </div>
        ))}
      </div>
    </LoadingRegion>
  );
}

/**
 * SCR-09 (US-WO-03, criterion 6): the board, read only. One column per status with its total, filters equal to the list, "Mostrar fechadas
 * e canceladas" for the last two columns. On a narrow screen one column at a time, chosen by a select above (no sideways scroll needed).
 */
export function BoardScreen() {
  const { can } = useSession();
  const list = useListState(BOARD_CONFIG);
  const filters = list.state.filters;
  const includeClosed = filters.include_closed === "true";
  const [shown, setShown] = React.useState("open");

  // The filters of the board: the ones of the list that a column understands, and whether to add closed and cancelled
  const query: Query = {
    ...Object.fromEntries(
      Object.entries(filters).filter(
        ([name]) => !["view", "include_closed"].includes(name),
      ),
    ),
    ...(includeClosed ? { include_closed: true } : {}),
  };
  const board = useQuery({
    queryKey: ["work-orders", "board", query],
    queryFn: () => getBoard({ ...query, limit: LIMIT }),
  });

  const columns = board.data ?? [];
  const mobileColumn = columns.some((column) => column.status === shown)
    ? shown
    : "open";

  return (
    <>
      <PageHeader title={m.workOrders.title}>
        {can("work_orders.create") ? (
          <Button asChild variant="primary">
            <Link href="/work-orders/new">{m.workOrders.newOrder}</Link>
          </Button>
        ) : null}
      </PageHeader>

      <ListCard className="mb-4">
        <nav
          aria-label={m.workOrders.viewsLabel}
          className="border-b border-border-default px-3"
        >
          <ul className="flex gap-4">
            <li>
              <Link
                href="/work-orders"
                className="-mb-px flex h-10 items-center border-b-2 border-transparent px-1 type-button text-text-secondary hover:text-text-default max-md:h-11"
              >
                {m.workOrders.title}
              </Link>
            </li>
            <li>
              <Link
                href="/work-orders?view=board"
                aria-current="page"
                className="-mb-px flex h-10 items-center border-b-2 border-border-selected px-1 type-button max-md:h-11"
              >
                {m.workOrders.viewBoard}
              </Link>
            </li>
          </ul>
        </nav>
        <FilterBar list={list} withStatus={false}>
          <label className="flex items-center gap-2 type-body-md max-md:min-h-11">
            <input
              type="checkbox"
              className="size-4"
              checked={includeClosed}
              onChange={(event) =>
                list.update({
                  filters: {
                    include_closed: event.target.checked ? "true" : null,
                  },
                })
              }
            />
            {m.workOrders.showClosed}
          </label>
          <div className="w-44 md:hidden">
            <Select
              aria-label={m.workOrders.column}
              value={mobileColumn}
              onChange={(event) => setShown(event.target.value)}
              className="h-(--size-control-lg)"
            >
              {columns.map((column) => (
                <option key={column.status} value={column.status}>
                  {m.workOrders.columnTitle(
                    m.status[column.status],
                    column.total,
                  )}
                </option>
              ))}
            </Select>
          </div>
        </FilterBar>
        <p className="border-t border-border-default px-3 py-2 type-body-sm text-text-secondary">
          {m.workOrders.boardHint}
        </p>
      </ListCard>

      {board.isPending ? (
        <BoardSkeleton />
      ) : board.error ? (
        <Alert tone="critical" role="alert" title={m.workOrders.boardError}>
          {errorMessage(board.error)}
          <div className="mt-2">
            <Button size="sm" onClick={() => void board.refetch()}>
              {m.common.retry}
            </Button>
          </div>
        </Alert>
      ) : (
        <div
          className="flex gap-4 overflow-x-auto pb-2"
          data-filters={appliedFilterNames(list).length}
        >
          {columns.map((column) => (
            <Column
              key={`${column.status}:${JSON.stringify(query)}`}
              column={column}
              query={query}
              hiddenOnMobile={column.status !== mobileColumn}
            />
          ))}
        </div>
      )}
    </>
  );
}
