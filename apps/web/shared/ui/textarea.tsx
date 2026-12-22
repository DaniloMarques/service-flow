import * as React from "react";

import { cn } from "@/shared/lib/utils";

import { controlClasses } from "./input";

// minimum height 96, padding 8 12
export function Textarea({
  className,
  rows = 4,
  ...props
}: React.ComponentProps<"textarea">) {
  return (
    <textarea
      rows={rows}
      className={cn(
        controlClasses,
        "h-auto min-h-24 resize-y py-2 max-md:h-auto",
        className,
      )}
      {...props}
    />
  );
}
