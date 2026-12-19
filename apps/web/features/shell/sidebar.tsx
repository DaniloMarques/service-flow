"use client";

import * as React from "react";
import Link from "next/link";
import { usePathname, useSearchParams } from "next/navigation";

import { m } from "@/shared/i18n";
import { cn } from "@/shared/lib/utils";
import { Brand } from "@/shared/patterns";

import { GROUP_LABELS, isActive, itemsFor, type NavGroup } from "./nav";

const GROUPS: NavGroup[] = ["operation", "registers", "settings"];

/**
 * Navigation list of the sidebar and of the drawer. Items without permission do not appear (design-system 7.1). Below
 * 1280 px the labels hide and the name stays in aria-label and title (the collapsed 64 px sidebar).
 */
export function NavList({
  role,
  collapsible = true,
  onNavigate,
}: {
  role: string;
  collapsible?: boolean;
  onNavigate?: () => void;
}) {
  const pathname = usePathname();
  const view = useSearchParams().get("view");
  const items = itemsFor(role);

  return (
    <nav aria-label={m.shell.mainNav} className="flex-1 overflow-y-auto p-2">
      {GROUPS.map((group) => {
        const inGroup = items.filter((item) => item.group === group);
        if (inGroup.length === 0) return null;
        return (
          <div key={group} className="mb-1">
            <p
              className={cn(
                "flex h-7 items-end px-2 type-caption text-nav-section-label",
                collapsible && "lg:max-xl:sr-only",
              )}
            >
              {GROUP_LABELS[group]}
            </p>
            <ul className="flex flex-col gap-0.5">
              {inGroup.map((item) => {
                const active = isActive(item, pathname, view);
                const label = item.label(role);
                return (
                  <li key={item.key}>
                    <Link
                      href={item.href}
                      prefetch={false}
                      title={label}
                      aria-label={label}
                      aria-current={active ? "page" : undefined}
                      onClick={onNavigate}
                      className={cn(
                        "flex h-8 items-center gap-2 rounded-sm px-2 type-label text-nav-text hover:bg-nav-bg-hover max-lg:h-11",
                        collapsible && "lg:max-xl:justify-center",
                        active &&
                          "bg-nav-bg-active font-semibold text-nav-text-active",
                      )}
                    >
                      <item.icon
                        className="size-5 shrink-0"
                        aria-hidden="true"
                      />
                      <span className={cn(collapsible && "lg:max-xl:sr-only")}>
                        {label}
                      </span>
                    </Link>
                  </li>
                );
              })}
            </ul>
          </div>
        );
      })}
    </nav>
  );
}

/** Fixed sidebar from 1024 px: 240 px with labels from 1280 px, 64 px with icons between 1024 and 1279. */
export function Sidebar({ role }: { role: string }) {
  return (
    <aside className="fixed inset-y-0 left-0 z-(--z-index-sidebar) hidden w-(--size-layout-sidebar-collapsed) flex-col border-r border-nav-border bg-nav-bg lg:flex xl:w-(--size-layout-sidebar)">
      <div className="flex h-(--size-layout-header) items-center px-4 lg:max-xl:justify-center lg:max-xl:px-0">
        <Link
          href="/"
          prefetch={false}
          className="rounded-sm"
          aria-label="ServiceFlow, início"
        >
          <Brand size={24} className="lg:max-xl:[&>span]:sr-only" />
        </Link>
      </div>
      <NavList role={role} />
    </aside>
  );
}
