import * as React from "react";
import { cva, type VariantProps } from "class-variance-authority";
import { CircleAlert, CircleCheck, Info, TriangleAlert } from "lucide-react";

import { cn } from "@/shared/lib/utils";

// Banner: 1 px border on the four sides, tone background, icon 20, title heading-sm
const alertVariants = cva(
  "flex gap-3 rounded-card border px-4 py-3 type-body-md",
  {
    variants: {
      tone: {
        info: "border-banner-info-border bg-banner-info-bg text-banner-info-fg",
        success:
          "border-banner-success-border bg-banner-success-bg text-banner-success-fg",
        warning:
          "border-banner-warning-border bg-banner-warning-bg text-banner-warning-fg",
        critical:
          "border-banner-critical-border bg-banner-critical-bg text-banner-critical-fg",
      },
    },
    defaultVariants: { tone: "info" },
  },
);

const icons = {
  info: { Icon: Info, className: "text-banner-info-icon" },
  success: { Icon: CircleCheck, className: "text-banner-success-icon" },
  warning: { Icon: TriangleAlert, className: "text-banner-warning-icon" },
  critical: { Icon: CircleAlert, className: "text-banner-critical-icon" },
} as const;

type AlertProps = Omit<React.ComponentProps<"div">, "title"> &
  VariantProps<typeof alertVariants> & { title?: React.ReactNode };

/** `role="status"` for information, `role="alert"` for a new error (the caller chooses with the role prop). */
export function Alert({
  tone = "info",
  title,
  className,
  children,
  role,
  ...props
}: AlertProps) {
  const resolved = tone ?? "info";
  const { Icon, className: iconClass } = icons[resolved];

  return (
    <div
      role={role ?? (resolved === "critical" ? "alert" : "status")}
      className={cn(alertVariants({ tone }), className)}
      {...props}
    >
      <Icon
        className={cn("mt-0.5 size-5 shrink-0", iconClass)}
        aria-hidden="true"
      />
      <div className="min-w-0 flex-1">
        {title ? <p className="type-heading-sm">{title}</p> : null}
        {children ? <div className="type-body-md">{children}</div> : null}
      </div>
    </div>
  );
}
