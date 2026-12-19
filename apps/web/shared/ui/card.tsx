import * as React from "react";

import { cn } from "@/shared/lib/utils";

export function Card({ className, ...props }: React.ComponentProps<"div">) {
  return (
    <div
      className={cn(
        "rounded-card border border-border-default bg-bg-surface-default p-card-padding shadow-card",
        className,
      )}
      {...props}
    />
  );
}

export function CardTitle({ className, ...props }: React.ComponentProps<"h2">) {
  return <h2 className={cn("type-heading-md", className)} {...props} />;
}
