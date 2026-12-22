"use client";

import * as React from "react";

import type { Schemas } from "@/shared/api-client";
import { m } from "@/shared/i18n";
import { Button } from "@/shared/ui/button";
import { Select } from "@/shared/ui/select";

import { DEFAULT_PER_PAGE_OPTIONS } from "./list-params";

/**
 * Footer of an offset list: "1–25 de 132" on the left, "Por página" and Anterior/Próxima on the
 * right. The range sits in a polite live region so a change of page is announced; nothing is shown for an empty list.
 */
export function Pagination({
  meta,
  onPageChange,
  onPerPageChange,
  perPageOptions = DEFAULT_PER_PAGE_OPTIONS,
}: {
  meta: Schemas["PageMeta"];
  onPageChange: (page: number) => void;
  onPerPageChange: (perPage: number) => void;
  perPageOptions?: readonly number[];
}) {
  const selectId = React.useId();
  if (meta.total === 0) return null;

  const first = meta.page <= 1;
  const last = meta.page >= meta.last_page;

  return (
    <nav
      aria-label={m.list.pagination}
      className="flex min-h-13 flex-wrap items-center justify-between gap-3 border-t border-border-default px-3 py-2 type-body-sm"
    >
      <p aria-live="polite">
        {meta.from != null && meta.to != null
          ? m.list.range(meta.from, meta.to, meta.total)
          : m.list.results(meta.total)}
        <span className="sr-only">
          {" "}
          {m.list.page(meta.page, meta.last_page)}
        </span>
      </p>
      <div className="flex items-center gap-3">
        <label htmlFor={selectId} className="type-label text-text-secondary">
          {m.list.perPage}
        </label>
        <div className="w-20">
          <Select
            id={selectId}
            value={meta.per_page}
            onChange={(event) => onPerPageChange(Number(event.target.value))}
            className="h-(--size-control-sm) max-md:h-(--size-control-lg)"
          >
            {perPageOptions.map((option) => (
              <option key={option} value={option}>
                {option}
              </option>
            ))}
          </Select>
        </div>
        <Button
          size="sm"
          disabled={first}
          onClick={() => onPageChange(meta.page - 1)}
        >
          {m.list.previous}
        </Button>
        <Button
          size="sm"
          disabled={last}
          onClick={() => onPageChange(meta.page + 1)}
        >
          {m.list.next}
        </Button>
      </div>
    </nav>
  );
}

/** Footer of a cursor list (timeline, comments): "Carregar mais" while there is more, nothing when there is not. */
export function LoadMore({
  hasMore,
  loading,
  onLoadMore,
}: {
  hasMore: boolean;
  loading: boolean;
  onLoadMore: () => void;
}) {
  if (!hasMore) return null;

  return (
    <div className="flex justify-center border-t border-border-default p-3">
      <Button
        size="sm"
        loading={loading}
        disabled={loading}
        onClick={onLoadMore}
      >
        {loading ? m.list.loadingMore : m.list.loadMore}
      </Button>
    </div>
  );
}
