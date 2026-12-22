import * as React from "react";
import { ArrowDown, ArrowUp } from "lucide-react";

import { cn } from "@/shared/lib/utils";

// Index table: header 36 on the secondary surface, rows of 52, dividers, no side stripe

export function Table({ className, ...props }: React.ComponentProps<"table">) {
  return (
    <div className="overflow-x-auto">
      <table
        className={cn(
          "w-full border-collapse text-left type-body-sm",
          className,
        )}
        {...props}
      />
    </div>
  );
}

/** The caption names the table for assistive technology; it is visually hidden (the page title is already on screen). */
export function TableCaption({
  className,
  ...props
}: React.ComponentProps<"caption">) {
  return <caption className={cn("sr-only", className)} {...props} />;
}

export function TableHeader(props: React.ComponentProps<"thead">) {
  return <thead {...props} />;
}

export function TableBody(props: React.ComponentProps<"tbody">) {
  return <tbody {...props} />;
}

export function TableRow({ className, ...props }: React.ComponentProps<"tr">) {
  return (
    <tr
      className={cn(
        "border-b border-border-default last:border-b-0 hover:bg-bg-surface-hover",
        className,
      )}
      {...props}
    />
  );
}

export function TableCell({ className, ...props }: React.ComponentProps<"td">) {
  return <td className={cn("h-13 px-3 align-middle", className)} {...props} />;
}

type SortDirection = "ascending" | "descending";

/**
 * A column header. With `onSort` it holds a button: the whole header is the target, the direction is in `aria-sort`
 * and shown by the arrow. Without it, plain text.
 */
export function TableHead({
  className,
  children,
  sortDirection,
  onSort,
  sortLabel,
  ...props
}: React.ComponentProps<"th"> & {
  /** The current direction when this column is the sort column */
  sortDirection?: SortDirection | null;
  onSort?: () => void;
  /** Accessible name of the sort button ("Ordenar por Número") */
  sortLabel?: string;
}) {
  return (
    <th
      scope="col"
      aria-sort={onSort ? (sortDirection ?? "none") : undefined}
      className={cn(
        "h-9 border-b border-border-default bg-bg-surface-secondary px-3 text-left align-middle type-label text-text-secondary",
        className,
      )}
      {...props}
    >
      {onSort ? (
        <button
          type="button"
          onClick={onSort}
          aria-label={sortLabel}
          className="-mx-1 inline-flex items-center gap-1 rounded-sm px-1 type-label text-text-secondary hover:text-text-default"
        >
          {children}
          {sortDirection === "ascending" ? (
            <ArrowUp className="size-3.5" aria-hidden="true" />
          ) : sortDirection === "descending" ? (
            <ArrowDown className="size-3.5" aria-hidden="true" />
          ) : null}
        </button>
      ) : (
        children
      )}
    </th>
  );
}
