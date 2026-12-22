"use client";

import * as React from "react";

import { m } from "@/shared/i18n";
import { FormErrorSummary } from "@/shared/ui/form-error-summary";

import { FormProblemAlert } from "./form-problem";
import type { useFormFeedback } from "./use-form-feedback";

/**
 * What every form shows above its fields: the sentence about optional fields, the banner of a failure
 * that is not a field error, and the summary of field errors with links. Pass the object that `useFormFeedback` returned.
 */
export function FormFeedback({
  feedback,
  onReload,
  showRequiredNote = true,
}: {
  feedback: ReturnType<typeof useFormFeedback>;
  onReload?: () => void;
  showRequiredNote?: boolean;
}) {
  return (
    <>
      {showRequiredNote ? (
        <p className="type-body-sm text-text-secondary">
          {m.common.allRequired}
        </p>
      ) : null}
      <FormProblemAlert
        problem={feedback.problem}
        id={feedback.problemId}
        onReload={onReload}
      />
      <FormErrorSummary
        id={feedback.summaryId}
        items={feedback.items}
        onFocusField={feedback.focusField}
      />
    </>
  );
}
