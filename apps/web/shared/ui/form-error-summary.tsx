"use client";

import * as React from "react";

import { Alert } from "@/shared/ui/alert";

export type SummaryItem = { name: string; label: string; message: string };

type Props = {
  id?: string;
  items: SummaryItem[];
  /** Moves the focus to the field when a link of the summary is used */
  onFocusField: (name: string) => void;
};

/**
 * Error summary at the top of a form (wireframes 2.3): focus goes to it after a failed submit, and each item links to
 * its field. The ref is the one to focus.
 */
export function FormErrorSummary({ id, items, onFocusField }: Props) {
  if (items.length === 0) return null;

  return (
    <Alert
      id={id}
      tone="critical"
      role="alert"
      tabIndex={-1}
      title={
        items.length === 1 ? "Revise 1 campo" : `Revise ${items.length} campos`
      }
    >
      <ul className="mt-1 list-disc pl-5">
        {items.map((item) => (
          <li key={item.name}>
            <button
              type="button"
              className="text-left text-text-link underline hover:text-text-link-hover"
              onClick={() => onFocusField(item.name)}
            >
              {item.label}
            </button>
            : {item.message}
          </li>
        ))}
      </ul>
    </Alert>
  );
}
