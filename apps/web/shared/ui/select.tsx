import * as React from "react";
import { ChevronDown } from "lucide-react";

import { cn } from "@/shared/lib/utils";

import { controlClasses } from "./input";

/**
 * Select for four or more options. It is the native element on purpose: keyboard, screen
 * readers and the mobile picker work without code of ours. The chevron is decoration over the right edge.
 */
export function Select({
  className,
  children,
  ...props
}: React.ComponentProps<"select">) {
  return (
    <span className="relative block">
      <select
        className={cn(controlClasses, "appearance-none pr-9", className)}
        {...props}
      >
        {children}
      </select>
      <ChevronDown
        className="pointer-events-none absolute top-1/2 right-3 size-4 -translate-y-1/2 text-icon-default"
        aria-hidden="true"
      />
    </span>
  );
}
