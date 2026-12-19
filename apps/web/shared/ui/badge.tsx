import * as React from "react";
import { cva, type VariantProps } from "class-variance-authority";

import { cn } from "@/shared/lib/utils";

// height 20, radius 6, padding 0 8, no border; the text always says the state
const badgeVariants = cva(
  "inline-flex h-5 items-center rounded-badge px-(--spacing-badge-inline) type-badge whitespace-nowrap",
  {
    variants: {
      tone: {
        neutral: "bg-badge-neutral-bg type-badge-neutral-fg",
        info: "bg-badge-info-bg type-badge-info-fg",
        success: "bg-badge-success-bg type-badge-success-fg",
        attention: "bg-badge-attention-bg type-badge-attention-fg",
        warning: "bg-badge-warning-bg type-badge-warning-fg",
        critical: "bg-badge-critical-bg type-badge-critical-fg",
      },
    },
    defaultVariants: { tone: "neutral" },
  },
);

export function Badge({
  className,
  tone,
  ...props
}: React.ComponentProps<"span"> & VariantProps<typeof badgeVariants>) {
  return <span className={cn(badgeVariants({ tone }), className)} {...props} />;
}
