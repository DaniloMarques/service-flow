"use client";

import * as React from "react";
import { CircleAlert } from "lucide-react";

import { Label } from "@/shared/ui/label";

type FieldControlProps = {
  id: string;
  "aria-describedby"?: string;
  "aria-invalid"?: true;
  "aria-required"?: true;
};

type FormFieldProps = {
  label: string;
  /** Error message already in pt-BR; links the control through aria-describedby */
  error?: string;
  hint?: React.ReactNode;
  /** Only the optional fields are marked, as the design says: "(opcional)" */
  optional?: boolean;
  children: (control: FieldControlProps) => React.ReactNode;
};

/** Label, control, hint and error of one field: label above, 4 px gaps, error with icon below (design-system 10.2). */
export function FormField({
  label,
  error,
  hint,
  optional,
  children,
}: FormFieldProps) {
  const id = React.useId();
  const hintId = `${id}-hint`;
  const errorId = `${id}-error`;
  const describedBy = [hint ? hintId : null, error ? errorId : null]
    .filter(Boolean)
    .join(" ");

  return (
    <div className="flex flex-col gap-1">
      <Label htmlFor={id}>
        {label}
        {optional ? (
          <span className="font-regular text-text-secondary"> (opcional)</span>
        ) : null}
      </Label>
      {children({
        id,
        "aria-describedby": describedBy || undefined,
        "aria-invalid": error ? true : undefined,
        "aria-required": optional ? undefined : true,
      })}
      {hint ? (
        <p id={hintId} className="type-body-sm text-text-secondary">
          {hint}
        </p>
      ) : null}
      {error ? (
        <p
          id={errorId}
          className="flex items-start gap-1 type-body-sm text-text-critical"
        >
          <CircleAlert className="mt-0.5 size-4 shrink-0" aria-hidden="true" />
          <span>{error}</span>
        </p>
      ) : null}
    </div>
  );
}
