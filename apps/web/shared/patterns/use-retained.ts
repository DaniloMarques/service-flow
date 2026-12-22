"use client";

import * as React from "react";

/**
 * The last non-null value, kept while `value` is null. A dialog that closes sets what it shows to null at once, but its
 * closing animation (and the text read by assistive technology) still needs the item it was about.
 */
export function useRetained<T>(value: T | null): T | null {
  const [retained, setRetained] = React.useState<T | null>(value);
  if (value !== null && value !== retained) setRetained(value);
  return value ?? retained;
}
