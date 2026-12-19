import * as React from "react";
import { cva, type VariantProps } from "class-variance-authority";
import { Loader2 } from "lucide-react";
import { Slot } from "radix-ui";

import { cn } from "@/shared/lib/utils";

// heights 28/32/44, 44 on every button below 768 px, radius 6, flat (no bevel)
export const buttonVariants = cva(
  "inline-flex shrink-0 items-center justify-center gap-1.5 whitespace-nowrap rounded-control border border-transparent type-button transition-colors duration-100 select-none disabled:pointer-events-none disabled:border-transparent disabled:bg-action-disabled-bg disabled:text-action-disabled-fg disabled:shadow-none aria-disabled:pointer-events-none aria-disabled:bg-action-disabled-bg aria-disabled:text-action-disabled-fg max-md:type-button-lg [&_svg]:pointer-events-none [&_svg]:size-4 [&_svg]:shrink-0",
  {
    variants: {
      variant: {
        primary:
          "bg-action-primary-bg text-action-primary-fg hover:bg-action-primary-bg-hover active:bg-action-primary-bg-active",
        secondary:
          "border-action-secondary-border bg-action-secondary-bg text-action-secondary-fg shadow-card hover:bg-action-secondary-bg-hover active:bg-action-secondary-bg-active",
        tertiary:
          "bg-action-tertiary-bg text-action-tertiary-fg hover:bg-action-tertiary-bg-hover active:bg-action-tertiary-bg-active",
        plain:
          "rounded-sm bg-transparent text-text-link hover:text-text-link-hover hover:underline",
        critical:
          "bg-action-critical-bg text-action-critical-fg hover:bg-action-critical-bg-hover active:bg-action-critical-bg-active",
        "critical-secondary":
          "border-action-critical-secondary-border bg-action-critical-secondary-bg text-action-critical-secondary-fg shadow-card hover:bg-action-critical-secondary-bg-hover active:bg-action-critical-secondary-bg-active",
      },
      size: {
        sm: "h-(--size-control-sm) px-3 max-md:h-(--size-control-lg) max-md:px-4",
        md: "h-(--size-control-md) px-3 max-md:h-(--size-control-lg) max-md:px-4",
        lg: "h-(--size-control-lg) px-4 type-button-lg",
      },
    },
    compoundVariants: [
      {
        variant: "plain",
        className: "h-auto px-0 max-md:h-auto max-md:px-0",
      },
    ],
    defaultVariants: { variant: "secondary", size: "md" },
  },
);

type ButtonProps = React.ComponentProps<"button"> &
  VariantProps<typeof buttonVariants> & {
    asChild?: boolean;
    /** Shows a spinner, keeps the width and sets aria-busy. The caller changes the label ("Salvando...") */
    loading?: boolean;
  };

export function Button({
  className,
  variant,
  size,
  asChild = false,
  loading = false,
  disabled,
  children,
  type = "button",
  ...props
}: ButtonProps) {
  const classes = cn(buttonVariants({ variant, size }), className);

  if (asChild) {
    return (
      <Slot.Root className={classes} {...props}>
        {children}
      </Slot.Root>
    );
  }

  return (
    <button
      type={type}
      className={classes}
      disabled={disabled}
      aria-busy={loading || undefined}
      {...props}
    >
      {loading ? <Loader2 className="animate-spin" aria-hidden="true" /> : null}
      {children}
    </button>
  );
}
