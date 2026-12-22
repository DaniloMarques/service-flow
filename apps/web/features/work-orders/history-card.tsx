"use client";

import * as React from "react";
import { useInfiniteQuery } from "@tanstack/react-query";

import { m } from "@/shared/i18n";
import { DateTime, errorMessage, LoadingRegion } from "@/shared/patterns";
import { useSession } from "@/shared/session";
import { Alert } from "@/shared/ui/alert";
import { Button } from "@/shared/ui/button";
import { Card, CardTitle } from "@/shared/ui/card";
import { Skeleton } from "@/shared/ui/skeleton";

import { buildTimeline } from "./timeline";
import { listHistory } from "./workflow-api";

/**
 * The history of the order (SCR-10, US-WO-33): who did what and when, newest first, from the status history and the events of the audit log
 * together, by cursor ("Carregar mais eventos"). Financial differences come only for who may see them: the API leaves them out. It is its own card,
 * so a failure here does not take the page down.
 */
export function HistoryCard({
  orderId,
  collapsible = false,
}: {
  orderId: string;
  /** The field variant (SCR-13) keeps it behind a button */
  collapsible?: boolean;
}) {
  const { me } = useSession();
  const [shown, setShown] = React.useState(!collapsible);
  const query = useInfiniteQuery({
    queryKey: ["work-orders", "history", orderId],
    queryFn: ({ pageParam }) => listHistory(orderId, pageParam),
    initialPageParam: null as string | null,
    getNextPageParam: (last) => last.nextCursor,
    enabled: shown,
  });

  const entries = React.useMemo(
    () => query.data?.pages.flatMap((page) => page.items) ?? [],
    [query.data],
  );
  const items = React.useMemo(
    () => buildTimeline(entries, me.company.timezone),
    [entries, me.company.timezone],
  );

  if (!shown)
    return (
      <Button
        variant="secondary"
        className="w-full"
        onClick={() => setShown(true)}
      >
        {m.workflow.historyShow}
      </Button>
    );

  return (
    <Card
      role="region"
      aria-labelledby="history-title"
      className="flex flex-col gap-3"
    >
      <CardTitle id="history-title">{m.workflow.historyTitle}</CardTitle>

      {query.isPending ? (
        <LoadingRegion label={m.workflow.historyLoading}>
          <div className="flex flex-col gap-3">
            {[0, 1, 2].map((item) => (
              <Skeleton key={item} className="h-10 w-full" />
            ))}
          </div>
        </LoadingRegion>
      ) : query.error ? (
        <Alert tone="critical" role="alert" title={m.workflow.historyError}>
          {errorMessage(query.error)}
          <div className="mt-2">
            <Button size="sm" onClick={() => void query.refetch()}>
              {m.common.retry}
            </Button>
          </div>
        </Alert>
      ) : items.length === 0 ? (
        <p className="type-body-md text-text-secondary">
          {m.workflow.historyEmpty}
        </p>
      ) : (
        <>
          <ol className="flex flex-col">
            {items.map((item, index) => (
              <li key={item.id} className="relative flex gap-3 pb-4 last:pb-0">
                <span
                  aria-hidden="true"
                  className="mt-1.5 size-2 shrink-0 rounded-full bg-icon-default"
                />
                {index < items.length - 1 ? (
                  <span
                    aria-hidden="true"
                    className="absolute top-4 bottom-0 left-[3px] w-px bg-border-default"
                  />
                ) : null}
                <div className="flex min-w-0 flex-col">
                  <span className="type-body-md [overflow-wrap:anywhere]">
                    {item.text}
                  </span>
                  {item.details.map((line) => (
                    <span
                      key={line}
                      className="type-body-sm [overflow-wrap:anywhere] text-text-secondary"
                    >
                      {line}
                    </span>
                  ))}
                  <DateTime
                    value={item.at}
                    style="sentence"
                    className="type-body-sm text-text-secondary"
                  />
                </div>
              </li>
            ))}
          </ol>
          {query.hasNextPage ? (
            <Button
              variant="secondary"
              loading={query.isFetchingNextPage}
              onClick={() => void query.fetchNextPage()}
            >
              {query.isFetchingNextPage
                ? m.list.loadingMore
                : m.workflow.historyMore}
            </Button>
          ) : null}
        </>
      )}
    </Card>
  );
}
