import * as React from "react";

import { cn } from "@/shared/lib/utils";

export function Label({ className, ...props }: React.ComponentProps<"label">) {
  return (
    <label
      className={cn("block type-label text-text-default", className)}
      {...props}
    />
  );
}
