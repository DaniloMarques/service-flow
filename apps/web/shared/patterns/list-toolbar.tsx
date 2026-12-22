"use client";

import * as React from "react";
import { ChevronDown, Search, X } from "lucide-react";

import { m } from "@/shared/i18n";
import { Button } from "@/shared/ui/button";
import {
  DropdownMenu,
  DropdownMenuCheckboxItem,
  DropdownMenuContent,
  DropdownMenuTrigger,
} from "@/shared/ui/dropdown-menu";
import { Input } from "@/shared/ui/input";

const SEARCH_DELAY_MS = 300;

/**
 * Search box of a list: 280 px wide, the label is visible to assistive technology only (the
 * placeholder is not a label). `value` is what the URL holds; typing calls `onSearch` after a pause, `Enter` at once. An
 * external change of `value` (clear filters, back button) replaces what is typed.
 */
export function SearchField({
  label,
  value,
  onSearch,
  placeholder,
}: {
  label: string;
  value: string;
  onSearch: (value: string) => void;
  placeholder?: string;
}) {
  const [text, setText] = React.useState(value);
  const [seen, setSeen] = React.useState(value);
  if (seen !== value) {
    setSeen(value);
    setText(value);
  }

  const timer = React.useRef<ReturnType<typeof setTimeout>>(undefined);
  const commit = React.useCallback(
    (next: string) => {
      clearTimeout(timer.current);
      if (next.trim() !== value) onSearch(next.trim());
    },
    [onSearch, value],
  );

  React.useEffect(() => () => clearTimeout(timer.current), []);

  return (
    <form
      role="search"
      onSubmit={(event) => {
        event.preventDefault();
        commit(text);
      }}
      className="relative w-70 max-w-full max-md:w-full"
    >
      <label htmlFor="list-search" className="sr-only">
        {label}
      </label>
      <Search
        className="pointer-events-none absolute top-1/2 left-2.5 size-4 -translate-y-1/2 text-icon-default"
        aria-hidden="true"
      />
      <Input
        id="list-search"
        type="search"
        value={text}
        placeholder={placeholder}
        autoComplete="off"
        className="h-(--size-control-sm) pl-8 max-md:h-(--size-control-lg)"
        onChange={(event) => {
          setText(event.target.value);
          clearTimeout(timer.current);
          timer.current = setTimeout(
            () => commit(event.target.value),
            SEARCH_DELAY_MS,
          );
        }}
      />
    </form>
  );
}

export type FilterOption = { value: string; label: string };

/**
 * A filter with several options (Status, Prioridade...): a button that opens a menu of checkable options. The selection
 * is the comma list of conventions.md 5 (`status=open,assigned`), kept by the caller in the URL.
 */
export function FilterMenu({
  label,
  options,
  selected,
  onChange,
}: {
  label: string;
  options: readonly FilterOption[];
  selected: readonly string[];
  onChange: (selected: string[]) => void;
}) {
  return (
    <DropdownMenu>
      <DropdownMenuTrigger asChild>
        <Button size="sm" variant="secondary">
          {label}
          {selected.length > 0 ? ` (${selected.length})` : ""}
          <ChevronDown aria-hidden="true" />
        </Button>
      </DropdownMenuTrigger>
      <DropdownMenuContent align="start">
        {options.map((option) => (
          <DropdownMenuCheckboxItem
            key={option.value}
            checked={selected.includes(option.value)}
            onSelect={(event) => event.preventDefault()}
            onCheckedChange={(checked) =>
              onChange(
                checked
                  ? [...selected, option.value]
                  : selected.filter((value) => value !== option.value),
              )
            }
          >
            {option.label}
          </DropdownMenuCheckboxItem>
        ))}
      </DropdownMenuContent>
    </DropdownMenu>
  );
}

export type FilterChip = { key: string; label: string };

/** The applied filters as chips with a remove button, and "Limpar filtros". */
export function FilterChips({
  chips,
  onRemove,
  onClear,
}: {
  chips: readonly FilterChip[];
  onRemove: (key: string) => void;
  onClear: () => void;
}) {
  if (chips.length === 0) return null;

  return (
    <div
      role="group"
      aria-label={m.list.appliedFilters}
      className="flex flex-wrap items-center gap-2 px-3 pb-2"
    >
      {chips.map((chip) => (
        <span
          key={chip.key}
          className="inline-flex h-6 items-center gap-1 rounded-badge border border-border-secondary pl-2 type-body-sm"
        >
          {chip.label}
          <button
            type="button"
            aria-label={m.list.removeFilter(chip.label)}
            onClick={() => onRemove(chip.key)}
            className="flex size-6 items-center justify-center rounded-badge text-icon-default hover:bg-bg-surface-hover"
          >
            <X className="size-3.5" aria-hidden="true" />
          </button>
        </span>
      ))}
      <Button variant="plain" size="sm" onClick={onClear}>
        {m.list.clearFilters}
      </Button>
    </div>
  );
}
