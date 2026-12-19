import * as React from "react";

import { cn } from "@/shared/lib/utils";

/** Decorative placeholder: the caller wraps a group of skeletons in a `role="status"` region with a text. */
export function Skeleton({ className, ...props }: React.ComponentProps<"div">) {
  return (
    <div
      aria-hidden="true"
      className={cn(
        "animate-pulse rounded-sm bg-bg-skeleton [animation-duration:1.2s]",
        className,
      )}
      {...props}
    />
  );
}
