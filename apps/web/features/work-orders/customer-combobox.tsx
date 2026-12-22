"use client";

import * as React from "react";
import { useQuery } from "@tanstack/react-query";

import { m } from "@/shared/i18n";
import { formatPhone } from "@/shared/lib/format";
import { cn } from "@/shared/lib/utils";
import { Input } from "@/shared/ui/input";

import { searchCustomers, type CustomerOption } from "./api";

export type ChosenCustomer = { id: string; name: string };

const DELAY_MS = 300;
const MIN_CHARS = 2;

function useDebounced(value: string, delay: number): string {
  const [debounced, setDebounced] = React.useState(value);
  React.useEffect(() => {
    const timer = setTimeout(() => setDebounced(value), delay);
    return () => clearTimeout(timer);
  }, [value, delay]);
  return debounced;
}

/**
 * Combobox of the customer (SCR-11, SCR-08): a text field that searches on the SERVER as the person types (the customers do
 * not fit a list: 300 ms after the last key, at least 2 letters) and a list of the matches. Keyboard: arrows move, `Enter` chooses, `Esc`
 * closes; the result count is announced. The chosen customer shows its name in the field; typing again clears the choice. Only
 * customers that are not archived are offered (an archived customer cannot receive orders, BR-CUS-12).
 */
export function CustomerCombobox({
  value,
  onChange,
  placeholder,
  invalid,
  disabled,
  describedBy,
  id,
  className,
  label,
}: {
  value: ChosenCustomer | null;
  onChange: (customer: ChosenCustomer | null) => void;
  placeholder?: string;
  invalid?: boolean;
  disabled?: boolean;
  describedBy?: string;
  id?: string;
  className?: string;
  /** The accessible name, when there is no visible label tied to `id` */
  label?: string;
}) {
  const generated = React.useId();
  const inputId = id ?? `${generated}-input`;
  const listId = `${generated}-list`;
  const [text, setText] = React.useState(value?.name ?? "");
  const [seen, setSeen] = React.useState(value?.name ?? "");
  const [open, setOpen] = React.useState(false);
  const [active, setActive] = React.useState(0);
  const blurTimer = React.useRef<ReturnType<typeof setTimeout>>(undefined);

  // The choice changed from outside (the form was reset, a filter removed): the field follows it
  if ((value?.name ?? "") !== seen) {
    setSeen(value?.name ?? "");
    setText(value?.name ?? "");
  }

  const term = useDebounced(text.trim(), DELAY_MS);
  const searching = open && value === null && term.length >= MIN_CHARS;
  const query = useQuery({
    queryKey: ["work-orders", "customer-search", term],
    queryFn: () => searchCustomers(term),
    enabled: searching,
    staleTime: 30_000,
  });
  const options: CustomerOption[] = searching ? (query.data ?? []) : [];

  React.useEffect(() => () => clearTimeout(blurTimer.current), []);

  function choose(option: CustomerOption) {
    onChange({ id: option.id, name: option.name });
    setText(option.name);
    setSeen(option.name);
    setOpen(false);
  }

  const showList = open && value === null && term.length >= MIN_CHARS;
  const optionId = (index: number) => `${listId}-${index}`;

  return (
    <div className={cn("relative", className)}>
      <Input
        id={inputId}
        role="combobox"
        aria-expanded={showList}
        aria-controls={listId}
        aria-autocomplete="list"
        aria-activedescendant={
          showList && options[active] ? optionId(active) : undefined
        }
        aria-describedby={describedBy}
        aria-invalid={invalid ? true : undefined}
        aria-label={label}
        autoComplete="off"
        spellCheck={false}
        disabled={disabled}
        placeholder={placeholder ?? m.workOrders.customerSearch}
        value={text}
        onChange={(event) => {
          setText(event.target.value);
          setOpen(true);
          setActive(0);
          if (value !== null) {
            onChange(null);
            setSeen("");
          }
        }}
        onFocus={() => setOpen(true)}
        onBlur={() => {
          // A click on an option happens after the blur: the list closes a moment later
          blurTimer.current = setTimeout(() => setOpen(false), 150);
        }}
        onKeyDown={(event) => {
          if (event.key === "ArrowDown") {
            event.preventDefault();
            setOpen(true);
            setActive((index) => Math.min(index + 1, options.length - 1));
          } else if (event.key === "ArrowUp") {
            event.preventDefault();
            setActive((index) => Math.max(index - 1, 0));
          } else if (event.key === "Enter" && showList && options[active]) {
            event.preventDefault();
            choose(options[active]);
          } else if (event.key === "Escape" && open) {
            event.stopPropagation();
            setOpen(false);
          }
        }}
      />
      {showList ? (
        <ul
          id={listId}
          role="listbox"
          aria-label={m.workOrders.customerLabel}
          className="absolute z-(--z-index-popover) mt-1 max-h-64 w-full overflow-auto rounded-popover border border-border-secondary bg-bg-surface-default p-1 shadow-popover"
        >
          {options.map((option, index) => (
            <li
              key={option.id}
              id={optionId(index)}
              role="option"
              aria-selected={index === active}
              className={cn(
                "cursor-pointer px-3 py-2 type-body-md max-md:py-3",
                index === active && "bg-bg-surface-hover",
              )}
              onMouseDown={(event) => {
                event.preventDefault();
                choose(option);
              }}
              onMouseEnter={() => setActive(index)}
            >
              <span className="block font-medium">{option.name}</span>
              <span className="block type-body-sm text-text-secondary">
                {[option.phone ? formatPhone(option.phone) : null, option.email]
                  .filter(Boolean)
                  .join(" · ")}
              </span>
            </li>
          ))}
          {query.isPending ? (
            <li
              role="presentation"
              className="px-3 py-2 type-body-sm text-text-secondary"
            >
              {m.workOrders.customerSearching}
            </li>
          ) : null}
          {!query.isPending && options.length === 0 ? (
            <li
              role="presentation"
              className="px-3 py-2 type-body-sm text-text-secondary"
            >
              {m.workOrders.customerNone}
            </li>
          ) : null}
        </ul>
      ) : null}
      <p role="status" className="sr-only">
        {showList && !query.isPending ? m.list.results(options.length) : ""}
      </p>
    </div>
  );
}
