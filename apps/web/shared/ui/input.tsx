import * as React from "react";

import { cn } from "@/shared/lib/utils";

// 32 px (44 below 768), radius 6, border.input, 16 px text below 768 (no iOS zoom)
export const controlClasses =
  "h-(--size-control-md) w-full rounded-control border border-border-input bg-bg-surface-default px-3 type-body-md text-text-default hover:border-border-input-hover aria-[invalid=true]:border-border-critical disabled:border-border-input disabled:bg-bg-surface-disabled disabled:text-text-disabled max-md:h-(--size-control-lg) max-md:type-body-lg";

export function Input({
  className,
  type = "text",
  ...props
}: React.ComponentProps<"input">) {
  return (
    <input type={type} className={cn(controlClasses, className)} {...props} />
  );
}
