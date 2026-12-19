"use client";

import * as React from "react";
import Link from "next/link";
import { ChevronDown } from "lucide-react";

import { useLogout } from "@/features/auth";
import { m } from "@/shared/i18n";
import { useSession } from "@/shared/session";
import {
  DropdownMenu,
  DropdownMenuContent,
  DropdownMenuItem,
  DropdownMenuLabel,
  DropdownMenuSeparator,
  DropdownMenuTrigger,
} from "@/shared/ui/dropdown-menu";

function initials(name: string): string {
  const parts = name.trim().split(/\s+/).filter(Boolean);
  const first = parts[0]?.[0] ?? "";
  const last = parts.length > 1 ? (parts[parts.length - 1]?.[0] ?? "") : "";
  return `${first}${last}`.toUpperCase();
}

/** Account menu at the end of the header: name, role, "Meu perfil" and "Sair" (design-system 7.1). */
export function UserMenu() {
  const { me } = useSession();
  const { logout, pending } = useLogout();
  const role = m.roles[me.membership.role_key] ?? me.membership.role_name;

  return (
    <DropdownMenu>
      <DropdownMenuTrigger
        aria-label={m.shell.userMenu}
        className="flex items-center gap-2 rounded-control py-1 pr-1 pl-1 text-left hover:bg-action-tertiary-bg-hover max-md:min-h-11"
      >
        <span
          aria-hidden="true"
          className="flex size-7 shrink-0 items-center justify-center rounded-avatar bg-bg-surface-active type-caption text-text-secondary"
        >
          {initials(me.user.name)}
        </span>
        <span className="hidden flex-col sm:flex">
          <span className="type-label leading-4">{me.user.name}</span>
          <span className="type-caption text-text-secondary">{role}</span>
        </span>
        <ChevronDown
          className="size-4 text-icon-secondary"
          aria-hidden="true"
        />
      </DropdownMenuTrigger>
      <DropdownMenuContent align="end">
        <DropdownMenuLabel>
          <span className="block type-label">{me.user.name}</span>
          <span className="block type-body-sm text-text-secondary">
            {me.user.email}
          </span>
        </DropdownMenuLabel>
        <DropdownMenuSeparator />
        <DropdownMenuItem asChild>
          <Link href="/account" prefetch={false}>
            {m.shell.profile}
          </Link>
        </DropdownMenuItem>
        <DropdownMenuItem disabled={pending} onSelect={() => void logout()}>
          {pending ? m.shell.loggingOut : m.shell.logout}
        </DropdownMenuItem>
      </DropdownMenuContent>
    </DropdownMenu>
  );
}
