"use client";

import { Ellipsis } from "lucide-react";

import type { MenuAction } from "@/shared/patterns";
import { Button } from "@/shared/ui/button";
import {
  DropdownMenu,
  DropdownMenuContent,
  DropdownMenuItem,
  DropdownMenuSeparator,
  DropdownMenuTrigger,
} from "@/shared/ui/dropdown-menu";

/** The "..." of a row: an icon button named for the row, the destructive item last and in the critical color. */
export function RowMenu({
  label,
  actions,
}: {
  label: string;
  actions: readonly MenuAction[];
}) {
  if (actions.length === 0) return null;
  const normal = actions.filter((action) => !action.destructive);
  const destructive = actions.filter((action) => action.destructive);

  return (
    <DropdownMenu>
      <DropdownMenuTrigger asChild>
        <Button variant="tertiary" aria-label={label} className="px-2">
          <Ellipsis aria-hidden="true" />
        </Button>
      </DropdownMenuTrigger>
      <DropdownMenuContent align="end">
        {normal.map((action) => (
          <DropdownMenuItem key={action.key} onSelect={action.onSelect}>
            {action.label}
          </DropdownMenuItem>
        ))}
        {normal.length > 0 && destructive.length > 0 ? (
          <DropdownMenuSeparator />
        ) : null}
        {destructive.map((action) => (
          <DropdownMenuItem
            key={action.key}
            onSelect={action.onSelect}
            className="text-text-critical"
          >
            {action.label}
          </DropdownMenuItem>
        ))}
      </DropdownMenuContent>
    </DropdownMenu>
  );
}
