"use client";

import * as React from "react";

/** True only after `loading` has lasted `delayMs`: a fast answer never flashes a skeleton. */
export function useDelayedFlag(active: boolean, delayMs = 300): boolean {
  const [elapsed, setElapsed] = React.useState(false);
  const [wasActive, setWasActive] = React.useState(active);

  // A new loading starts the count again: the flag is reset while rendering, not in an effect
  if (wasActive !== active) {
    setWasActive(active);
    if (!active) setElapsed(false);
  }

  React.useEffect(() => {
    if (!active) return;
    const timer = setTimeout(() => setElapsed(true), delayMs);
    return () => clearTimeout(timer);
  }, [active, delayMs]);

  return active && elapsed;
}

/** `role="status"` region of a loading content: the text tells what is loading, the skeletons inside are decoration. */
export function LoadingRegion({
  label,
  children,
  className,
}: {
  label: string;
  children?: React.ReactNode;
  className?: string;
}) {
  return (
    <div role="status" aria-busy="true" className={className}>
      <span className="sr-only">{label}</span>
      {children}
    </div>
  );
}
