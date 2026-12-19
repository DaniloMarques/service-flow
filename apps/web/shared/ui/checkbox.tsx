"use client";

import * as React from "react";
import { Check } from "lucide-react";
import { Checkbox as CheckboxPrimitive } from "radix-ui";

import { cn } from "@/shared/lib/utils";

export function Checkbox({
  className,
  ...props
}: React.ComponentProps<typeof CheckboxPrimitive.Root>) {
  return (
    <CheckboxPrimitive.Root
      className={cn(
        "flex size-4 shrink-0 items-center justify-center rounded-checkbox border border-border-input bg-bg-surface-default hover:border-border-input-hover disabled:bg-bg-surface-disabled data-[state=checked]:border-control-checked data-[state=checked]:bg-control-checked",
        className,
      )}
      {...props}
    >
      <CheckboxPrimitive.Indicator>
        <Check
          className="size-3 text-control-mark"
          strokeWidth={3}
          aria-hidden="true"
        />
      </CheckboxPrimitive.Indicator>
    </CheckboxPrimitive.Root>
  );
}
