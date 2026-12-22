"use client";

import * as React from "react";

import { ApiError } from "@/shared/api-client";
import { m } from "@/shared/i18n";
import { cn } from "@/shared/lib/utils";
import { Alert } from "@/shared/ui/alert";
import { Button } from "@/shared/ui/button";
import { Card } from "@/shared/ui/card";
import { Skeleton } from "@/shared/ui/skeleton";
import {
  Table,
  TableBody,
  TableCaption,
  TableCell,
  TableHead,
  TableHeader,
  TableRow,
} from "@/shared/ui/table";

import { errorMessage } from "./error-message";
import { nextSort, sortDirection } from "./list-params";
import { LoadingRegion, useDelayedFlag } from "./loading-region";

export type Column<T> = {
  key: string;
  header: string;
  cell: (row: T) => React.ReactNode;
  /** The `sort` field this column orders by (as in the contract); without it the header is plain text */
  sortField?: string;
  className?: string;
};

export type DataTableProps<T> = {
  /** Names the table for assistive technology ("Lista de ordens") */
  caption: string;
  /** "ordem", "cliente": the substantive of the list, for the sentences of the states */
  noun: string;
  nounPlural: string;
  /** Grammatical gender of the noun, for "Nenhuma ordem" and "Nenhum cliente" */
  nounGender?: "m" | "f";
  columns: readonly Column<T>[];
  /** Undefined while the first page has not arrived */
  rows: readonly T[] | undefined;
  rowKey: (row: T) => string;
  /** The same row for a narrow screen: a stacked item instead of the table */
  mobileItem?: (row: T) => React.ReactNode;
  loading: boolean;
  /** The next page is being fetched: the table stays, marked busy */
  refreshing?: boolean;
  error?: unknown;
  onRetry?: () => void;
  /** Current `sort` ("field" or "-field") and the way to change it */
  sort?: string;
  onSortChange?: (sort: string) => void;
  filtersActive?: boolean;
  onClearFilters?: () => void;
  /** First use of the list: title, one sentence and, with permission, the one button */
  empty: { title: string; body: string; action?: React.ReactNode };
  /** Rows of the skeleton */
  skeletonRows?: number;
};

/** The card of a list: no padding, so that the toolbar, the table and the footer reach the edges. */
export function ListCard({ className, ...props }: React.ComponentProps<"div">) {
  return <Card className={cn("overflow-hidden p-0", className)} {...props} />;
}

function Skeletons({ rows, columns }: { rows: number; columns: number }) {
  return (
    <div className="divide-y divide-border-default">
      {Array.from({ length: rows }, (_, row) => (
        <div key={row} className="flex h-13 items-center gap-6 px-3">
          {Array.from({ length: columns }, (_, column) => (
            <Skeleton
              key={column}
              className={cn(
                "h-3",
                column === 0 ? "w-24" : "w-32 max-md:hidden",
              )}
            />
          ))}
        </div>
      ))}
    </div>
  );
}

/**
 * The body of a list card: header, rows and the four states: loading
 * (a skeleton after 300 ms, `role="status"`), error (banner with "Tentar novamente"), empty (the first use) and no result
 * of the filters ("Nenhum cliente com esses filtros" and "Limpar filtros"). The toolbar and the footer are siblings in the
 * same card, so they stay on screen in every state.
 */
export function DataTable<T>({
  caption,
  noun,
  nounPlural,
  nounGender = "m",
  columns,
  rows,
  rowKey,
  mobileItem,
  loading,
  refreshing = false,
  error,
  onRetry,
  sort,
  onSortChange,
  filtersActive = false,
  onClearFilters,
  empty,
  skeletonRows = 8,
}: DataTableProps<T>) {
  const showSkeleton = useDelayedFlag(loading);

  if (loading) {
    return (
      <LoadingRegion label={m.list.loading(nounPlural)}>
        {showSkeleton ? (
          <Skeletons rows={skeletonRows} columns={columns.length} />
        ) : (
          <div className="h-13" />
        )}
      </LoadingRegion>
    );
  }

  if (error) {
    const requestId = error instanceof ApiError ? error.requestId : null;
    return (
      <div className="p-3">
        <Alert
          tone="critical"
          role="alert"
          title={m.list.errorTitle(nounPlural)}
        >
          {errorMessage(error)}
          {requestId ? ` ${m.problems.requestCode}: ${requestId}` : ""}
          {onRetry ? (
            <div className="mt-2">
              <Button size="sm" onClick={onRetry}>
                {m.common.retry}
              </Button>
            </div>
          ) : null}
        </Alert>
      </div>
    );
  }

  if (!rows || rows.length === 0) {
    return filtersActive ? (
      <div className="px-6 py-12 text-center">
        <h2 className="type-heading-md">
          {m.list.noResultsTitle(noun, nounGender)}
        </h2>
        <p className="mt-1 type-body-md text-text-secondary">
          {m.list.noResultsBody}
        </p>
        {onClearFilters ? (
          <div className="mt-3">
            <Button onClick={onClearFilters}>{m.list.clearFilters}</Button>
          </div>
        ) : null}
        <p role="status" className="sr-only">
          {m.list.results(0)}
        </p>
      </div>
    ) : (
      <div className="px-6 py-12 text-center">
        <h2 className="type-heading-md">{empty.title}</h2>
        <p className="mt-1 type-body-md text-text-secondary">{empty.body}</p>
        {empty.action ? <div className="mt-3">{empty.action}</div> : null}
      </div>
    );
  }

  return (
    <div aria-busy={refreshing || undefined}>
      <div className={cn(mobileItem && "max-md:hidden")}>
        <Table>
          <TableCaption>{caption}</TableCaption>
          <TableHeader>
            <TableRow className="hover:bg-transparent">
              {columns.map((column) => {
                const field = column.sortField;
                return (
                  <TableHead
                    key={column.key}
                    className={column.className}
                    sortDirection={
                      field && sort ? sortDirection(sort, field) : null
                    }
                    onSort={
                      field && sort !== undefined && onSortChange
                        ? () => onSortChange(nextSort(sort, field))
                        : undefined
                    }
                    sortLabel={field ? m.list.sortBy(column.header) : undefined}
                  >
                    {column.header}
                  </TableHead>
                );
              })}
            </TableRow>
          </TableHeader>
          <TableBody>
            {rows.map((row) => (
              <TableRow key={rowKey(row)}>
                {columns.map((column) => (
                  <TableCell key={column.key} className={column.className}>
                    {column.cell(row)}
                  </TableCell>
                ))}
              </TableRow>
            ))}
          </TableBody>
        </Table>
      </div>
      {mobileItem ? (
        <ul className="divide-y divide-border-default md:hidden">
          {rows.map((row) => (
            <li key={rowKey(row)} className="px-4 py-3">
              {mobileItem(row)}
            </li>
          ))}
        </ul>
      ) : null}
    </div>
  );
}
