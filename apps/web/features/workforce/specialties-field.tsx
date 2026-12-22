"use client";

import * as React from "react";
import { X } from "lucide-react";

import { m } from "@/shared/i18n";
import { FormField } from "@/shared/ui/form-field";
import { Input } from "@/shared/ui/input";

import { specialtyProblem } from "./schemas";

/**
 * The specialties of a technician (BR-TEC-02): a plain list typed one at a time, `Enter` or the comma adds it, a chip with its own
 * remove button shows it. Not a free text box, so a name cannot repeat or run past 60 characters (the same rules as the server).
 */
export function SpecialtiesField({
  value,
  onChange,
  error,
}: {
  value: readonly string[];
  onChange: (value: string[]) => void;
  error?: string;
}) {
  const [text, setText] = React.useState("");
  const [problem, setProblem] = React.useState<string | null>(null);

  function add() {
    const name = text.trim();
    if (name === "") return;
    const why = specialtyProblem(name, value);
    if (why) {
      setProblem(why);
      return;
    }
    onChange([...value, name]);
    setText("");
    setProblem(null);
  }

  return (
    <FormField
      label={m.workforce.specialties}
      optional
      hint={m.workforce.specialtiesHint}
      error={problem ?? error}
    >
      {(control) => (
        <div className="flex flex-col gap-2">
          <Input
            autoComplete="off"
            value={text}
            {...control}
            onChange={(event) => {
              setText(event.target.value);
              setProblem(null);
            }}
            onKeyDown={(event) => {
              if (event.key === "Enter" || event.key === ",") {
                event.preventDefault();
                add();
              }
            }}
            onBlur={add}
          />
          {value.length > 0 ? (
            <ul
              aria-label={m.workforce.specialtiesList}
              className="flex flex-wrap gap-2"
            >
              {value.map((name) => (
                <li
                  key={name}
                  className="inline-flex items-center gap-1 rounded-control bg-bg-surface-active py-0.5 pr-0.5 pl-2 type-body-sm"
                >
                  {name}
                  <button
                    type="button"
                    aria-label={m.workforce.specialtyRemove(name)}
                    className="flex size-6 items-center justify-center rounded-sm text-icon-default hover:bg-action-tertiary-bg-hover max-md:size-8"
                    onClick={() =>
                      onChange(value.filter((item) => item !== name))
                    }
                  >
                    <X className="size-3.5" aria-hidden="true" />
                  </button>
                </li>
              ))}
            </ul>
          ) : null}
        </div>
      )}
    </FormField>
  );
}
