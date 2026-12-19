import * as React from "react";

import { cn } from "@/shared/lib/utils";

/** Title (h1, heading-lg) and the page actions, primary last. The h1 takes focus on a route change. */
export function PageHeader({
  title,
  children,
  className,
}: {
  title: string;
  children?: React.ReactNode;
  className?: string;
}) {
  return (
    <div
      className={cn(
        "mb-4 flex flex-wrap items-center justify-between gap-2",
        className,
      )}
    >
      <h1 tabIndex={-1} className="type-heading-lg outline-none">
        {title}
      </h1>
      {children ? (
        <div className="flex items-center gap-2">{children}</div>
      ) : null}
    </div>
  );
}
