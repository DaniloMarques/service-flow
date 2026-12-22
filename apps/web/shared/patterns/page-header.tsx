import * as React from "react";
import { ChevronLeft, Ellipsis } from "lucide-react";
import Link from "next/link";

import { m } from "@/shared/i18n";
import { cn } from "@/shared/lib/utils";
import { Button } from "@/shared/ui/button";
import {
  DropdownMenu,
  DropdownMenuContent,
  DropdownMenuItem,
  DropdownMenuSeparator,
  DropdownMenuTrigger,
} from "@/shared/ui/dropdown-menu";

/**
 * Title (h1, heading-lg), the optional way back, the badges and the page actions, primary last.
 * The h1 takes focus on a route change. At most one primary and two secondary actions are visible; the rest goes in
 * `ActionsMenu`. The way back is shown only when the page has a parent page.
 */
export function PageHeader({
  title,
  children,
  className,
  back,
  badges,
}: {
  title: string;
  /** The actions, primary last */
  children?: React.ReactNode;
  className?: string;
  /** Parent page: `{ href: "/work-orders", label: "Voltar para ordens" }` */
  back?: { href: string; label: string };
  /** Status and priority badges, 8 px from the title */
  badges?: React.ReactNode;
}) {
  return (
    <div
      className={cn(
        "mb-4 flex flex-wrap items-center justify-between gap-2",
        className,
      )}
    >
      <div className="flex min-w-0 flex-wrap items-center gap-2">
        {back ? (
          <Link
            href={back.href}
            prefetch={false}
            aria-label={back.label}
            className="flex size-7 items-center justify-center rounded-control text-icon-default hover:bg-action-tertiary-bg-hover max-md:size-11"
          >
            <ChevronLeft className="size-5" aria-hidden="true" />
          </Link>
        ) : null}
        <h1
          tabIndex={-1}
          className="type-heading-lg [overflow-wrap:anywhere] outline-none"
        >
          {title}
        </h1>
        {badges ? (
          <div className="flex items-center gap-2">{badges}</div>
        ) : null}
      </div>
      {children ? (
        <div className="flex flex-wrap items-center gap-2">{children}</div>
      ) : null}
    </div>
  );
}

export type MenuAction = {
  key: string;
  label: string;
  onSelect: () => void;
  /** Destructive items go last, after a divider, in the critical color, and always ask for confirmation */
  destructive?: boolean;
};

/** "Mais ações" of the page header: the actions that do not fit the three visible ones. */
export function ActionsMenu({
  actions,
  label = m.list.moreActions,
}: {
  actions: readonly MenuAction[];
  label?: string;
}) {
  if (actions.length === 0) return null;

  const normal = actions.filter((action) => !action.destructive);
  const destructive = actions.filter((action) => action.destructive);

  return (
    <DropdownMenu>
      <DropdownMenuTrigger asChild>
        <Button variant="secondary">
          <Ellipsis aria-hidden="true" />
          {label}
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
