import { cn } from "@/shared/lib/utils";

/** Mark and wordmark: flat plum square with two corner pieces, no gradient. */
export function Brand({
  size = 24,
  className,
}: {
  size?: 24 | 32;
  className?: string;
}) {
  return (
    <span
      className={cn(
        "inline-flex items-center gap-2 text-text-default",
        className,
      )}
    >
      <svg
        width={size}
        height={size}
        viewBox="0 0 16 16"
        aria-hidden="true"
        focusable="false"
      >
        <rect width="16" height="16" rx="3" className="fill-brand-primary" />
        <path
          className="fill-brand-on-primary"
          d="M2 2H11V5H5V8H2ZM14 14H5V11H11V8H14Z"
        />
      </svg>
      <span className={size === 32 ? "type-heading-lg" : "type-button-lg"}>
        ServiceFlow
      </span>
    </span>
  );
}
