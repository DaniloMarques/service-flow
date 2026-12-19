"use client";

import * as React from "react";
import type { FieldValues, Path, UseFormReturn } from "react-hook-form";

import { ApiError } from "@/shared/api-client";
import { fieldMessage } from "@/shared/i18n";
import type { SummaryItem } from "@/shared/ui/form-error-summary";

import { toProblem, type Problem } from "./form-problem";

/**
 * What every form of the app does after a failed submit (wireframes 2.3): errors under the fields, a summary at the top
 * that takes the focus, field errors of a 422 mapped by field name, any other failure as a banner. What the user typed
 * stays in the form. `labels` maps the field names to the visible labels.
 */
export function useFormFeedback<T extends FieldValues>(
  form: UseFormReturn<T>,
  labels: Partial<Record<Path<T>, string>>,
) {
  const baseId = React.useId();
  const summaryId = `${baseId}-summary`;
  const problemId = `${baseId}-problem`;
  const [problem, setProblem] = React.useState<Problem | null>(null);
  const [focusTick, setFocusTick] = React.useState(0);

  const items: SummaryItem[] = Object.entries(form.formState.errors)
    .map(([name, error]) => ({
      name,
      label: labels[name as Path<T>] ?? name,
      message: typeof error?.message === "string" ? error.message : "",
    }))
    .filter((item) => item.message !== "");

  // After a failed submit the focus goes to the summary, or to the banner when there is no field error
  React.useEffect(() => {
    if (focusTick === 0) return;
    (
      document.getElementById(summaryId) ?? document.getElementById(problemId)
    )?.focus();
  }, [focusTick, summaryId, problemId]);

  const requestFocus = React.useCallback(
    () => setFocusTick((tick) => tick + 1),
    [],
  );

  /** Maps an API failure to field errors or a banner. Returns true when it was a set of field errors. */
  function applyApiError(error: unknown): boolean {
    let general: Problem | null = null;

    if (error instanceof ApiError && error.isValidation) {
      let mapped = 0;
      for (const [field, list] of Object.entries(error.fieldErrors)) {
        const first = list[0];
        if (first && field in labels) {
          form.setError(field as Path<T>, {
            type: "server",
            message: fieldMessage(first.code, first.message),
          });
          mapped += 1;
        } else if (first) {
          general = {
            kind: "custom",
            title: fieldMessage(first.code, first.message),
          };
        }
      }
      setProblem(mapped === 0 ? (general ?? toProblem(error)) : general);
    } else {
      setProblem(toProblem(error));
    }

    requestFocus();
    return error instanceof ApiError && error.isValidation;
  }

  return {
    items,
    summaryId,
    problemId,
    problem,
    setProblem,
    requestFocus,
    focusField: (name: string) => form.setFocus(name as Path<T>),
    applyApiError,
  };
}
